<?php

namespace App\Services;

use App\Models\Client;
use App\Models\Tenant;
use App\Models\User;
use App\Notifications\EventNotification;
use App\Support\DisplayTime;
use App\Support\NotificationEvents;
use App\Support\NotificationRecipients;
use App\Support\SubscriptionTimeline;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Subscription reminders (2026-12-27): 3 days before, 1 day before, on the
 * day, and once after it lapses. Tenant admins hear about their platform
 * subscription; Client users hear about theirs (before their app locks).
 * Each reminder is sent once per end date, recorded in the subscription's
 * payload.
 */
class BillingReminderService
{
    /** @return array{tenants: int, clients: int} */
    public function run(): array
    {
        $tenants = 0;
        Tenant::query()->with('currentBillingSubscription')->get()->each(function (Tenant $tenant) use (&$tenants): void {
            // A renewal coupon (2026-12-28) goes in the message and pre-fills the Billing page.
            $offer = app(RenewalCouponService::class)->offerFor($tenant);
            $url = route('admin.billing.index', $offer ? ['coupon' => $offer['code']] : []);
            if ($this->remind($tenant->currentBillingSubscription, NotificationRecipients::tenantAdmins($tenant), $url, 'Your platform subscription', $offer)) {
                $tenants++;
            }
        });

        $clients = 0;
        Client::query()->with('currentBillingSubscription')->get()->each(function (Client $client) use (&$clients): void {
            $users = User::query()->where('is_active', true)->where('role', 'client')->where('client_id', $client->id)->get();
            if ($this->remind($client->currentBillingSubscription, $users, route('client.billing.index'), 'Your subscription')) {
                $clients++;
            }
        });

        return ['tenants' => $tenants, 'clients' => $clients];
    }

    /**
     * Send one tenant a renewal reminder right now (2026-12-28), from the
     * super admin's Tenants page. Same channels and coupon as the scheduled
     * ones, but it ignores the schedule and doesn't count as one of them.
     *
     * @return int how many people it went to
     */
    public function sendNow(Tenant $tenant, User $actor): int
    {
        abort_unless($actor->isSuperAdmin(), 403);

        $recipients = NotificationRecipients::tenantAdmins($tenant);
        if ($recipients->isEmpty()) {
            throw ValidationException::withMessages(['reminder' => 'This tenant has no active admin to remind.']);
        }

        $subscription = $tenant->loadMissing('currentBillingSubscription')->currentBillingSubscription;
        $offer = app(RenewalCouponService::class)->offerFor($tenant);
        $url = route('admin.billing.index', $offer ? ['coupon' => $offer['code']] : []);
        $endsAt = SubscriptionTimeline::endsAt($subscription);
        $trial = SubscriptionTimeline::isTrial($subscription);
        $stage = SubscriptionTimeline::dueStage($subscription);

        if ($stage) {
            [$title, $body, $replace] = $this->message($stage, $endsAt->displayTz(DisplayTime::forTenant($tenant))->format('M j'), 'Your platform subscription', $trial);
        } elseif (! $subscription) {
            [$title, $body, $replace] = ['Choose a plan', 'Choose a plan to keep selling on MMS Radius.', []];
        } elseif (SubscriptionTimeline::isLapsed($subscription)) {
            [$title, $body, $replace] = ['Subscription expired', ':thing has ended. Some features are paused until you renew.', ['thing' => ['__' => $trial ? 'Your free trial' : 'Your platform subscription']]];
        } else {
            [$title, $body, $replace] = ['Renewal reminder', $trial ? 'Your free trial ends on :date. Renew early so nothing stops.' : 'Your platform subscription renews on :date. Renew early so nothing stops.', ['date' => $endsAt?->displayTz(DisplayTime::forTenant($tenant))->format('M j')]];
        }

        if ($offer) {
            $body .= "\nUse code :code for :offer.";
            $replace += ['code' => $offer['code'], 'offer' => $offer['summary']];
        }

        Notification::send($recipients, new EventNotification(NotificationEvents::BILLING_EXPIRING, $title, $body, $url, [], $replace));

        app(SecurityActivityService::class)->log($actor, 'tenant_renewal_reminder_sent', 'Renewal reminder sent to a tenant.', ['tenant_id' => $tenant->id, 'coupon' => $offer['code'] ?? null]);

        return $recipients->count();
    }

    /** @param  array{code: string, summary: string}|null  $offer */
    private function remind(?Model $subscription, Collection $recipients, string $url, string $what, ?array $offer = null): bool
    {
        $stage = SubscriptionTimeline::dueStage($subscription);
        if (! $stage || $recipients->isEmpty()) {
            return false;
        }

        $endsAt = SubscriptionTimeline::endsAt($subscription);
        $key = $stage.':'.$endsAt->toDateString();
        $payload = (array) ($subscription->payload ?? []);
        $sent = (array) ($payload['reminders_sent'] ?? []);

        // Older rows only recorded the 3-day reminder this way.
        if (($payload['expiry_notified_for'] ?? null) === $endsAt->toDateString()) {
            $sent[] = SubscriptionTimeline::STAGE_THREE_DAYS.':'.$endsAt->toDateString();
        }
        if (in_array($key, $sent, true)) {
            return false;
        }

        [$title, $body, $replace] = $this->message($stage, $endsAt->displayTz(DisplayTime::forUser($recipients->first()))->format('M j'), $what, SubscriptionTimeline::isTrial($subscription));
        if ($offer) {
            $body .= "\nUse code :code for :offer.";
            $replace += ['code' => $offer['code'], 'offer' => $offer['summary']];
        }

        try {
            Notification::send($recipients, new EventNotification(NotificationEvents::BILLING_EXPIRING, $title, $body, $url, [], $replace));
        } catch (Throwable $e) {
            Log::warning('Billing reminder failed', ['error' => $e->getMessage()]);

            return false;
        }

        $sent[] = $key;
        $subscription->forceFill(['payload' => array_merge($payload, ['reminders_sent' => array_values(array_unique($sent))])])->save();

        return true;
    }

    /** @return array{0: string, 1: string, 2: array<string, mixed>} */
    private function message(string $stage, string $date, string $what, bool $trial): array
    {
        // English templates; EventNotification translates them (and :thing) per recipient.
        $replace = ['thing' => ['__' => $trial ? 'Your free trial' : $what], 'date' => $date];

        return match ($stage) {
            SubscriptionTimeline::STAGE_THREE_DAYS => ['Subscription ending soon', ':thing ends on :date. Renew to keep selling without interruption.', $replace],
            SubscriptionTimeline::STAGE_ONE_DAY => ['Subscription ends tomorrow', ':thing ends tomorrow (:date). Renew today so nothing stops.', $replace],
            SubscriptionTimeline::STAGE_TODAY => ['Subscription ends today', ':thing ends today. Renew now to avoid an interruption.', $replace],
            default => ['Subscription expired', ':thing ended on :date. Some features are paused until you renew.', $replace],
        };
    }
}
