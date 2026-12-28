<?php

namespace App\Support;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;

/**
 * Where a subscription is in its life (2026-12-27): when it ends, how many
 * days are left, and which reminder (if any) is due. Works for both the
 * tenant's platform subscription and a Client's subscription to a tenant,
 * which share the same columns (status, trial_ends_at,
 * current_period_ends_at).
 */
class SubscriptionTimeline
{
    public const STAGE_THREE_DAYS = 'three_days';

    public const STAGE_ONE_DAY = 'one_day';

    public const STAGE_TODAY = 'today';

    public const STAGE_EXPIRED = 'expired';

    /** How long after lapsing we still send the "expired" reminder. */
    private const EXPIRED_REMINDER_WINDOW_DAYS = 7;

    public static function endsAt(?Model $subscription): ?CarbonInterface
    {
        if (! $subscription) {
            return null;
        }

        return $subscription->status === 'trialing' && $subscription->trial_ends_at
            ? $subscription->trial_ends_at
            : $subscription->current_period_ends_at;
    }

    public static function isTrial(?Model $subscription): bool
    {
        return $subscription?->status === 'trialing';
    }

    /** Whole days left, counting by calendar date (0 = ends today, negative = ended). */
    public static function daysLeft(?Model $subscription): ?int
    {
        $endsAt = self::endsAt($subscription);

        return $endsAt ? (int) now()->startOfDay()->diffInDays($endsAt->copy()->startOfDay(), false) : null;
    }

    public static function isLapsed(?Model $subscription): bool
    {
        if (! $subscription) {
            return false;
        }
        if (in_array($subscription->status, ['past_due', 'expired', 'canceled', 'cancelled'], true)) {
            return true;
        }
        $endsAt = self::endsAt($subscription);

        return $endsAt !== null && $endsAt->isPast();
    }

    /** The reminder due now, or null. */
    public static function dueStage(?Model $subscription): ?string
    {
        $endsAt = self::endsAt($subscription);
        if (! $subscription || ! $endsAt || in_array($subscription->status, ['canceled', 'cancelled'], true)) {
            return null;
        }

        if (self::isLapsed($subscription)) {
            return $endsAt->gt(now()->subDays(self::EXPIRED_REMINDER_WINDOW_DAYS)) ? self::STAGE_EXPIRED : null;
        }

        $days = self::daysLeft($subscription);

        return match (true) {
            $days <= 0 => self::STAGE_TODAY,
            $days === 1 => self::STAGE_ONE_DAY,
            $days <= 3 => self::STAGE_THREE_DAYS,
            default => null,
        };
    }

    /**
     * Summary for screens (app, web): plan, end date, days left and a state
     * of ok / ending_soon / lapsed / none.
     *
     * @return array<string, mixed>
     */
    public static function summary(?Model $subscription, ?string $planName, string $renewUrl): array
    {
        if (! $subscription) {
            return ['state' => 'none', 'plan' => null, 'status' => null, 'is_trial' => false, 'ends_at' => null, 'days_left' => null, 'renew_url' => $renewUrl];
        }

        $days = self::daysLeft($subscription);
        $state = match (true) {
            self::isLapsed($subscription) => 'lapsed',
            $days !== null && $days <= 3 => 'ending_soon',
            default => 'ok',
        };

        return [
            'state' => $state,
            'plan' => $planName,
            'status' => $subscription->status,
            'is_trial' => self::isTrial($subscription),
            'ends_at' => self::endsAt($subscription)?->toIso8601String(),
            'days_left' => $days,
            'renew_url' => $renewUrl,
        ];
    }
}
