<?php

namespace App\Http\Controllers\Api\Customer;

use App\Http\Controllers\Controller;
use App\Models\Package;
use App\Models\Payment;
use App\Models\Shop;
use App\Services\FlutterwaveService;
use App\Services\ManualBankTransferService;
use App\Services\Payments\HotspotHostedCheckoutManager;
use App\Support\PaymentCommission;
use App\Support\PaymentGatewayCatalog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * A narrower, JSON-returning sibling of PortalController::pay() -- same
 * Payment-creation/gateway-dispatch core, deliberately scoped to what an
 * app-initiated purchase actually needs: always as_voucher (there's no
 * "device currently on this hotspot's captive portal" concept in the app
 * the way there is on the web portal, so a purchase here always becomes a
 * redeemable code rather than an instant device grant -- see
 * HotspotPaymentConfirmationService's existing as_voucher branch, reused
 * unchanged), and only the hosted-checkout-URL gateways (Monnify/Paystack/
 * Squad/Stripe/Flutterwave-OPay) plus manual bank transfer. Flutterwave's
 * card/bank_transfer-virtual-account sub-flows are deliberately NOT
 * offered here -- a real scope cut, not an oversight, since neither fits
 * a plain "open this URL in a WebView" flow as cleanly as a redirect URL
 * does, and OPay already covers the common case for a Flutterwave shop.
 */
class CheckoutController extends Controller
{
    public function store(
        Request $request,
        FlutterwaveService $flutterwave,
        HotspotHostedCheckoutManager $hostedGateways,
        ManualBankTransferService $manualBank,
    ): JsonResponse {
        $validated = $request->validate([
            'shop_id' => ['required', 'integer', 'exists:shops,id'],
            'package_id' => ['required', 'integer', 'exists:packages,id'],
        ]);

        $shop = Shop::with('tenant')->findOrFail($validated['shop_id']);
        $package = Package::query()
            ->where('shop_id', $shop->id)
            ->where('is_active', true)
            ->findOrFail($validated['package_id']);

        if (! $shop->onlinePaymentsAvailable()) {
            return response()->json([
                'message' => __('Online payment isn\x27t available for this shop. Contact the shop to get a voucher code.'),
                'reason' => 'online_payments_unavailable',
            ], 422);
        }

        $account = $request->user();

        $payment = DB::transaction(function () use ($shop, $package, $account): Payment {
            $commission = $shop->tenant?->wallet_enabled
                ? PaymentCommission::forWalletCheckout($shop, (float) $package->price)
                : PaymentCommission::forShop($shop, (float) $package->price);

            return Payment::create([
                'shop_id' => $shop->id,
                'package_id' => $package->id,
                'provider' => $shop->paymentGateway(),
                'tx_ref' => 'HSF-'.now()->format('YmdHis').'-'.Str::upper(Str::random(8)),
                'amount' => $commission['charged_amount'] ?? $package->price,
                'gross_amount' => $commission['gross_amount'],
                'platform_fee_amount' => $commission['platform_fee_amount'],
                'tenant_net_amount' => $commission['tenant_net_amount'],
                'commission_rate' => $commission['commission_rate'],
                'billing_model' => $commission['billing_model'],
                'currency' => $package->currency,
                'status' => 'pending',
                'payload' => [
                    'as_voucher' => true,
                    'customer_account_id' => $account->id,
                    'phone' => $account->phone,
                ],
            ]);
        });

        $payment->load(['shop.tenant', 'package']);
        $customerMeta = ['email' => $account->email, 'phone' => $account->phone, 'name' => $account->name ?: 'App Customer'];

        if (! in_array($payment->provider, PaymentGatewayCatalog::implementedGatewayKeys(), true)) {
            return $this->unavailable($payment, 'gateway_not_live');
        }

        if (! PaymentGatewayCatalog::supportsCurrency($payment->provider, $payment->currency)) {
            return $this->unavailable($payment, 'currency_not_supported');
        }

        if ($payment->provider === PaymentGatewayCatalog::MANUAL_BANK) {
            if (! $manualBank->isConfiguredFor($payment)) {
                return $this->unavailable($payment, 'missing_manual_bank_details');
            }

            $payment->update([
                'provider_reference' => $payment->tx_ref,
                'payload' => array_merge($payment->payload ?? [], [
                    'payment_channel' => 'Manual bank transfer',
                    'manual_bank_transfer' => $manualBank->transferDetails($payment),
                ]),
            ]);

            return response()->json([
                'payment_id' => $payment->id,
                'tx_ref' => $payment->tx_ref,
                'manual_bank_transfer' => $manualBank->transferDetails($payment),
            ]);
        }

        if ($hostedGateways->supports($payment)) {
            $attempt = $hostedGateways->start($payment, $customerMeta);

            if (filled($attempt['checkout_url'] ?? null)) {
                return response()->json([
                    'payment_id' => $payment->id,
                    'tx_ref' => $payment->tx_ref,
                    'checkout_url' => $attempt['checkout_url'],
                ]);
            }

            return $this->unavailable($payment, $attempt['unavailable_reason'] ?? 'checkout_failed');
        }

        if ($flutterwave->isConfiguredFor($payment)) {
            $credentialSource = $flutterwave->credentialSource($payment);
            $attempt = $hostedGateways->startFlutterwaveOpay($payment, $customerMeta, $credentialSource);

            if (filled($attempt['checkout_url'] ?? null)) {
                return response()->json([
                    'payment_id' => $payment->id,
                    'tx_ref' => $payment->tx_ref,
                    'checkout_url' => $attempt['checkout_url'],
                ]);
            }

            return $this->unavailable($payment, $attempt['unavailable_reason'] ?? 'checkout_failed');
        }

        return $this->unavailable($payment, 'missing_credentials');
    }

    private function unavailable(Payment $payment, string $reason): JsonResponse
    {
        return response()->json([
            'payment_id' => $payment->id,
            'tx_ref' => $payment->tx_ref,
            'checkout_url' => null,
            'unavailable_reason' => $reason,
        ], 422);
    }
}
