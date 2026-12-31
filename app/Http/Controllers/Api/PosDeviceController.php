<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\PosDeviceResource;
use App\Models\PosDevice;
use App\Services\PosDeviceManagementService;
use App\Support\PosConnectionStatus;
use App\Support\TenantAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * "another gap left... POS devices" (2026-12-12) -- the mobile sibling of
 * Livewire\Admin\PosDevicesIndex, same PosDeviceManagementService/filter
 * shape underneath so the two can't drift apart. Gated by
 * StaffPermissions::POS, the exact same permission the web
 * admin.pos-devices route already requires. Unlike PppoeSubscriberController,
 * this has no dedicated packages() endpoint -- POS packages are
 * service_type in [hotspot, both], the exact same filter
 * ShopController::index() already applies to the shopsProvider's own
 * package list, so the mobile create form reuses that directly.
 */
class PosDeviceController extends Controller
{
    public function index(Request $request): AnonymousResourceCollection
    {
        $validated = $request->validate([
            'shop_id' => ['nullable', 'integer'],
            'status' => ['nullable', 'string', 'in:online,active,expiring_soon,expired,disabled'],
            'search' => ['nullable', 'string', 'max:255'],
        ]);

        $query = TenantAccess::scopePosDevices(PosDevice::query(), $request->user())
            ->with(['shop', 'package', 'latestPayment'])
            ->withCount('payments');

        if (filled($validated['shop_id'] ?? null)) {
            $query->where('shop_id', $validated['shop_id']);
        }

        if (filled($validated['search'] ?? null)) {
            $search = $validated['search'];
            $query->where(function ($query) use ($search): void {
                $query->where('device_name', 'like', "%{$search}%")
                    ->orWhere('mac_address', 'like', "%{$search}%")
                    ->orWhere('owner_name', 'like', "%{$search}%")
                    ->orWhereHas('shop', fn ($shop) => $shop->where('name', 'like', "%{$search}%"));
            });
        }

        match ($validated['status'] ?? null) {
            'active' => $query->where('is_active', true)
                ->where(fn ($query) => $query->whereNull('expires_at')->orWhere('expires_at', '>', now())),
            'expiring_soon' => $query->where('is_active', true)
                ->whereBetween('expires_at', [now(), now()->addDays(7)]),
            'expired' => $query->whereNotNull('expires_at')->where('expires_at', '<=', now()),
            'disabled' => $query->where('is_active', false),
            'online' => PosConnectionStatus::scopeOnline($query),
            default => null,
        };

        $devices = $query->orderByDesc('created_at')->paginate(25);
        $online = PosConnectionStatus::onlineSince($devices->pluck('mac_address'));
        $devices->each(fn (PosDevice $device) => $device->setAttribute('connected_since', $online->get(strtoupper($device->mac_address))));

        return PosDeviceResource::collection($devices)->additional([
            'meta_summary' => [
                'online' => PosConnectionStatus::scopeOnline(TenantAccess::scopePosDevices(PosDevice::query(), $request->user()))->count(),
            ],
        ]);
    }

    /** Registration and renewal payments, newest first. */
    public function history(Request $request, PosDevice $posDevice): JsonResponse
    {
        TenantAccess::assertPosDevice($posDevice, $request->user());

        $payments = $posDevice->payments()->with('package')->latest('paid_at')->get();

        return response()->json([
            'data' => $payments->values()->map(fn ($payment, $index) => [
                'id' => $payment->id,
                'paid_at' => $payment->paid_at?->toIso8601String(),
                'amount' => (float) $payment->amount,
                'currency' => $payment->currency ?? 'NGN',
                'package_name' => $payment->package?->name,
                'kind' => $index === $payments->count() - 1 ? 'registration' : 'renewal',
            ]),
        ]);
    }

    public function store(Request $request, PosDeviceManagementService $devices): JsonResponse
    {
        $data = $request->validate($devices->rules($request->user()));
        $device = $devices->create($data, $request->user());

        return (new PosDeviceResource($device))->response()->setStatusCode(201);
    }

    public function renew(Request $request, PosDevice $posDevice, PosDeviceManagementService $devices): JsonResponse
    {
        $device = $devices->renew($posDevice, $request->user());

        return (new PosDeviceResource($device))->response();
    }

    public function sync(Request $request, PosDevice $posDevice, PosDeviceManagementService $devices): JsonResponse
    {
        $device = $devices->sync($posDevice, $request->user());

        return (new PosDeviceResource($device))->response();
    }
}
