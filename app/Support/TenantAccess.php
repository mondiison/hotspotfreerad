<?php

namespace App\Support;

use App\Models\Client;
use App\Models\Expense;
use App\Models\Package;
use App\Models\PosDevice;
use App\Models\PppoeSubscriber;
use App\Models\Router;
use App\Models\Shop;
use App\Models\Subscription;
use App\Models\TrustedWifiDevice;
use App\Models\User;
use App\Models\Voucher;
use App\Models\VoucherBatch;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Exists;

class TenantAccess
{
    /**
     * 2026-12-06: a staff member confined to one shop (users.shop_id) sees a
     * narrower slice of the tenant than a normal tenant_staff/tenant_admin
     * would -- this is additive on top of the existing tenant filter, never
     * a replacement for it, and is a no-op for anyone with shop_id null
     * (tenant_admin/super_admin always, and any staff member meant to roam
     * across every shop in the tenant).
     */
    private static function restrictToAssignedShop(Builder $query, User $user, string $shopIdColumn = 'shop_id'): Builder
    {
        return $user->shop_id
            ? $query->where($shopIdColumn, $user->shop_id)
            : $query;
    }

    public static function scopeShops(Builder $query, User $user): Builder
    {
        $query = $user->isSuperAdmin()
            ? $query
            : $query->where('tenant_id', $user->tenant_id);

        return self::restrictToAssignedShop($query, $user, 'id');
    }

    /**
     * Client (the new reseller-tier model, 2026-11-12) has a direct
     * tenant_id of its own -- same shape as Shop's, not transitive like
     * routers/packages/etc.
     */
    public static function scopeClients(Builder $query, User $user): Builder
    {
        return $user->isSuperAdmin()
            ? $query
            : $query->where('tenant_id', $user->tenant_id);
    }

    public static function assertClient(Client $client, User $user): void
    {
        abort_unless($user->isSuperAdmin() || $client->tenant_id === $user->tenant_id, 403);
    }

    public static function scopeRouters(Builder $query, User $user): Builder
    {
        $query = $user->isSuperAdmin()
            ? $query
            : $query->whereHas('shop', fn (Builder $shop) => $shop->where('tenant_id', $user->tenant_id));

        return self::restrictToAssignedShop($query, $user);
    }

    public static function scopePackages(Builder $query, User $user): Builder
    {
        $query = $user->isSuperAdmin()
            ? $query
            : $query->whereHas('shop', fn (Builder $shop) => $shop->where('tenant_id', $user->tenant_id));

        return self::restrictToAssignedShop($query, $user);
    }

    public static function scopePayments(Builder $query, User $user): Builder
    {
        $query = $user->isSuperAdmin()
            ? $query
            : $query->whereHas('shop', fn (Builder $shop) => $shop->where('tenant_id', $user->tenant_id));

        return self::restrictToAssignedShop($query, $user);
    }

    public static function scopeExpenses(Builder $query, User $user): Builder
    {
        return $user->isSuperAdmin()
            ? $query
            : $query->where('tenant_id', $user->tenant_id);
    }

    public static function scopeExpenseCategories(Builder $query, User $user): Builder
    {
        return $user->isSuperAdmin()
            ? $query
            : $query->where(function (Builder $query) use ($user): void {
                $query->whereNull('tenant_id')
                    ->orWhere('tenant_id', $user->tenant_id);
            });
    }

    public static function scopeSubscriptions(Builder $query, User $user): Builder
    {
        $query = $user->isSuperAdmin()
            ? $query
            : $query->whereHas('shop', fn (Builder $shop) => $shop->where('tenant_id', $user->tenant_id));

        return self::restrictToAssignedShop($query, $user);
    }

    public static function scopeCustomers(Builder $query, User $user): Builder
    {
        $query = $user->isSuperAdmin()
            ? $query
            : $query->whereHas('shop', fn (Builder $shop) => $shop->where('tenant_id', $user->tenant_id));

        return self::restrictToAssignedShop($query, $user);
    }

    public static function scopePppoeSubscribers(Builder $query, User $user): Builder
    {
        $query = $user->isSuperAdmin()
            ? $query
            : $query->whereHas('shop', fn (Builder $shop) => $shop->where('tenant_id', $user->tenant_id));

        return self::restrictToAssignedShop($query, $user);
    }

    public static function scopePosDevices(Builder $query, User $user): Builder
    {
        $query = $user->isSuperAdmin()
            ? $query
            : $query->whereHas('shop', fn (Builder $shop) => $shop->where('tenant_id', $user->tenant_id));

        return self::restrictToAssignedShop($query, $user);
    }

    public static function scopeTrustedWifiDevices(Builder $query, User $user): Builder
    {
        $query = $user->isSuperAdmin()
            ? $query
            : $query->whereHas('shop', fn (Builder $shop) => $shop->where('tenant_id', $user->tenant_id));

        return self::restrictToAssignedShop($query, $user);
    }

    public static function scopeVoucherBatches(Builder $query, User $user): Builder
    {
        $query = $user->isSuperAdmin()
            ? $query
            : $query->whereHas('shop', fn (Builder $shop) => $shop->where('tenant_id', $user->tenant_id));

        return self::restrictToAssignedShop($query, $user);
    }

    public static function scopeVouchers(Builder $query, User $user): Builder
    {
        $query = $user->isSuperAdmin()
            ? $query
            : $query->whereHas('shop', fn (Builder $shop) => $shop->where('tenant_id', $user->tenant_id));

        return self::restrictToAssignedShop($query, $user);
    }

    public static function assertShop(Shop $shop, User $user): void
    {
        abort_unless($user->isSuperAdmin() || $shop->tenant_id === $user->tenant_id, 403);

        // 2026-12-06: every other assertX() funnels through here, so a
        // shop-restricted staff member (users.shop_id) is blocked from
        // acting on any shop but their own in one place, for free.
        abort_unless(! $user->shop_id || $shop->id === $user->shop_id, 403);
    }

    public static function assertRouter(Router $router, User $user): void
    {
        $router->loadMissing('shop');

        self::assertShop($router->shop, $user);
    }

    public static function assertPackage(Package $package, User $user): void
    {
        $package->loadMissing('shop');

        self::assertShop($package->shop, $user);
    }

    public static function assertExpense(Expense $expense, User $user): void
    {
        abort_unless($user->isSuperAdmin() || $expense->tenant_id === $user->tenant_id, 403);
    }

    public static function assertSubscription(Subscription $subscription, User $user): void
    {
        $subscription->loadMissing('shop');

        self::assertShop($subscription->shop, $user);
    }

    public static function assertPppoeSubscriber(PppoeSubscriber $subscriber, User $user): void
    {
        $subscriber->loadMissing('shop');

        self::assertShop($subscriber->shop, $user);
    }

    public static function assertPosDevice(PosDevice $device, User $user): void
    {
        $device->loadMissing('shop');

        self::assertShop($device->shop, $user);
    }

    public static function assertTrustedWifiDevice(TrustedWifiDevice $device, User $user): void
    {
        $device->loadMissing('shop');

        self::assertShop($device->shop, $user);
    }

    public static function assertVoucherBatch(VoucherBatch $batch, User $user): void
    {
        $batch->loadMissing('shop');

        self::assertShop($batch->shop, $user);
    }

    public static function assertVoucher(Voucher $voucher, User $user): void
    {
        $voucher->loadMissing('shop');

        self::assertShop($voucher->shop, $user);
    }

    public static function shopExistsRule(User $user): Exists
    {
        $rule = Rule::exists('shops', 'id');

        if (! $user->isSuperAdmin()) {
            $rule = $rule->where('tenant_id', $user->tenant_id);
        }

        return $user->shop_id ? $rule->where('id', $user->shop_id) : $rule;
    }
}
