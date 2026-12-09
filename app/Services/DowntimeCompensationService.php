<?php

namespace App\Services;

use App\Models\Customer;
use App\Models\Shop;
use App\Models\Subscription;
use App\Models\User;
use App\Support\TenantAccess;
use Carbon\Carbon;
use Illuminate\Support\Collection;

/**
 * Compensates hotspot customers whose paid subscription window overlapped a
 * known downtime period -- built 2026-12-09 directly from a real production
 * incident (RB5009 unreachable from the backend for roughly two days), where
 * the first attempt at this was a flat "extend everyone by 12 hours" manual
 * fix. That's not fair across customers whose subscriptions started at very
 * different points during a multi-day outage -- someone who subscribed right
 * at the start lost nearly their whole paid window, someone who subscribed
 * minutes before service was restored lost almost nothing. The fix this
 * service generalizes: extend each affected subscription by exactly the
 * overlap between ITS OWN [starts_at, expires_at] window and the downtime
 * window, not a flat amount for everyone.
 *
 * Deliberately subscription-only for this first pass -- PPPoE subscribers
 * and POS devices have the identical "paid for a window, outage ate into it"
 * problem, but extending this to them is a separate, later addition, not
 * guessed at here.
 */
class DowntimeCompensationService
{
    /**
     * Every subscription whose own [starts_at, expires_at] window overlaps
     * the given downtime window at all, scoped to what the acting user can
     * see (TenantAccess::scopeSubscriptions() -- a tenant admin only ever
     * sees their own tenant's customers, a super admin sees everyone).
     * Ordered oldest-affected-first, matching how an admin would naturally
     * want to review the list.
     */
    public function affectedSubscriptions(User $user, Carbon $downtimeStart, Carbon $downtimeEnd, ?int $shopId = null): Collection
    {
        $query = Subscription::query()
            ->with(['shop', 'package'])
            ->where('starts_at', '<', $downtimeEnd)
            ->where('expires_at', '>', $downtimeStart)
            ->orderBy('starts_at');

        if ($shopId !== null) {
            $query->where('shop_id', $shopId);
        }

        return TenantAccess::scopeSubscriptions($query, $user)->get();
    }

    /**
     * How many seconds of a subscription's own paid window fell inside the
     * downtime window -- pure, no I/O, so this is the one piece worth
     * testing exhaustively on its own. Zero whenever the subscription and
     * the downtime window don't actually overlap (the caller's own overlap
     * query shouldn't ever hand this a non-overlapping pair, but this stays
     * correct regardless).
     */
    public static function overlapSeconds(Carbon $subscriptionStart, Carbon $subscriptionEnd, Carbon $downtimeStart, Carbon $downtimeEnd): int
    {
        $overlapStart = $subscriptionStart->greaterThan($downtimeStart) ? $subscriptionStart : $downtimeStart;
        $overlapEnd = $subscriptionEnd->lessThan($downtimeEnd) ? $subscriptionEnd : $downtimeEnd;

        if (! $overlapStart->lessThan($overlapEnd)) {
            return 0;
        }

        return $overlapStart->diffInSeconds($overlapEnd);
    }

    /**
     * A preview row per affected subscription -- what the UI shows before
     * anything is actually changed. Deliberately read-only; computing this
     * never touches the database beyond the initial query (plus one Customer
     * lookup per row, for the phone number -- see customerPhone() below).
     *
     * @return Collection<int, array{subscription: Subscription, lost_seconds: int, already_expired: bool, phone: ?string}>
     */
    public function preview(User $user, Carbon $downtimeStart, Carbon $downtimeEnd, ?int $shopId = null): Collection
    {
        return $this->affectedSubscriptions($user, $downtimeStart, $downtimeEnd, $shopId)
            ->map(fn (Subscription $subscription) => [
                'subscription' => $subscription,
                'lost_seconds' => self::overlapSeconds($subscription->starts_at, $subscription->expires_at, $downtimeStart, $downtimeEnd),
                'already_expired' => $subscription->expires_at->isPast(),
                'phone' => $this->customerPhone($subscription),
            ])
            ->filter(fn (array $row) => $row['lost_seconds'] > 0)
            ->values();
    }

    /**
     * A subscription has no direct customer relation of its own -- the
     * customer's phone (collected at checkout when the shop has
     * collect_customer_phone on) lives on the Customer row keyed by the
     * same [shop_id, mac_address] pair the Subscription itself uses. One
     * query per row is accepted here the same way this codebase already
     * accepts a per-row live lookup for other small-N admin tools -- an
     * outage-affected subscriber list is never large enough for this to
     * matter, and batching it risks mismatching shop/mac pairs across
     * rows for no real benefit at this scale.
     */
    private function customerPhone(Subscription $subscription): ?string
    {
        return Customer::query()
            ->where('shop_id', $subscription->shop_id)
            ->where('mac_address', $subscription->mac_address)
            ->value('phone');
    }

    /**
     * Applies the compensation: extends each affected subscription's
     * expires_at by its own computed overlap, and -- confirmed necessary
     * live on the incident this service was built from -- re-grants RADIUS
     * access for any subscription that had ALREADY expired before this
     * runs, since the scheduled hotspot:sync-expired-hotspot job would
     * already have revoked its radcheck/radusergroup rows by then; simply
     * pushing expires_at into the future doesn't undo that revocation on
     * its own. A subscription that's still active never needed re-granting
     * in the first place -- its RADIUS rows were never touched.
     *
     * @return array{count: int, total_seconds: int, shops: list<string>}
     */
    public function compensate(User $user, Carbon $downtimeStart, Carbon $downtimeEnd, ?int $shopId = null): array
    {
        $rows = $this->preview($user, $downtimeStart, $downtimeEnd, $shopId);
        $radius = app(RadiusProvisioningService::class);
        $security = app(SecurityActivityService::class);

        $totalSeconds = 0;
        $shopNames = [];

        foreach ($rows as $row) {
            /** @var Subscription $subscription */
            $subscription = $row['subscription'];
            $wasExpired = $row['already_expired'];

            $subscription->expires_at = $subscription->expires_at->copy()->addSeconds($row['lost_seconds']);
            $subscription->save();

            if ($wasExpired) {
                $radius->grantSubscriptionAccess($subscription);
            }

            $totalSeconds += $row['lost_seconds'];
            $shopNames[$subscription->shop_id] = $subscription->shop?->name ?? ('Shop #'.$subscription->shop_id);
        }

        $security->log($user, 'downtime_compensation_applied', 'Compensated '.$rows->count().' subscription(s) for downtime', [
            'downtime_start' => $downtimeStart->toIso8601String(),
            'downtime_end' => $downtimeEnd->toIso8601String(),
            'shop_id' => $shopId,
            'subscriptions_compensated' => $rows->count(),
            'total_seconds_compensated' => $totalSeconds,
        ]);

        return [
            'count' => $rows->count(),
            'total_seconds' => $totalSeconds,
            'shops' => array_values($shopNames),
        ];
    }

    /**
     * Every shop the acting user can pick from in the downtime-window
     * filter -- same scoping as the subscription query itself.
     */
    public function selectableShops(User $user): Collection
    {
        return TenantAccess::scopeShops(Shop::query(), $user)->orderBy('name')->get(['id', 'name']);
    }
}
