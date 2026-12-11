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
     * "End users able to buy voucher on their app and it's stored there
     * until when they use it" (2026-12-11, direct request) -- before this,
     * a voucher bought via CheckoutController::store() (always
     * `as_voucher`, since the app has no "device currently on this
     * hotspot" concept the way the web captive portal does) only ever
     * showed its code once, inside the gateway checkout WebView's final
     * redirect page (hotspot.voucher-purchased) -- if the customer didn't
     * copy it right then, it was effectively lost to them within the app.
     *
     * The link back to "which logged-in customer bought this" already
     * existed (CheckoutController::store() stores `customer_account_id`
     * in the Payment's own `payload`, since there's no dedicated
     * customer_id column on `payments` the way `voucher_id` has one) --
     * this just reads it back. Returns every voucher tied to a successful
     * payment from this account, not only unredeemed ones, so a returning
     * customer can also confirm "did I already use this code" -- the
     * frontend distinguishes by each voucher's own `status`.
     */
    public function index(Request $request): JsonResponse
    {
        $account = $request->user();

        $vouchers = Voucher::with(['shop', 'package'])
            ->whereHas('payment', fn ($query) => $query
                ->where('status', 'successful')
                ->where('payload->customer_account_id', $account->id))
            ->orderByDesc('created_at')
            ->get();

        return response()->json([
            'vouchers' => $vouchers->map(fn (Voucher $voucher): array => [
                'id' => $voucher->id,
                'code' => $voucher->code,
                'status' => $voucher->status,
                'shop' => $voucher->shop?->name,
                'package' => $voucher->package?->name,
                'purchased_at' => $voucher->created_at?->toIso8601String(),
                'used_at' => $voucher->used_at?->toIso8601String(),
            ])->values(),
        ]);
    }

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
