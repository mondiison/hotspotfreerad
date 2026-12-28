<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\ShopResource;
use App\Models\Shop;
use App\Services\ShopManagementService;
use App\Support\TenantAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * index() backs the voucher-creation shop/package picker, plus -- as of
 * 2026-12-11 -- the Reports shop filter and the user-registration
 * shop-assignment picker, which is why api.shops widened from VOUCHERS-only
 * to `true` in StaffPermissions (see that file's own comment).
 */
class ShopController extends Controller
{
    public function index(Request $request): AnonymousResourceCollection
    {
        $user = $request->user();
        // A super admin acting for one tenant (2026-12-28) can narrow to it.
        $tenantId = $user->isSuperAdmin() ? $request->integer('tenant_id') : 0;

        $shops = TenantAccess::scopeShops(Shop::query(), $user)
            ->when($tenantId > 0, fn ($query) => $query->where('tenant_id', $tenantId))
            ->when($user->isSuperAdmin(), fn ($query) => $query->with('tenant:id,company_name'))
            ->with(['packages' => fn ($query) => $query
                ->where('is_active', true)
                ->whereIn('service_type', ['hotspot', 'both'])
                ->orderBy('price')])
            ->orderBy('name')
            ->get();

        return ShopResource::collection($shops);
    }

    /**
     * "tenant admin should be able to register shop" (2026-12-11) --
     * deliberately tenant_admin/super_admin only, mirroring admin.shops'
     * own web-side reach exactly (that route is simply never listed in
     * StaffPermissions::ROUTE_PERMISSIONS, so tenant_staff is denied by
     * default there too). This route's own name (api.shop-management.store)
     * is likewise never added to that map -- the explicit check here is
     * belt-and-braces on top of that deny-by-default, the same layered
     * pattern RouterController::show()'s own abort_unless() already
     * established for a route whose base prefix IS otherwise reachable.
     */
    public function store(Request $request, ShopManagementService $shops): JsonResponse
    {
        abort_unless($request->user()->isSuperAdmin() || $request->user()->isTenantAdmin(), 403);

        if (! $request->user()->isSuperAdmin()) {
            $request->merge(['tenant_id' => $request->user()->tenant_id]);
        }

        $shop = $shops->create($shops->validated($request), $request->user());

        return (new ShopResource($shop))
            ->response()
            ->setStatusCode(201);
    }

    /**
     * A shop's full settings for the app's Edit shop screen (2026-12-26).
     * Same reach as store(): tenant admins and super admins only.
     */
    public function show(Request $request, Shop $shop): JsonResponse
    {
        abort_unless($request->user()->isSuperAdmin() || $request->user()->isTenantAdmin(), 403);
        TenantAccess::assertShop($shop, $request->user());

        return response()->json(['data' => self::settingsPayload($shop)]);
    }

    /**
     * Saves every field at once: ShopManagementService::normalize() turns
     * a missing switch into false, so the app always sends the full form.
     */
    public function update(Request $request, Shop $shop, ShopManagementService $shops): JsonResponse
    {
        abort_unless($request->user()->isSuperAdmin() || $request->user()->isTenantAdmin(), 403);
        TenantAccess::assertShop($shop, $request->user());

        $request->merge(['tenant_id' => $shop->tenant_id]);
        $shop = $shops->update($shop, $shops->validated($request), $request->user());

        return response()->json(['data' => self::settingsPayload($shop->refresh())]);
    }

    /** @return array<string, mixed> */
    private static function settingsPayload(Shop $shop): array
    {
        return [
            'id' => $shop->id,
            'name' => $shop->name,
            'location_city' => $shop->location_city,
            'contact_phone' => $shop->contact_phone,
            'is_active' => (bool) $shop->is_active,
            'allow_test_access' => (bool) $shop->allow_test_access,
            'auto_recover_mac_changes' => (bool) $shop->auto_recover_mac_changes,
            'collect_customer_phone' => (bool) $shop->collect_customer_phone,
            'collect_customer_email' => (bool) $shop->collect_customer_email,
            'require_customer_phone' => (bool) $shop->require_customer_phone,
            'pppoe_expiry_reminders_enabled' => (bool) $shop->pppoe_expiry_reminders_enabled,
            'trial_enabled' => (bool) $shop->trial_enabled,
            'trial_duration_minutes' => (int) ($shop->trial_duration_minutes ?: 15),
            'trial_max_uses_per_day' => (int) ($shop->trial_max_uses_per_day ?: 1),
            'trial_speed_limit_profile' => $shop->trial_speed_limit_profile ?: '1M/1M',
        ];
    }
}
