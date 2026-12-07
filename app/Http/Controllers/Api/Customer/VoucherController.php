<?php

namespace App\Http\Controllers\Api\Customer;

use App\Http\Controllers\Controller;
use App\Models\Router;
use App\Models\Voucher;
use App\Services\VoucherManagementService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class VoucherController extends Controller
{
    /**
     * VoucherManagementService::redeem() takes a Router rather than a Shop
     * purely because the web captive portal always already has one on hand
     * (the router the device is physically connected through) -- reading
     * the method itself confirms it only ever uses $router->shop_id, never
     * anything router-specific, so resolving any one router belonging to
     * the voucher's own shop satisfies it exactly, with zero changes to
     * that already-proven, heavily-tested method. The app has no "which
     * router" context at all (the customer isn't necessarily anywhere
     * near the hotspot when redeeming), so the voucher code itself is
     * what determines the shop here, not something the customer picks.
     */
    public function redeem(Request $request, VoucherManagementService $vouchers): JsonResponse
    {
        $data = $request->validate([
            'code' => ['required', 'string'],
            'mac_address' => ['required', 'string', 'max:64'],
        ]);

        // Normalized the exact same way redeem() itself normalizes the code
        // internally, so this lookup can never resolve a different voucher
        // than the one redeem() actually ends up operating on.
        $voucher = Voucher::where('code', $vouchers->normalizeCode($data['code']))->first();

        if (! $voucher) {
            throw ValidationException::withMessages(['code' => 'Voucher code was not found.']);
        }

        $router = Router::where('shop_id', $voucher->shop_id)->first();

        if (! $router) {
            throw ValidationException::withMessages(['code' => 'This shop has no router configured yet -- contact the operator.']);
        }

        $subscription = $vouchers->redeem($router, $data['mac_address'], $data['code']);

        return response()->json([
            'message' => 'Voucher redeemed successfully.',
            'subscription' => [
                'shop' => $subscription->shop?->name,
                'package' => $subscription->package?->name,
                'expires_at' => $subscription->expires_at?->toIso8601String(),
            ],
        ]);
    }
}
