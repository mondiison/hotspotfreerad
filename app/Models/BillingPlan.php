<?php

namespace App\Models;

use App\Support\PaymentGatewayCatalog;
use App\Support\PricingRegions;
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
            'regional_prices' => 'array',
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

    /** This plan's monthly price in a currency, or null when it has none. */
    public function priceIn(?string $currency): ?float
    {
        $currency = strtoupper((string) $currency);

        if ($currency === strtoupper((string) $this->currency)) {
            return (float) $this->monthly_price;
        }

        $price = ((array) ($this->regional_prices ?? []))[$currency] ?? null;

        return is_numeric($price) ? (float) $price : null;
    }

    /**
     * What to show a visitor who prefers $currency: that price if set,
     * otherwise USD, otherwise the base price.
     *
     * @return array{amount: float, currency: string}
     */
    public function displayPrice(?string $currency): array
    {
        return $this->firstPrice([$currency, PricingRegions::DEFAULT_CURRENCY]);
    }

    /**
     * What to charge a tenant: their own currency if this plan is priced in
     * it, otherwise USD, otherwise the base price. With $gateway, only
     * currencies that gateway can charge in are considered.
     *
     * @return array{amount: float, currency: string}
     */
    public function chargeFor(?Tenant $tenant, ?string $gateway = null): array
    {
        return $this->firstPrice([$tenant?->currencyCode(), PricingRegions::DEFAULT_CURRENCY], $gateway);
    }

    /**
     * @param  list<string|null>  $preferred
     * @return array{amount: float, currency: string}
     */
    private function firstPrice(array $preferred, ?string $gateway = null): array
    {
        foreach ($preferred as $currency) {
            if (blank($currency)) {
                continue;
            }

            $amount = $this->priceIn($currency);
            if ($amount !== null && ($gateway === null || PaymentGatewayCatalog::supportsCurrency($gateway, $currency))) {
                return ['amount' => $amount, 'currency' => strtoupper($currency)];
            }
        }

        return ['amount' => (float) $this->monthly_price, 'currency' => strtoupper((string) $this->currency)];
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
