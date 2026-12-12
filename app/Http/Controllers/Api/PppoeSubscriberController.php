<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\PackageResource;
use App\Http\Resources\Api\PppoeSubscriberResource;
use App\Models\PppoeSubscriber;
use App\Models\Shop;
use App\Services\PppoeSubscriberManagementService;
use App\Support\TenantAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * "For tenant that have pppoe client how do they handle it, is it covered
 * on the mobile app, lets fix the gap" (2026-12-12) -- the mobile sibling
 * of Livewire\Admin\PppoeSubscribersIndex, same
 * PppoeSubscriberManagementService/filter shape underneath so the two
 * can't drift apart. Gated by StaffPermissions::PPPOE, the exact same
 * permission the web admin.pppoe-subscribers route already requires.
 */
class PppoeSubscriberController extends Controller
{
    public function index(Request $request): AnonymousResourceCollection
    {
        $validated = $request->validate([
            'shop_id' => ['nullable', 'integer'],
            'status' => ['nullable', 'string', 'in:active,expiring_soon,expired,disabled'],
            'search' => ['nullable', 'string', 'max:255'],
        ]);

        $query = TenantAccess::scopePppoeSubscribers(PppoeSubscriber::query(), $request->user())
            ->with(['shop', 'package']);

        if (filled($validated['shop_id'] ?? null)) {
            $query->where('shop_id', $validated['shop_id']);
        }

        if (filled($validated['search'] ?? null)) {
            $search = $validated['search'];
            $query->where(function ($query) use ($search): void {
                $query->where('username', 'like', "%{$search}%")
                    ->orWhere('full_name', 'like', "%{$search}%")
                    ->orWhere('phone', 'like', "%{$search}%")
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
            default => null,
        };

        $subscribers = $query->orderByDesc('created_at')->paginate(25);

        return PppoeSubscriberResource::collection($subscribers);
    }

    public function store(Request $request, PppoeSubscriberManagementService $subscribers): JsonResponse
    {
        $data = $request->validate($subscribers->rules($request->user()));
        $subscriber = $subscribers->create($data, $request->user());

        return (new PppoeSubscriberResource($subscriber))->response()->setStatusCode(201);
    }

    public function renew(Request $request, PppoeSubscriber $pppoeSubscriber, PppoeSubscriberManagementService $subscribers): JsonResponse
    {
        $subscriber = $subscribers->renew($pppoeSubscriber, $request->user());

        return (new PppoeSubscriberResource($subscriber))->response();
    }

    public function sync(Request $request, PppoeSubscriber $pppoeSubscriber, PppoeSubscriberManagementService $subscribers): JsonResponse
    {
        $subscriber = $subscribers->sync($pppoeSubscriber, $request->user());

        return (new PppoeSubscriberResource($subscriber))->response();
    }

    /**
     * Backs the mobile create form's package picker. Deliberately a
     * dedicated endpoint rather than reusing ShopController::index()'s own
     * `packages` relation -- that one is filtered to
     * service_type in [hotspot, both] specifically for the voucher-creation
     * picker, and widening it would have started showing PPPoE-only
     * packages on the voucher form too. Mirrors
     * PppoeSubscriberManagementService::rules()'s own
     * service_type in [pppoe, both] filter exactly.
     */
    public function packages(Request $request): AnonymousResourceCollection
    {
        $validated = $request->validate(['shop_id' => ['required', 'integer']]);

        $shop = Shop::findOrFail($validated['shop_id']);
        TenantAccess::assertShop($shop, $request->user());

        $packages = $shop->packages()
            ->whereIn('service_type', ['pppoe', 'both'])
            ->where('is_active', true)
            ->orderBy('price')
            ->get();

        return PackageResource::collection($packages);
    }
}
