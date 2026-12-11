<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class VoucherBatch extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'archived_at' => 'datetime',
        ];
    }

    public function shop(): BelongsTo
    {
        return $this->belongsTo(Shop::class);
    }

    public function package(): BelongsTo
    {
        return $this->belongsTo(Package::class);
    }

    public function vouchers(): HasMany
    {
        return $this->hasMany(Voucher::class);
    }

    /**
     * Nothing left to sell/give out -- every voucher is either used or
     * void. Mirrors VouchersIndex's own pre-existing 'exhausted' filter
     * logic exactly (the single source of truth both now share), and is
     * the gate VoucherManagementService::archiveBatch() enforces before
     * letting a batch be archived at all.
     */
    public function isExhausted(): bool
    {
        return $this->vouchers()->exists()
            && ! $this->vouchers()->whereIn('status', ['unused', 'sold'])->exists();
    }
}
