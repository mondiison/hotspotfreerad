<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Package;
use App\Models\Router;
use App\Models\Shop;
use App\Models\Tenant;
use App\Models\VoucherBatch;
use App\Services\DashboardAttentionService;
use App\Support\RadiusAccountingStats;
use App\Support\TenantAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * "the kpi and stats on the mobile app have not change" (2026-12-12) --
 * the Home screen's own window onto the exact same "Needs Your Attention"
 * figures the web admin dashboard already shows, via the shared
 * DashboardAttentionService (see that class's own docblock for why this
 * was extracted rather than guessed at a second time). Universally
 * reachable the same way admin.dashboard itself is -- every authenticated
 * tenant user sees their own tenant's oversight figures regardless of
 * individual staff permissions, matching StaffPermissions' own
 * `true` entry for admin.dashboard.
 *
 * Both endpoints take optional `tenant_id`/`shop_id` (2027-01-02, the
 * super admin's Home filter). They only ever narrow what TenantAccess
 * already allows.
 */
class DashboardController extends Controller
{
    public function attention(Request $request, DashboardAttentionService $attention): JsonResponse
    {
        [$tenantId, $shopId] = $this->filters($request);

        return response()->json($attention->summary($request->user(), $tenantId, $shopId));
    }

    /**
     * The four Home tiles in one call: shops, routers online, voucher batches
     * and active plans, for the chosen tenant/shop. A super admin also gets
     * the tenant and shop lists to pick from.
     */
    public function glance(Request $request, DashboardAttentionService $attention, RadiusAccountingStats $radiusStats): JsonResponse
    {
        $user = $request->user();
        [$tenantId, $shopId] = $this->filters($request);
        $shopIds = $attention->shopIds($user, $tenantId, $shopId);

        $routers = TenantAccess::scopeRouters(Router::query(), $user)->whereIn('shop_id', $shopIds)->get();
        $radiusStats->refreshRouterHealth($routers);

        $payload = [
            'shops' => $shopIds->count(),
            'routers' => $routers->count(),
            'routers_online' => $routers->where('detected_status', 'Online')->count(),
            'voucher_batches' => TenantAccess::scopeVoucherBatches(VoucherBatch::query(), $user)
                ->whereIn('shop_id', $shopIds)
                ->whereNull('archived_at')
                ->where('status', '!=', 'void')
                ->count(),
            'active_plans' => TenantAccess::scopePackages(Package::query(), $user)
                ->whereIn('shop_id', $shopIds)
                ->where('is_active', true)
                ->where('is_system', false)
                ->count(),
        ];

        if ($user->isSuperAdmin()) {
            $payload['tenants'] = Tenant::query()->orderBy('company_name')->get(['id', 'company_name'])
                ->map(fn (Tenant $tenant) => ['id' => $tenant->id, 'name' => $tenant->company_name])
                ->values();
            $payload['shop_options'] = Shop::query()
                ->when($tenantId, fn ($query) => $query->where('tenant_id', $tenantId))
                ->orderBy('name')
                ->get(['id', 'name', 'tenant_id'])
                ->map(fn (Shop $shop) => ['id' => $shop->id, 'name' => $shop->name, 'tenant_id' => $shop->tenant_id])
                ->values();
        }

        return response()->json($payload);
    }

    /** @return array{0: ?int, 1: ?int} */
    private function filters(Request $request): array
    {
        $tenantId = $request->integer('tenant_id') ?: null;
        $shopId = $request->integer('shop_id') ?: null;

        return [$tenantId, $shopId];
    }
}
