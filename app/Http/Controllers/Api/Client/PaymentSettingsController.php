<?php

namespace App\Http\Controllers\Api\Client;

use App\Http\Controllers\Controller;
use App\Models\Shop;
use App\Services\PaymentSettingsService;
use App\Support\ClientAccess;
use App\Support\PaymentGatewayCatalog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * A Client's own shop's customer-facing payment gateway -- reuses
 * PaymentSettingsService/PaymentGatewayCatalog exactly as App\Livewire\
 * Admin\PaymentSettingsCard already does for admin, scoped per-shop via
 * ClientAccess::assertShop() instead of that service's own (too-wide,
 * tenant-matches-every-shop) TenantAccess check -- same pre-check pattern
 * as every other Client-facing controller in this codebase.
 */
class PaymentSettingsController extends Controller
{
    public function show(Request $request, Shop $shop): JsonResponse
    {
        ClientAccess::assertShop($shop, $request->user());
        $shop->loadMissing('tenant');

        $walletEnabled = (bool) $shop->tenant?->wallet_enabled;
        $gateway = $shop->payment_gateway ?: PaymentGatewayCatalog::FLUTTERWAVE;

        return response()->json([
            'wallet_enabled' => $walletEnabled,
            'wallet_gateway_name' => $walletEnabled ? PaymentGatewayCatalog::onlineGateways()[$gateway]['name'] ?? $gateway : null,
            'current_gateway' => $gateway,
            'currency' => $shop->tenant?->currencyCode() ?? 'NGN',
            // Only gateways that can charge in the tenant's currency (plus the
            // one already chosen, so it still shows) -- international step 3.
            'gateways' => collect(PaymentGatewayCatalog::onlineGateways())
                ->filter(fn (array $info, string $key): bool => $key === $gateway
                    || PaymentGatewayCatalog::supportsCurrency($key, $shop->tenant?->currencyCode()))
                ->map(fn (array $info, string $key): array => [
                    'key' => $key,
                    'name' => $info['name'],
                    'fields' => PaymentGatewayCatalog::credentialFields($key),
                    'secret_fields' => PaymentGatewayCatalog::secretFieldKeys($key),
                    'select_fields' => PaymentGatewayCatalog::selectFields($key),
                ])->values(),
            'readiness' => $walletEnabled ? [] : PaymentGatewayCatalog::tenantReadiness($shop),
        ]);
    }

    public function update(Request $request, Shop $shop, PaymentSettingsService $settings): JsonResponse
    {
        ClientAccess::assertShop($shop, $request->user());

        $data = $request->validate($settings->rules());

        $settings->update($shop, $data, $request->user());

        return response()->json(['message' => 'Payment settings saved.']);
    }
}
