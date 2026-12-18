<?php

namespace App\Http\Controllers\Api\Client;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\Client\PackageResource;
use App\Models\Package;
use App\Services\PackageManagementService;
use App\Support\ClientAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Arr;

/**
 * Thin JSON mirror of App\Livewire\Client\PackagesIndex -- same scope
 * (ClientAccess, not TenantAccess, since the Livewire component's own
 * docblock explains why PackageManagementService's hardcoded TenantAccess
 * check alone would be too wide for a Client) and the same deliberately
 * narrower field set (radius_group_name stays at its nullable default).
 * The fair-use fup_* fields were added 2026-12-18 as a mobile Advanced
 * option.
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
        $packages = ClientAccess::scopePackages(Package::query(), $request->user())
            ->where('is_system', false)
            ->with('shop')
            ->latest()
            ->paginate(20);

        return PackageResource::collection($packages);
    }

    public function store(Request $request, PackageManagementService $packages): JsonResponse
    {
        $data = $this->validated($request, $packages);

        $package = $packages->create($data, $request->user());

        return (new PackageResource($package->load('shop')))
            ->response()
            ->setStatusCode(201);
    }

    public function update(Request $request, Package $package, PackageManagementService $packages): PackageResource
    {
        ClientAccess::assertPackage($package, $request->user());

        $data = $this->validated($request, $packages, $package);

        $packages->update($package, $data, $request->user());

        return new PackageResource($package->fresh('shop'));
    }

    public function destroy(Request $request, Package $package): JsonResponse
    {
        ClientAccess::assertPackage($package, $request->user());

        $package->delete();

        return response()->json(['message' => 'Package deleted.']);
    }

    private function validated(Request $request, PackageManagementService $packages, ?Package $package = null): array
    {
        $user = $request->user();
        $rules = Arr::only($packages->rules($user, $package), self::EXPOSED_FIELDS);
        $rules['shop_id'] = ['required', ClientAccess::shopExistsRule($user)];

        $request->merge([
            'service_type' => $request->input('service_type', $package?->service_type ?: 'hotspot'),
        ]);

        return $packages->normalize($request->validate($rules) + ['is_active' => $request->boolean('is_active', $package?->is_active ?? false)]);
    }
}
