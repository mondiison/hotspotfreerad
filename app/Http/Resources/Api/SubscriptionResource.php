<?php

namespace App\Http\Resources\Api;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * "Customer/subscription management" mobile gap (2026-12-12) -- backs the
 * operator app's "Access" screen, the mobile sibling of
 * Livewire\Admin\SubscriptionsIndex's own table.
 */
class SubscriptionResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'mac_address' => $this->mac_address,
            'device_hostname' => $this->device_hostname,
            'is_active' => $this->expires_at?->isFuture() ?? false,
            'is_throttled' => (bool) $this->is_throttled,
            'is_paid' => $this->payment_id !== null,
            'starts_at' => $this->starts_at?->toIso8601String(),
            'expires_at' => $this->expires_at?->toIso8601String(),
            'shop' => [
                'id' => $this->shop->id,
                'name' => $this->shop->name,
            ],
            'package' => new PackageResource($this->whenLoaded('package') ?: $this->package),
        ];
    }
}
