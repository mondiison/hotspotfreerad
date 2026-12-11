<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * 2026-12-11: connects HotspotFreeRAD's own platform billing (tenant pays
 * the platform) to a real coupon mechanism -- see CouponService's own
 * docblock for the full checkout/redemption flow. `discount_type` doubles
 * as this feature's "type" (percentage|fixed|free_period); an empty
 * billingPlans() relation means "valid for every active plan," not
 * "valid for none."
 */
class Coupon extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'discount_value' => 'decimal:2',
            'is_active' => 'boolean',
            'expires_at' => 'datetime',
        ];
    }

    public function billingPlans(): BelongsToMany
    {
        return $this->belongsToMany(BillingPlan::class, 'coupon_billing_plan');
    }

    public function redemptions(): HasMany
    {
        return $this->hasMany(CouponRedemption::class);
    }

    /**
     * Whether this coupon currently has no plan restriction at all --
     * CouponService::resolveForCheckout() uses this directly rather than
     * every caller re-checking billingPlans()->isEmpty() itself.
     */
    public function appliesToEveryPlan(): bool
    {
        return $this->billingPlans()->doesntExist();
    }
}
