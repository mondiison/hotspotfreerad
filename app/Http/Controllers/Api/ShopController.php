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
        $shops = TenantAccess::scopeShops(Shop::query(), $request->user())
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
}
