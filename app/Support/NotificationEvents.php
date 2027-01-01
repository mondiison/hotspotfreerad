<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Support\Carbon;

/**
 * The notification events a user can turn on or off (2026-12-18, Phase 4).
 * Every event defaults on. Who receives each one is decided by
 * NotificationRecipients, not here.
 */
class NotificationEvents
{
    public const PAYMENT_RECEIVED = 'payment_received';

    public const VOUCHER_REDEEMED = 'voucher_redeemed';

    public const PAYMENT_ATTENTION = 'payment_attention';

    public const ROUTER_ALERT = 'router_alert';

    public const BILLING_EXPIRING = 'billing_expiring';

    public const WITHDRAWAL_UPDATE = 'withdrawal_update';

    public const SERVICE_HEALTH = 'service_health';

    /** @return array<string, array{label: string, description: string}> */
    public static function catalog(): array
    {
        return [
            self::PAYMENT_RECEIVED => ['label' => 'Payment received', 'description' => 'A customer paid online at your shop.'],
            self::VOUCHER_REDEEMED => ['label' => 'Voucher used', 'description' => 'A customer activated a voucher.'],
            self::PAYMENT_ATTENTION => ['label' => 'Payment needs attention', 'description' => 'An online payment still isn\'t confirmed after automatic retries.'],
            self::ROUTER_ALERT => ['label' => 'Router alerts', 'description' => 'A router went offline, came back, or is running hot.'],
            self::BILLING_EXPIRING => ['label' => 'Subscription reminders', 'description' => 'Before your subscription ends (3 days, 1 day, on the day) and if it lapses.'],
            self::WITHDRAWAL_UPDATE => ['label' => 'Withdrawal updates', 'description' => 'A wallet withdrawal was approved, paid or rejected.'],
            self::SERVICE_HEALTH => ['label' => 'Service problems', 'description' => 'Customers can\'t get online: logins failing, or a server service is down. Sent even during quiet hours.'],
        ];
    }

    /**
     * The events this user can actually receive, for their settings screen.
     * Service problems only ever go to super admins (the VPS operators).
     *
     * @return array<string, array{label: string, description: string}>
     */
    public static function catalogFor(User $user): array
    {
        $catalog = self::catalog();
        if (! $user->isSuperAdmin()) {
            unset($catalog[self::SERVICE_HEALTH]);
        }

        return $catalog;
    }

    public static function enabledFor(User $user, string $event): bool
    {
        $preferences = is_array($user->notification_preferences) ? $user->notification_preferences : [];

        return (bool) ($preferences[$event] ?? true);
    }

    /**
     * Whether "now" falls inside the user's quiet hours (in their tenant's time zone).
     * Quiet hours only hold back phone push alerts; the in-app list still
     * records everything. A window may cross midnight (22:00-07:00).
     */
    public static function inQuietHours(User $user, ?\DateTimeInterface $now = null): bool
    {
        if (blank($user->quiet_hours_start) || blank($user->quiet_hours_end)) {
            return false;
        }

        $time = ($now ? Carbon::instance($now) : now())->setTimezone(DisplayTime::forUser($user))->format('H:i');
        $start = $user->quiet_hours_start;
        $end = $user->quiet_hours_end;

        return $start <= $end
            ? ($time >= $start && $time < $end)
            : ($time >= $start || $time < $end);
    }
}
