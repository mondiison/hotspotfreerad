<?php

namespace App\Http\Resources\Api\Client;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Fuller than the shared Api\PackageResource (which only ever needs to
 * describe a package embedded inside a voucher batch) -- a Client managing
 * their own packages also needs shop_id/is_active to drive the edit form
 * and the active/inactive toggle.
 */
class PackageResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'shop_id' => $this->shop_id,
            'shop_name' => $this->whenLoaded('shop', fn () => $this->shop?->name),
            'name' => $this->name,
            'service_type' => $this->service_type,
            'price' => (float) $this->price,
            'currency' => $this->currency,
            'limit_uptime_seconds' => $this->limit_uptime_seconds,
            'data_limit_bytes' => $this->data_limit_bytes,
            'speed_limit_profile' => $this->speed_limit_profile,
            'fup_data_threshold_bytes' => $this->fup_data_threshold_bytes,
            'fup_speed_limit_profile' => $this->fup_speed_limit_profile,
            'is_active' => (bool) $this->is_active,
        ];
    }
}
