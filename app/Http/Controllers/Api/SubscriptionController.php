<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\SubscriptionResource;
use App\Models\Subscription;
use App\Services\RadiusProvisioningService;
use App\Services\SubscriptionReportService;
use App\Support\TenantAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Validation\ValidationException;

/**
 * "Customer/subscription management" mobile gap (2026-12-12) -- the
 * mobile sibling of Livewire\Admin\SubscriptionsIndex, reusing
 * SubscriptionReportService exactly (the same service
 * Api\ReportController::sales() already reuses for SalesReportService) so
 * the mobile list/filter shape can never drift from the web admin's own
 * admin/subscriptions page. Gated by StaffPermissions::CUSTOMERS, the
 * exact same permission admin.subscriptions already requires.
 */
class SubscriptionController extends Controller
{
    public function index(Request $request, SubscriptionReportService $reports): AnonymousResourceCollection
    {
        $filters = $reports->filters($request->all());
        $subscriptions = $reports->query($request->user(), $filters)
            ->orderByDesc('created_at')
            ->paginate(25);

        return SubscriptionResource::collection($subscriptions);
    }

    /**
     * "a customer whose device changed" -- mirrors
     * SubscriptionsIndex::changeMacAddress()'s exact validation/collision
     * logic (a direct, intentional duplication of a Livewire-bound method
     * a plain API controller can't call into, matching this codebase's
     * own established precedent for Api\PppoeSubscriberController/
     * Api\PosDeviceController each mirroring their own Livewire
     * counterpart's query shape rather than sharing code with it).
     */
    public function changeMac(Request $request, Subscription $subscription, RadiusProvisioningService $radius): JsonResponse
    {
        TenantAccess::assertSubscription($subscription, $request->user());

        $validated = $request->validate(['mac_address' => ['required', 'string', 'max:64']]);
        $normalized = $radius->normalizeMacAddress($validated['mac_address']);

        if (strlen(str_replace(':', '', $normalized)) !== 12) {
            throw ValidationException::withMessages([
                'mac_address' => 'Enter a valid MAC address (6 pairs of hex digits, e.g. AA:BB:CC:DD:EE:FF).',
            ]);
        }

        $collision = Subscription::query()
            ->where('shop_id', $subscription->shop_id)
            ->where('mac_address', $normalized)
            ->where('id', '!=', $subscription->id)
            ->where('expires_at', '>', now())
            ->exists();

        if ($collision) {
            throw ValidationException::withMessages([
                'mac_address' => 'Another active subscription at this shop already uses that MAC address.',
            ]);
        }

        $radius->changeSubscriptionMacAddress($subscription, $normalized);

        return (new SubscriptionResource($subscription->fresh(['shop', 'package'])))->response();
    }
}
