<?php

namespace App\Http\Resources\Api;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Carbon;

class PosDeviceResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'device_name' => $this->device_name,
            'mac_address' => $this->mac_address,
            'owner_name' => $this->owner_name,
            'phone' => $this->phone,
            'email' => $this->email,
            'is_active' => (bool) $this->is_active,
            'is_currently_active' => $this->isCurrentlyActive(),
            'starts_at' => $this->starts_at?->toIso8601String(),
            'expires_at' => $this->expires_at?->toIso8601String(),
            // Set by PosDeviceController::index() from live RADIUS accounting.
            'is_online' => filled($this->connected_since),
            'connected_since' => $this->connected_since ? Carbon::parse($this->connected_since)->toIso8601String() : null,
            'last_renewed_at' => $this->relationLoaded('latestPayment') ? $this->latestPayment?->paid_at?->toIso8601String() : null,
            'payments_count' => $this->payments_count,
            'shop' => [
                'id' => $this->shop->id,
                'name' => $this->shop->name,
            ],
            'package' => new PackageResource($this->whenLoaded('package') ?: $this->package),
        ];
    }
}
