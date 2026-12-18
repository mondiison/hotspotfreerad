<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\Client\PackageResource;
use App\Models\Package;
use App\Services\PackageManagementService;
use App\Support\TenantAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Arr;

/**
 * Plans (packages) for tenant admins and operators on mobile (2026-12-18,
 * Phase 1). The tenant-side mirror of Api\Client\PackageController: same
 * field set and resource, but scoped via TenantAccess, which already narrows
 * an operator to their one assigned shop (list, edit, and the shop_id
 * existence rule alike). Gated by StaffPermissions::PACKAGES for operators.
 */
class PackageController extends Controller
{
    private const EXPOSED_FIELDS = [
        'shop_id', 'name', 'service_type', 'price', 'currency',
        'limit_uptime_seconds', 'data_limit_bytes', 'speed_limit_profile', 'is_active',
        'fup_data_threshold_bytes', 'fup_speed_limit_profile',
    ];

    public function index(Request $request): AnonymousResourceCollection
    {
        $filters = $request->validate([
            'shop_id' => ['nullable', 'integer'],
            'service_type' => ['nullable', 'in:hotspot,pppoe,both'],
        ]);

        $packages = TenantAccess::scopePackages(Package::query(), $request->user())
            ->where('is_system', false)
            ->when($filters['shop_id'] ?? null, fn ($query, $shopId) => $query->where('shop_id', $shopId))
            ->when($filters['service_type'] ?? null, fn ($query, $type) => $query->where('service_type', $type))
            ->with('shop')
            ->latest()
            ->paginate(50);

        return PackageResource::collection($packages);
    }

    public function store(Request $request, PackageManagementService $packages): JsonResponse
    {
        $package = $packages->create($this->validated($request, $packages), $request->user());

        return (new PackageResource($package->load('shop')))
            ->response()
            ->setStatusCode(201);
    }

    public function update(Request $request, Package $package, PackageManagementService $packages): PackageResource
    {
        TenantAccess::assertPackage($package, $request->user());

        $packages->update($package, $this->validated($request, $packages, $package), $request->user());

        return new PackageResource($package->fresh('shop'));
    }

    public function destroy(Request $request, Package $package): JsonResponse
    {
        TenantAccess::assertPackage($package, $request->user());
        abort_if($package->is_system, 403);

        $package->delete();

        return response()->json(['message' => 'Plan deleted.']);
    }

    private function validated(Request $request, PackageManagementService $packages, ?Package $package = null): array
    {
        $user = $request->user();
        $rules = Arr::only($packages->rules($user, $package), self::EXPOSED_FIELDS);
        $rules['shop_id'] = ['required', TenantAccess::shopExistsRule($user)];

        $request->merge([
            'service_type' => $request->input('service_type', $package?->service_type ?: 'hotspot'),
        ]);

        return $packages->normalize($request->validate($rules) + ['is_active' => $request->boolean('is_active', $package?->is_active ?? true)]);
    }
}
