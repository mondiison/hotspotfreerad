<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * An append-only ledger row, never updated in place -- see the
 * create_coupon_redemptions_table migration's own docblock for why this
 * exists instead of a mutable counter on Coupon itself.
 */
class CouponRedemption extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'discount_amount' => 'decimal:2',
            'payload' => 'array',
        ];
    }

    public function coupon(): BelongsTo
    {
        return $this->belongsTo(Coupon::class);
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function tenantBillingSubscription(): BelongsTo
    {
        return $this->belongsTo(TenantBillingSubscription::class);
    }
}
