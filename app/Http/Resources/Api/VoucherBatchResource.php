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
            // Mirrors VoucherBatch::isExhausted() exactly, but computed
            // from already-eager-loaded withCount() values when they're
            // present (the index() listing) to avoid an N+1 -- falls back
            // to the real method (two small EXISTS queries) on show(),
            // which never eager-loads these counts since the full
            // vouchers relation is already loaded there instead.
            'is_exhausted' => $this->vouchers_count !== null
                ? ($this->vouchers_count > 0 && $this->unused_vouchers_count === 0 && $this->sold_vouchers_count === 0)
                : $this->isExhausted(),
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
