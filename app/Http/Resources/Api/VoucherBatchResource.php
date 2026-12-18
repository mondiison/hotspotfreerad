<?php

namespace App\Http\Resources\Api;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class VoucherBatchResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'status' => $this->status,
            'quantity' => $this->quantity,
            'code_length' => $this->code_length,
            'prefix' => $this->prefix,
            'notes' => $this->notes,
            'created_at' => $this->created_at?->toIso8601String(),
            'archived_at' => $this->archived_at?->toIso8601String(),
            // Phase 5 (2026-12-18): what a printed voucher's QR code encodes,
            // with {code} replaced per voucher.
            'qr_url_template' => 'http://'.config('services.mikrotik.hotspot_dns_name').'/login?voucher={code}',
            // Mirrors VoucherBatch::isExhausted() exactly, but computed
            // from already-eager-loaded withCount() values when they're
            // present (the index() listing) to avoid an N+1 -- falls back
            // to the real method (two small EXISTS queries) on show(),
            // which never eager-loads these counts since the full
            // vouchers relation is already loaded there instead.
            'is_exhausted' => $this->vouchers_count !== null
                ? ($this->vouchers_count > 0 && $this->unused_vouchers_count === 0 && $this->sold_vouchers_count === 0)
                : $this->isExhausted(),
            // "if it's 20 voucher batch it should show 1 of 20 used"
            // (2026-12-14, direct request) -- the web admin's own per-batch
            // Sold/Used/Unused/Voided table columns (vouchers-index.blade.php)
            // never had a mobile equivalent at all. Same "use the
            // withCount() alias when present (index()), otherwise count the
            // eager-loaded vouchers relation directly (show())" shape as
            // is_exhausted just above.
            'used_vouchers_count' => $this->used_vouchers_count
                ?? $this->whenLoaded('vouchers', fn () => $this->vouchers->where('status', 'used')->count(), 0),
            'unused_vouchers_count' => $this->unused_vouchers_count
                ?? $this->whenLoaded('vouchers', fn () => $this->vouchers->where('status', 'unused')->count(), 0),
            'sold_vouchers_count' => $this->sold_vouchers_count
                ?? $this->whenLoaded('vouchers', fn () => $this->vouchers->where('status', 'sold')->count(), 0),
            'void_vouchers_count' => $this->void_vouchers_count
                ?? $this->whenLoaded('vouchers', fn () => $this->vouchers->where('status', 'void')->count(), 0),
            'shop' => [
                'id' => $this->shop->id,
                'name' => $this->shop->name,
            ],
            'package' => new PackageResource($this->whenLoaded('package') ?: $this->package),
            // Only ever eager-loaded on the batch-detail endpoint (the list
            // endpoint intentionally omits it -- a batch can have up to 500
            // vouchers, no reason to ship that payload on every list row).
            'vouchers' => VoucherResource::collection($this->whenLoaded('vouchers')),
        ];
    }
}
