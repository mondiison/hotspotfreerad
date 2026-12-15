<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Client extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function shops(): HasMany
    {
        return $this->hasMany(Shop::class);
    }

    public function users(): HasMany
    {
        return $this->hasMany(User::class);
    }

    public function billingSubscriptions(): HasMany
    {
        return $this->hasMany(ClientBillingSubscription::class);
    }

    public function billingPayments(): HasMany
    {
        return $this->hasMany(ClientBillingPayment::class);
    }

    public function currentBillingSubscription(): HasOne
    {
        return $this->hasOne(ClientBillingSubscription::class)->latestOfMany();
    }

    /**
     * The single checkpoint User::canAccessRoute()'s `client` branch reads
     * -- a Client with no subscription at all (shouldn't normally happen,
     * every Client is created with one) is treated the same as a lapsed
     * one: deny by default, never implicitly allow.
     *
     * Direct live report, 2026-12-15: "I was able to generate voucher and
     * redeem it while the subscription is expired." Root cause -- this
     * used to check ONLY `status`, which is a column `hotspot:enforce-
     * client-billing` only ever updates once a day (dailyAt 03:00). A
     * subscription whose trial_ends_at/current_period_ends_at had already
     * passed, but which that daily job hadn't reached yet, still read
     * `status=trialing/active` and so reported "usable" for up to 24
     * hours after it genuinely lapsed. Fixed to also check the real date
     * boundaries directly, mirroring BillingPlanLimits::
     * tenantHasUsableBillingAccess()'s own already-immediate pattern at
     * the tenant level exactly -- this method, and therefore both
     * AuthorizeClient (web) and AuthorizeClientApi (mobile), no longer
     * depend on the batch job having run first.
     */
    public function hasUsableBillingAccess(): bool
    {
        $subscription = $this->currentBillingSubscription;

        if ($subscription === null || ! in_array($subscription->status, ['active', 'trialing'], true)) {
            return false;
        }

        $periodEnded = $subscription->current_period_ends_at && $subscription->current_period_ends_at->isPast();
        $trialEnded = $subscription->status === 'trialing' && $subscription->trial_ends_at && $subscription->trial_ends_at->isPast();

        return ! ($periodEnded || $trialEnded);
    }
}
