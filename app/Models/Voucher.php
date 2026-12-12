<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Voucher extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'used_at' => 'datetime',
            'sold_at' => 'datetime',
            'sale_amount' => 'decimal:2',
        ];
    }

    public function batch(): BelongsTo
    {
        return $this->belongsTo(VoucherBatch::class, 'voucher_batch_id');
    }

    public function shop(): BelongsTo
    {
        return $this->belongsTo(Shop::class);
    }

    public function package(): BelongsTo
    {
        return $this->belongsTo(Package::class);
    }

    public function subscription(): BelongsTo
    {
        return $this->belongsTo(Subscription::class);
    }

    public function soldBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'sold_by_user_id');
    }

    public function payment(): HasOne
    {
        return $this->hasOne(Payment::class);
    }

    /**
     * "when a voucher batch is open the top rows should be the unused not
     * redeemed" (2026-12-12) -- a batch's codes were ordered purely
     * alphabetically by `code`, mixing used/void codes in among the
     * unused ones a tenant is actually looking for (to hand one out, or
     * to check what's left to sell). A plain CASE expression (not
     * MySQL-only FIELD()) so this works identically against SQLite in
     * tests and MySQL in production -- `code` stays the tie-breaker
     * within each status for a stable, predictable order.
     */
    public function scopeOrderedForDisplay(Builder $query): void
    {
        $query->orderByRaw("
            CASE status
                WHEN 'unused' THEN 0
                WHEN 'sold' THEN 1
                WHEN 'used' THEN 2
                WHEN 'void' THEN 3
                ELSE 4
            END
        ")->orderBy('code');
    }
}
