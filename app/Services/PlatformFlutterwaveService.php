<?php

namespace App\Services;

use App\Models\PlatformBillingPayment;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

class PlatformFlutterwaveService
{
    public function __construct(private readonly PlatformPaymentSettingsService $settings) {}

    /**
     * @throws RequestException
     */
    public function initializeCheckout(PlatformBillingPayment $payment, string $redirectUrl): array
    {
        $response = Http::withToken($this->accessToken())
            ->acceptJson()
            ->withHeaders([
                'X-Trace-Id' => $payment->tx_ref,
                'X-Idempotency-Key' => $payment->tx_ref,
            ])
            ->post($this->baseUrl().'/orchestration/direct-charges', [
                'amount' => (float) $payment->amount,
                'currency' => $payment->currency,
                'reference' => $payment->tx_ref,
                'redirect_url' => $redirectUrl,
                'payment_method' => [
                    'type' => $this->paymentMethodType(),
                ],
                'customer' => [
                    'email' => $payment->tenant->owner_email,
                    'name' => [
                        'first' => str($payment->tenant->company_name)->squish()->before(' ')->toString() ?: 'Tenant',
                        'last' => str($payment->tenant->company_name)->squish()->after(' ')->toString() ?: 'Admin',
                    ],
                    'phone' => [
                        'country_code' => '234',
                        'number' => preg_replace('/\D+/', '', (string) $payment->tenant->contact_phone) ?: '8000000000',
                    ],
                    'address' => [
                        'country' => 'NG',
                        'city' => 'Lagos',
                        'state' => 'Lagos',
                        'postal_code' => '100001',
                        'line1' => $payment->tenant->company_name,
                    ],
                ],
                'meta' => [
                    'payment_type' => 'platform_subscription',
                    'payment_id' => $payment->id,
                    'payment_reference' => $payment->tx_ref,
                    'tenant_id' => $payment->tenant_id,
                    'tenant_name' => $payment->tenant->company_name,
                    'billing_plan_id' => $payment->billing_plan_id,
                    'billing_plan_name' => $payment->billingPlan->name,
                ],
            ])
            ->throw()
            ->json();

        return [
            'response' => $response,
            'provider_reference' => $this->providerReference($response),
            'checkout_url' => $this->checkoutUrl($response),
        ];
    }

    /**
     * @throws RequestException
     */
    public function verifyPayment(PlatformBillingPayment $payment, string $providerReference, string $type = 'order'): array
    {
        if (data_get($payment->payload, 'flutterwave_checkout_version') === 'standard_v3') {
            return Http::withToken((string) $this->settings->flutterwaveHostedCheckoutSecretKey())
                ->acceptJson()
                ->get($this->standardBaseUrl()."/transactions/{$providerReference}/verify")
                ->throw()
                ->json();
        }

        $resource = Str::startsWith($type, 'order') ? 'orders' : 'charges';

        return Http::withToken($this->accessToken())
            ->acceptJson()
            ->get($this->baseUrl()."/{$resource}/{$providerReference}")
            ->throw()
            ->json();
    }

    public function isConfigured(): bool
    {
        return filled($this->settings->clientId())
            && filled($this->settings->clientSecret());
    }

    /**
     * Card checkout can't go through the v4 orchestration `/orchestration/
     * direct-charges` endpoint `initializeCheckout()` uses -- that API's
     * `payment_method.type: "card"` requires actual encrypted card details
     * on the request, which this server-side, redirect-based flow never
     * collects (confirmed by the tenant-facing hotspot checkout already
     * routing "card" around initializeCheckout() entirely, never through
     * it). Card uses Flutterwave's older v3 hosted `/payments` checkout
     * instead -- same shape as FlutterwaveService::createStandardHostedCheckout(),
     * just charging a PlatformBillingPayment against the tenant instead of a
     * hotspot customer Payment, and authenticated with the platform's own
     * v3 Secret Key (PlatformPaymentSettingsService::flutterwaveHostedCheckoutSecretKey())
     * rather than a shop's.
     *
     * @throws RequestException
     */
    public function createStandardHostedCheckout(PlatformBillingPayment $payment, string $redirectUrl): array
    {
        $response = Http::withToken((string) $this->settings->flutterwaveHostedCheckoutSecretKey())
            ->acceptJson()
            ->post($this->standardBaseUrl().'/payments', [
                'tx_ref' => $payment->tx_ref,
                'amount' => (float) $payment->amount,
                'currency' => $payment->currency,
                'redirect_url' => $redirectUrl,
                'payment_options' => 'card',
                'customer' => [
                    'email' => $payment->tenant->owner_email,
                    'phonenumber' => preg_replace('/\D+/', '', (string) $payment->tenant->contact_phone) ?: '',
                    'name' => $payment->tenant->company_name,
                ],
                'customizations' => [
                    'title' => config('app.name').' subscription',
                    'description' => $payment->billingPlan->name,
                ],
                'meta' => [
                    'payment_type' => 'platform_subscription',
                    'payment_id' => $payment->id,
                    'payment_reference' => $payment->tx_ref,
                    'checkout_version' => 'standard_v3',
                    'tenant_id' => $payment->tenant_id,
                    'tenant_name' => $payment->tenant->company_name,
                    'billing_plan_id' => $payment->billing_plan_id,
                    'billing_plan_name' => $payment->billingPlan->name,
                ],
                'configurations' => [
                    'session_duration' => 30,
                    'max_retry_attempt' => 3,
                ],
            ])
            ->throw()
            ->json();

        return [
            'response' => $response,
            'provider_reference' => null,
            'checkout_url' => $this->standardCheckoutUrl($response),
        ];
    }

    public function hasHostedCheckout(): bool
    {
        return filled($this->settings->flutterwaveHostedCheckoutSecretKey());
    }

    private function standardCheckoutUrl(array $response): ?string
    {
        $value = data_get($response, 'data.link');

        return filled($value) && is_string($value) ? $value : null;
    }

    /**
     * @return list<array{code: string, name: string}>
     *
     * @throws RequestException
     */
    public function banks(): array
    {
        $response = Http::withToken($this->accessToken())
            ->acceptJson()
            ->get($this->baseUrl().'/banks', ['country' => 'NG'])
            ->throw()
            ->json();

        return collect(data_get($response, 'data', []))
            ->map(fn (array $bank): array => [
                'code' => (string) data_get($bank, 'code'),
                'name' => (string) data_get($bank, 'name'),
            ])
            ->all();
    }

    /**
     * Confirmed against Flutterwave's own v4 docs (developer.flutterwave.com,
     * "Bank Account Look Up") -- not yet exercised against a live account,
     * matching this codebase's honesty pattern for other freshly-added
     * integrations.
     *
     * @return array{account_name: ?string}
     *
     * @throws RequestException
     */
    public function resolveAccount(string $bankCode, string $accountNumber): array
    {
        $response = Http::withToken($this->accessToken())
            ->acceptJson()
            ->withHeaders(['X-Trace-Id' => (string) Str::uuid()])
            ->post($this->baseUrl().'/banks/account-resolve', [
                'currency' => 'NGN',
                'account' => [
                    'code' => $bankCode,
                    'number' => $accountNumber,
                ],
            ])
            ->throw()
            ->json();

        return ['account_name' => data_get($response, 'data.account_name')];
    }

    public function webhookIsValid(string $rawBody, ?string $signature): bool
    {
        $secretHash = $this->settings->webhookSecretHash();

        if (blank($secretHash) || blank($signature)) {
            return false;
        }

        $computedSignature = base64_encode(hash_hmac('sha256', $rawBody, (string) $secretHash, true));

        return hash_equals($computedSignature, (string) $signature)
            || hash_equals((string) $secretHash, (string) $signature);
    }

    public function providerReference(array $response): ?string
    {
        foreach (['data.id', 'data.order.id', 'data.order_id', 'data.charge.id', 'data.charge_id'] as $key) {
            $value = data_get($response, $key);

            if (filled($value)) {
                return (string) $value;
            }
        }

        return null;
    }

    public function checkoutUrl(array $response): ?string
    {
        foreach ([
            'data.checkout_url',
            'data.link',
            'data.next_action.redirect_url.url',
            'data.next_action.redirect_url',
            'data.redirect_url.url',
            'data.redirect_url',
        ] as $key) {
            $value = data_get($response, $key);

            if (filled($value) && is_string($value)) {
                return $value;
            }
        }

        return null;
    }

    private function accessToken(): string
    {
        $clientId = (string) $this->settings->clientId();
        $clientSecret = (string) $this->settings->clientSecret();
        $cacheKey = 'flutterwave:v4:platform-token:'.sha1($clientId.'|'.$clientSecret);

        return Cache::remember($cacheKey, now()->addMinutes(8), function () use ($clientId, $clientSecret): string {
            $response = Http::asForm()
                ->acceptJson()
                ->post((string) config('services.flutterwave.auth_url'), [
                    'client_id' => $clientId,
                    'client_secret' => $clientSecret,
                    'grant_type' => 'client_credentials',
                ])
                ->throw()
                ->json();

            return (string) data_get($response, 'access_token');
        });
    }

    private function baseUrl(): string
    {
        return rtrim((string) config('services.flutterwave.base_url'), '/');
    }

    private function standardBaseUrl(): string
    {
        return rtrim((string) config('services.flutterwave.standard_base_url'), '/');
    }

    private function paymentMethodType(): string
    {
        return $this->settings->defaultPaymentMethod();
    }
}
