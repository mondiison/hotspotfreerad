<?php

namespace App\Http\Controllers\Api\Client;

use App\Http\Controllers\Controller;
use App\Models\ClientBillingPayment;
use App\Models\ClientBillingPlan;
use App\Models\ClientBillingSubscription;
use App\Services\Payments\ClientHostedCheckoutManager;
use App\Services\PlatformPaymentSettingsService;
use App\Support\PaymentGatewayCatalog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * JSON mirror of the web Client\BillingController -- same platform-received
 * checkout (2026-12-08: Client plans/pricing/payments are all platform-wide
 * now, see ClientBillingPlan's own docblock). The web controller's
 * callback()/webhook() need no mobile equivalent -- the app opens
 * checkout_url in a WebView and that same web callback route handles the
 * gateway's redirect regardless of which client (browser or app) started
 * the checkout.
 */
class BillingController extends Controller
{
    private const SUPPORTED_GATEWAYS = [
        PaymentGatewayCatalog::MONNIFY,
        PaymentGatewayCatalog::PAYSTACK,
        PaymentGatewayCatalog::SQUAD,
        PaymentGatewayCatalog::STRIPE,
    ];

    public function plans(): JsonResponse
    {
        $plans = ClientBillingPlan::where('is_active', true)->orderBy('price')->get();

        return response()->json([
            'plans' => $plans->map(fn (ClientBillingPlan $plan): array => [
                'id' => $plan->id,
                'name' => $plan->name,
                'price' => (float) $plan->price,
                'annual_price' => $plan->annual_price !== null ? (float) $plan->annual_price : null,
                'currency' => $plan->currency,
                'features' => $plan->features ?? [],
            ]),
        ]);
    }

    public function status(Request $request): JsonResponse
    {
        $client = $request->user()->client->load('currentBillingSubscription.clientBillingPlan');
        $subscription = $client->currentBillingSubscription;

        return response()->json([
            'plan' => $subscription?->clientBillingPlan?->name,
            'status' => $subscription?->status,
            'billing_cycle' => $subscription?->billing_cycle,
            'amount' => $subscription?->amount !== null ? (float) $subscription->amount : null,
            'currency' => $subscription?->currency,
            'trial_ends_at' => $subscription?->trial_ends_at?->toIso8601String(),
            'current_period_ends_at' => $subscription?->current_period_ends_at?->toIso8601String(),
            'needs_payment' => $this->needsPayment($subscription),
            // 2026-12-15: the single source of truth the mobile app uses
            // to decide whether to BLOCK the rest of the app (not just
            // nudge toward paying) -- the exact inverse of
            // Client::hasUsableBillingAccess(), the same check
            // AuthorizeClientApi itself enforces, so this can never
            // disagree with what every other api.client.* route actually
            // does. Deliberately distinct from needs_payment above, which
            // is a broader "show a pay-now prompt" nudge (true for any
            // trialing subscription, even mid-trial).
            'is_locked' => ! $client->hasUsableBillingAccess(),
        ]);
    }

    public function checkout(Request $request, ClientHostedCheckoutManager $hostedGateways, PlatformPaymentSettingsService $platformSettings): JsonResponse
    {
        $data = $request->validate([
            'billing_cycle' => ['nullable', 'in:monthly,annual'],
        ]);

        $client = $request->user()->client->load(['tenant', 'currentBillingSubscription.clientBillingPlan']);
        $subscription = $client->currentBillingSubscription;
        $plan = $subscription?->clientBillingPlan;
        $gateway = $platformSettings->activeGateway();
        $cycle = $data['billing_cycle'] ?? 'monthly';

        if (! $plan) {
            return response()->json(['checkout_url' => null, 'unavailable_reason' => 'no_plan'], 422);
        }

        if ($cycle === 'annual' && blank($plan->annual_price)) {
            return response()->json(['checkout_url' => null, 'unavailable_reason' => 'annual_not_available'], 422);
        }

        if (! in_array($gateway, self::SUPPORTED_GATEWAYS, true)) {
            return response()->json(['checkout_url' => null, 'unavailable_reason' => 'gateway_not_configured'], 422);
        }

        $amount = $cycle === 'annual' ? $plan->annual_price : $plan->price;

        $payment = ClientBillingPayment::create([
            'client_id' => $client->id,
            'client_billing_plan_id' => $plan->id,
            'provider' => $gateway,
            'tx_ref' => 'CBF-'.now()->format('YmdHis').'-'.str()->upper(str()->random(8)),
            'amount' => $amount,
            'billing_cycle' => $cycle,
            'currency' => $plan->currency,
            'status' => 'pending',
            'payload' => [
                'started_by' => $request->user()->email,
                'plan_name' => $plan->name,
                'started_from' => 'mobile_app',
            ],
        ]);

        if (! $hostedGateways->isConfigured($payment, $gateway)) {
            return response()->json(['checkout_url' => null, 'unavailable_reason' => 'missing_credentials'], 422);
        }

        $result = $hostedGateways->start($payment);

        return response()->json([
            'payment_id' => $payment->id,
            'tx_ref' => $payment->tx_ref,
            'checkout_url' => $result['checkout_url'],
            'unavailable_reason' => $result['unavailable_reason'],
        ], filled($result['checkout_url']) ? 200 : 422);
    }

    private function needsPayment(?ClientBillingSubscription $subscription): bool
    {
        if (! $subscription) {
            return false;
        }

        return in_array($subscription->status, ['trialing', 'past_due'], true)
            || ($subscription->status === 'active' && $subscription->current_period_ends_at?->isPast());
    }
}
