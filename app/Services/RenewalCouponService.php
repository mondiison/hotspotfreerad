<?php

namespace App\Services;

use App\Models\Coupon;
use App\Models\PlatformSetting;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;

/**
 * The coupon offered to tenants when they renew (2026-12-28).
 *
 * A super admin can set one coupon for every tenant (Billing page) and/or a
 * specific coupon for one tenant (Tenants page or the app); the tenant's
 * own wins. The coupon is put in their renewal reminders, pre-filled on
 * their Billing page, mentioned in the "Pay by bank transfer" box, and
 * applied when the super admin records an offline payment. It is only
 * offered while CouponService would still accept it for that tenant:
 * active, not expired, not used up, not already used by them, and valid
 * for their plan.
 */
class RenewalCouponService
{
    public const SETTING_KEY = 'billing.renewal_coupon';

    public function __construct(private readonly CouponService $coupons) {}

    public function globalCouponId(): ?int
    {
        $value = Cache::remember('platform-setting:'.self::SETTING_KEY, 300, fn () => PlatformSetting::query()->where('key', self::SETTING_KEY)->value('value'));

        return isset($value['coupon_id']) ? (int) $value['coupon_id'] : null;
    }

    public function setGlobal(?int $couponId, User $actor): void
    {
        abort_unless($actor->isSuperAdmin(), 403);
        PlatformSetting::query()->updateOrCreate(['key' => self::SETTING_KEY], ['value' => ['coupon_id' => $couponId]]);
        Cache::forget('platform-setting:'.self::SETTING_KEY);
    }

    public function setForTenant(Tenant $tenant, ?int $couponId, User $actor): void
    {
        abort_unless($actor->isSuperAdmin(), 403);
        $tenant->forceFill(['renewal_coupon_id' => $couponId])->save();
    }

    /** The coupon this tenant should be offered right now, or null. */
    public function forTenant(Tenant $tenant): ?Coupon
    {
        foreach (array_unique(array_filter([$tenant->renewal_coupon_id, $this->globalCouponId()])) as $couponId) {
            $coupon = Coupon::find($couponId);
            if ($coupon && $this->usableBy($coupon, $tenant)) {
                return $coupon;
            }
        }

        return null;
    }

    public function usableBy(Coupon $coupon, Tenant $tenant): bool
    {
        $plan = $tenant->loadMissing('currentBillingSubscription.billingPlan')->currentBillingSubscription?->billingPlan;

        try {
            if ($plan) {
                $this->coupons->resolveForCheckout($coupon->code, $plan, $tenant);
            } elseif (! $coupon->is_active || ($coupon->expires_at && $coupon->expires_at->isPast())) {
                return false;
            }
        } catch (ValidationException) {
            return false;
        }

        return true;
    }

    /** e.g. "20% off", "NGN 5,000 off", "1 free month". */
    public function describe(Coupon $coupon): string
    {
        $value = (float) $coupon->discount_value;

        return match ($coupon->discount_type) {
            'percentage' => rtrim(rtrim(number_format($value, 2), '0'), '.').'% off',
            'fixed' => ($coupon->currency ?: 'NGN').' '.number_format($value).' off',
            'free_period' => (int) $value.' free '.((int) $value === 1 ? 'month' : 'months'),
            default => 'a discount',
        };
    }

    /** @return array{code: string, summary: string}|null */
    public function offerFor(Tenant $tenant): ?array
    {
        $coupon = $this->forTenant($tenant);

        return $coupon ? ['code' => $coupon->code, 'summary' => $this->describe($coupon)] : null;
    }
}
