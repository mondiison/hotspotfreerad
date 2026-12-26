<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class BillingPlan extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'monthly_price' => 'decimal:2',
            'features' => 'array',
            'is_active' => 'boolean',
            'supports_wallet' => 'boolean',
            'wallet_commission_rate' => 'decimal:2',
            'supports_client_reselling' => 'boolean',
            'default_client_commission_rate' => 'decimal:2',
            'supports_lan' => 'boolean',
            'supports_staff_wifi' => 'boolean',
            'supports_pos' => 'boolean',
            'supports_pppoe' => 'boolean',
            'supports_premium_hotspot_templates' => 'boolean',
            'supports_setup_flyer' => 'boolean',
            'supports_remove_powered_by' => 'boolean',
            'supports_portal_customization' => 'boolean',
            'supports_anti_tethering' => 'boolean',
            'supports_content_filter' => 'boolean',
        ];
    }

    public function tenantSubscriptions(): HasMany
    {
        return $this->hasMany(TenantBillingSubscription::class);
    }

    public function platformBillingPayments(): HasMany
    {
        return $this->hasMany(PlatformBillingPayment::class);
    }

    public function coupons(): BelongsToMany
    {
        return $this->belongsToMany(Coupon::class, 'coupon_billing_plan');
    }
}
