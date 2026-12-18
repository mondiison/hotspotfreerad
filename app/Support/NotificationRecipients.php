<?php

namespace App\Support;

use App\Models\Shop;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Collection;

/**
 * Who hears about what (2026-12-18, Phase 4):
 * - shop activity (sales, vouchers, payment problems) goes to that shop's
 *   operators, the tenant admins, and the shop's Client users;
 * - tenant-level matters (billing, withdrawals) go to tenant admins only.
 */
class NotificationRecipients
{
    /** @return Collection<int, User> */
    public static function forShop(Shop $shop): Collection
    {
        return User::query()
            ->where('is_active', true)
            ->where(function ($query) use ($shop): void {
                $query
                    ->where(fn ($q) => $q->where('tenant_id', $shop->tenant_id)->where('role', 'tenant_admin'))
                    ->orWhere(fn ($q) => $q->where('tenant_id', $shop->tenant_id)->where('role', 'tenant_staff')->where('shop_id', $shop->id))
                    ->when($shop->client_id, fn ($q) => $q->orWhere(fn ($c) => $c->where('role', 'client')->where('client_id', $shop->client_id)));
            })
            ->get();
    }

    /** @return Collection<int, User> */
    public static function tenantAdmins(Tenant|int $tenant): Collection
    {
        return User::query()
            ->where('is_active', true)
            ->where('role', 'tenant_admin')
            ->where('tenant_id', $tenant instanceof Tenant ? $tenant->id : $tenant)
            ->get();
    }
}
