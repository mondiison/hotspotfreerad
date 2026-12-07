<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Platform-wide (2026-12-08): every tenant's Clients subscribe from this
 * same, super-admin-managed price list -- no tenant() relation, this model
 * is no longer tenant-owned. See ClientBillingPlanManagementService.
 */
class ClientBillingPlan extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'price' => 'decimal:2',
            'annual_price' => 'decimal:2',
            'features' => 'array',
            'is_active' => 'boolean',
        ];
    }

    public function clientSubscriptions(): HasMany
    {
        return $this->hasMany(ClientBillingSubscription::class);
    }

    public function clientBillingPayments(): HasMany
    {
        return $this->hasMany(ClientBillingPayment::class);
    }
}
