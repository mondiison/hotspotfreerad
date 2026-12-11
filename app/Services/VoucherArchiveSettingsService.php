<?php

namespace App\Services;

use App\Models\PlatformSetting;
use App\Models\User;
use Illuminate\Support\Facades\Cache;

/**
 * 2026-12-11, direct request ("archived for maximum of set days by
 * superadmin"): the platform-wide retention window an archived voucher
 * batch gets before hotspot:prune-archived-voucher-batches permanently
 * deletes it. Mirrors WalletWithdrawalFeeSettingsService's exact
 * PlatformSetting-backed, cached-read/cache-busted-write shape for the
 * same kind of small, rarely-changed platform configuration -- a live,
 * superadmin-editable UI setting, deliberately not a .env/config() value
 * the way router-metrics/security-activity retention already are
 * elsewhere in this codebase (those were never asked to be admin-editable
 * at runtime; this one explicitly was).
 */
class VoucherArchiveSettingsService
{
    private const KEY = 'vouchers.archive_retention_days';

    public const DEFAULT_RETENTION_DAYS = 30;

    public const MIN_RETENTION_DAYS = 1;

    public const MAX_RETENTION_DAYS = 365;

    public function retentionDays(): int
    {
        $stored = Cache::remember($this->cacheKey(), now()->addMinutes(10), function (): array {
            $setting = PlatformSetting::query()->where('key', self::KEY)->first();

            return is_array($setting?->value) ? $setting->value : [];
        });

        return (int) ($stored['days'] ?? self::DEFAULT_RETENTION_DAYS);
    }

    public function update(int $days, User $actor): void
    {
        abort_unless($actor->isSuperAdmin(), 403);

        $days = max(self::MIN_RETENTION_DAYS, min(self::MAX_RETENTION_DAYS, $days));

        PlatformSetting::query()->updateOrCreate(['key' => self::KEY], [
            'value' => ['days' => $days],
        ]);

        Cache::forget($this->cacheKey());
    }

    private function cacheKey(): string
    {
        return 'platform-payment-settings:'.self::KEY;
    }
}
