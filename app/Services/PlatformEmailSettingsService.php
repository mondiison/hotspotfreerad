<?php

namespace App\Services;

use App\Models\PlatformSetting;
use App\Models\User;
use Illuminate\Support\Facades\Cache;

/**
 * Which kinds of email the platform sends (2026-12-28).
 *
 * A super admin can switch a whole kind of email off for everyone to keep
 * mail volume down, for example router offline/online emails, which are
 * the most frequent. In-app and push notifications are not affected; each
 * user's own "email me" switch still applies on top of these.
 */
class PlatformEmailSettingsService
{
    public const SETTING_KEY = 'notifications.email';

    public const ROUTER_STATUS = 'router_status';

    public const ROUTER_LOAD = 'router_load';

    public const BILLING_REMINDERS = 'billing_reminders';

    /** @return array<string, array{label: string, description: string}> */
    public static function catalog(): array
    {
        return [
            self::ROUTER_STATUS => ['label' => 'Router offline / back online', 'description' => 'When a router stops responding for 3 minutes, and when it comes back.'],
            self::ROUTER_LOAD => ['label' => 'Router high CPU / RAM', 'description' => 'When a router stays above 85% for 3 minutes (at most once an hour).'],
            self::BILLING_REMINDERS => ['label' => 'Subscription reminders', 'description' => 'Renewal reminders to tenant admins, with the renewal coupon if one is set.'],
        ];
    }

    /** @return array<string, bool> */
    public function settings(): array
    {
        $stored = (array) (Cache::remember('platform-setting:'.self::SETTING_KEY, 300, fn () => PlatformSetting::query()->where('key', self::SETTING_KEY)->value('value')) ?? []);

        return collect(self::catalog())->mapWithKeys(fn ($meta, $key) => [$key => (bool) ($stored[$key] ?? true)])->all();
    }

    public function enabled(string $kind): bool
    {
        return $this->settings()[$kind] ?? true;
    }

    /** @param  array<string, bool>  $values */
    public function update(array $values, User $actor): void
    {
        abort_unless($actor->isSuperAdmin(), 403);

        $clean = collect(self::catalog())->mapWithKeys(fn ($meta, $key) => [$key => (bool) ($values[$key] ?? false)])->all();
        PlatformSetting::query()->updateOrCreate(['key' => self::SETTING_KEY], ['value' => $clean]);
        Cache::forget('platform-setting:'.self::SETTING_KEY);
    }
}
