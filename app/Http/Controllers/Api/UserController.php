<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\StaffUserResource;
use App\Models\User;
use App\Services\UserManagementService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * "add register/assigned user to a shop the user only see the data of
 * that shop" (2026-12-11) -- lets tenant_admin register a tenant_staff
 * member and pin them to one shop via shop_id, reusing
 * UserManagementService exactly as the web admin/users page does. The
 * shop-restriction itself needs no new code at all here: every
 * TenantAccess::scopeX() method already narrows to users.shop_id (added
 * 2026-12-06), so a staff member created this way is automatically scoped
 * to that one shop's vouchers/payments/routers everywhere those scopes
 * already apply, the moment they log in.
 *
 * Deliberately tenant_admin/super_admin only, mirroring admin.users' own
 * web-side reach exactly (never listed in StaffPermissions::
 * ROUTE_PERMISSIONS at all) -- these route names (api.user-management.*)
 * are likewise never added there.
 */
class UserController extends Controller
{
    public function index(Request $request): AnonymousResourceCollection
    {
        $actor = $request->user();
        abort_unless($actor->isSuperAdmin() || $actor->isTenantAdmin(), 403);

        $users = User::query()
            ->with(['shop', 'tenant:id,company_name'])
            ->when(! $actor->isSuperAdmin(), fn ($query) => $query->where('tenant_id', $actor->tenant_id))
            // A super admin acting for one tenant (2026-12-28) can narrow to it.
            ->when($actor->isSuperAdmin() && $request->integer('tenant_id') > 0, fn ($query) => $query->where('tenant_id', $request->integer('tenant_id')))
            ->orderBy('name')
            ->get();

        return StaffUserResource::collection($users);
    }

    public function store(Request $request, UserManagementService $users): JsonResponse
    {
        $actor = $request->user();
        abort_unless($actor->isSuperAdmin() || $actor->isTenantAdmin(), 403);

        $user = $users->create($users->validated($request), $actor);

        return (new StaffUserResource($user->load(['shop', 'tenant:id,company_name'])))
            ->response()
            ->setStatusCode(201);
    }
}
