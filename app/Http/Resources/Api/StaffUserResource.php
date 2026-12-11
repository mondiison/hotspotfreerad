<?php

namespace App\Http\Resources\Api;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Backs the tenant_admin-only "Users" screen on the operator mobile app
 * (2026-12-11) -- a managed staff/admin user, not the logged-in caller
 * (see UserResource, which backs GET /api/me instead).
 */
class StaffUserResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'email' => $this->email,
            'role' => $this->role,
            'permissions' => $this->permissions ?? [],
            'shop_id' => $this->shop_id,
            'shop_name' => $this->whenLoaded('shop', fn () => $this->shop?->name),
            'is_active' => (bool) $this->is_active,
        ];
    }
}
