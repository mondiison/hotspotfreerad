<?php

namespace App\Support;

use App\Models\Shop;
use App\Services\PlatformPaymentSettingsService;

class PaymentGatewayCatalog
{
    public const FLUTTERWAVE = 'flutterwave';

    public const PAYSTACK = 'paystack';

    public const MONNIFY = 'monnify';

    public const SQUAD = 'squad';

    public const STRIPE = 'stripe';

    public const MANUAL_BANK = 'manual_bank';

    /**
     * The five real, automated online checkout gateways -- deliberately
     * distinct from onlineGateways()'s own key set above (which also
     * includes MANUAL_BANK, since that method is really "tenant-facing
     * checkout options," not an online/offline classification) and from
     * paymentMethods()'s key set (which also includes non-gateway manual
     * providers like voucher_cash). A Payment.provider in this list
     * represents a live gateway charge; anything else (manual_bank,
     * voucher_cash, pos_manual, or any future manually-recorded provider)
     * represents a payment confirmed/recorded without one -- 2026-10-16,
     * direct report that the admin payments list mislabeled every non-
     * Flutterwave provider (including Paystack/Monnify/Squad/Stripe, all
     * genuinely online) as an "Offline sale."
     */
    public static function onlineProviderKeys(): array
    {
        return [self::FLUTTERWAVE, self::PAYSTACK, self::MONNIFY, self::SQUAD, self::STRIPE];
    }

    public static function isOnlineProvider(?string $provider): bool
    {
        return in_array($provider, self::onlineProviderKeys(), true);
    }

    public static function onlineGateways(): array
    {
        return [
            self::FLUTTERWAVE => [
                'key' => self::FLUTTERWAVE,
                'name' => 'Flutterwave',
                'brand_color' => '#f5a623',
                'logo_path' => 'images/payment-gateways/flutterwave.svg',
                'region' => 'Africa and global',
                'currencies' => ['NGN', 'GHS', 'KES', 'UGX', 'TZS', 'RWF', 'ZMW', 'MWK', 'XAF', 'XOF', 'ZAR', 'EGP', 'USD', 'GBP', 'EUR'],
                'status' => 'live',
                'summary' => 'Live adapter for OPay, bank transfer, and card checkout. Use v4 Client ID/Secret for OPay/transfer and v3 Secret Key for card.',
                'webhook_header' => 'verif-hash',
                'webhook_note' => 'Use the same Secret Hash saved here when configuring Flutterwave webhooks.',
                'fields' => [
                    'client_id' => 'Client ID (v4 OPay/transfer)',
                    'client_secret' => 'Client Secret (v4 OPay/transfer)',
                    'secret_key' => 'Secret Key (v3 card checkout)',
                    'webhook_secret' => 'Secret Hash',
                ],
                'secret_fields' => ['client_secret', 'secret_key', 'webhook_secret'],
                // Confirmed live 2026-09-25: a card checkout's v3 hosted-checkout
                // link redirected to checkout-v2.dev-flutterwave.com -- a
                // completely different domain from flutterwave.com, so it was
                // never covered by the *.flutterwave.com wildcard below and
                // failed with the same net::ERR_CONNECTION_CLOSED symptom
                // documented elsewhere in this file for other missing hosts.
                'walled_garden_hosts' => ['*.flutterwave.com', '*.ravepay.co', '*.dev-flutterwave.com'],
            ],
            self::PAYSTACK => [
                'key' => self::PAYSTACK,
                'name' => 'Paystack',
                'brand_color' => '#09a5db',
                'logo_path' => 'images/payment-gateways/paystack.svg',
                'region' => 'Africa',
                'currencies' => ['NGN', 'GHS', 'ZAR', 'KES', 'XOF', 'USD'],
                'status' => 'live',
                'summary' => 'Live adapter for hosted card, transfer, USSD, and mobile-money checkout where Paystack is available.',
                'webhook_header' => 'x-paystack-signature',
                'webhook_note' => 'Set this endpoint in Paystack webhooks and listen for charge.success events.',
                'fields' => [
                    'public_key' => 'Public Key',
                    'secret_key' => 'Secret Key',
                    'environment' => 'Environment',
                ],
                'secret_fields' => ['secret_key'],
                'select_fields' => [
                    'environment' => ['test' => 'Sandbox / Test', 'live' => 'Live'],
                ],
                'walled_garden_hosts' => ['*.paystack.com', '*.paystack.co'],
            ],
            self::MONNIFY => [
                'key' => self::MONNIFY,
                'name' => 'Monnify',
                'brand_color' => '#2f2f8f',
                'logo_path' => 'images/payment-gateways/monnify.svg',
                'region' => 'Nigeria',
                'currencies' => ['NGN'],
                'status' => 'live',
                'summary' => 'Live adapter for hosted checkout with card, account transfer, USSD, and phone-number payment in Nigeria.',
                'webhook_header' => 'monnify-signature',
                'webhook_note' => 'Set this endpoint in Monnify webhook settings for transaction completion events.',
                'fields' => [
                    'public_key' => 'API Key',
                    'secret_key' => 'Secret Key',
                    'contract_code' => 'Contract Code',
                    'environment' => 'Environment',
                ],
                'secret_fields' => ['secret_key'],
                'select_fields' => [
                    'environment' => ['test' => 'Sandbox / Test', 'live' => 'Live'],
                ],
                'walled_garden_hosts' => ['*.monnify.com'],
            ],
            self::SQUAD => [
                'key' => self::SQUAD,
                'name' => 'Squad',
                'brand_color' => '#ed1c24',
                'logo_path' => 'images/payment-gateways/squad.svg',
                'region' => 'Nigeria',
                'currencies' => ['NGN'],
                'status' => 'live',
                'summary' => 'Live adapter for hosted checkout with cards, bank transfer, and USSD through Squad by GTCO.',
                'webhook_header' => 'x-squad-encrypted-body',
                'webhook_note' => 'Set this endpoint in Squad webhooks so completed transactions reconcile automatically.',
                'fields' => [
                    'public_key' => 'Public Key',
                    'secret_key' => 'Secret Key',
                    'environment' => 'Environment',
                ],
                'secret_fields' => ['secret_key'],
                'select_fields' => [
                    'environment' => ['test' => 'Sandbox / Test', 'live' => 'Live'],
                ],
                'walled_garden_hosts' => ['*.squadco.com'],
            ],
            self::STRIPE => [
                'key' => self::STRIPE,
                'name' => 'Stripe',
                'brand_color' => '#635bff',
                'logo_path' => 'images/payment-gateways/stripe.svg',
                'region' => 'Global',
                // Stripe Checkout charges in 135+ currencies; '*' = any.
                'currencies' => ['*'],
                'status' => 'live',
                'summary' => 'Live adapter for Stripe hosted Checkout with cards, wallets, and supported local methods.',
                'webhook_header' => 'stripe-signature',
                'webhook_note' => 'Use the Stripe signing secret that starts with whsec_ for this webhook endpoint.',
                'fields' => [
                    'publishable_key' => 'Publishable Key',
                    'secret_key' => 'Secret Key',
                    'webhook_secret' => 'Webhook Signing Secret',
                    'environment' => 'Environment',
                ],
                'secret_fields' => ['secret_key', 'webhook_secret'],
                'select_fields' => [
                    'environment' => ['test' => 'Sandbox / Test', 'live' => 'Live'],
                ],
                'walled_garden_hosts' => ['*.stripe.com', '*.stripe.network'],
            ],
            self::MANUAL_BANK => [
                'key' => self::MANUAL_BANK,
                'name' => 'Manual bank transfer',
                'brand_color' => '#18181b',
                'logo_path' => null,
                'region' => 'Offline',
                // The customer pays by hand, so any currency works.
                'currencies' => ['*'],
                'status' => 'live',
                'summary' => 'Live adapter for admin-confirmed offline transfer where online checkout is not required.',
                'webhook_header' => null,
                'webhook_note' => 'Manual transfer does not need a provider webhook. Admin confirmation will be required.',
                'fields' => [
                    'bank_name' => 'Bank Name',
                    'account_name' => 'Account Name',
                    'account_number' => 'Account Number',
                    'instructions' => 'Customer Instructions',
                ],
                'secret_fields' => [],
                'walled_garden_hosts' => [],
            ],
        ];
    }

    /**
     * External hosts a hotspot customer's browser must reach to complete
     * checkout on this gateway's hosted payment page, BEFORE the device is
     * RADIUS-authenticated -- these need `/ip hotspot walled-garden` entries
     * on the router or the customer can never reach the payment page at all.
     * Best-effort based on each provider's known public checkout domains;
     * not verified against a live checkout flow from this codebase, so treat
     * as a starting point and confirm against real traffic if a customer
     * reports being unable to reach checkout.
     *
     * @return list<string>
     */
    public static function walledGardenHosts(?string $gatewayKey): array
    {
        return (array) (self::gateway($gatewayKey ?: self::FLUTTERWAVE)['walled_garden_hosts'] ?? []);
    }

    /**
     * International step 3 (2027-01-01): a tenant charges customers in its
     * own currency (tenants.currency), so a shop can only use a gateway that
     * can charge in it. Lists are each provider's published checkout
     * currencies; '*' means any. Best-effort -- a provider can still refuse
     * a currency for a particular merchant account.
     */
    public static function supportsCurrency(?string $gatewayKey, ?string $currency): bool
    {
        $gateway = self::onlineGateways()[$gatewayKey ?: self::FLUTTERWAVE] ?? null;
        if (! $gateway) {
            return false;
        }

        $currency = strtoupper((string) ($currency ?: 'NGN'));
        $currencies = (array) ($gateway['currencies'] ?? []);

        return in_array('*', $currencies, true) || in_array($currency, $currencies, true);
    }

    /** @return list<string> gateway keys that can charge in this currency */
    public static function gatewaysForCurrency(?string $currency): array
    {
        return array_values(array_filter(
            array_keys(self::onlineGateways()),
            fn (string $key): bool => self::supportsCurrency($key, $currency),
        ));
    }

    public static function currencyLabel(?string $gatewayKey): string
    {
        $currencies = (array) (self::onlineGateways()[$gatewayKey ?: self::FLUTTERWAVE]['currencies'] ?? []);

        return in_array('*', $currencies, true) ? 'Most currencies' : implode(', ', $currencies);
    }

    public static function gateway(string $key): array
    {
        return self::onlineGateways()[$key] ?? self::onlineGateways()[self::FLUTTERWAVE];
    }

    public static function gatewayCards(): array
    {
        return collect(self::onlineGateways())
            ->map(function (array $gateway): array {
                $gateway['logo_url'] = self::gatewayLogoUrl($gateway['key']);
                $gateway['currency_label'] = self::currencyLabel($gateway['key']);
                $gateway['status_label'] = $gateway['status'] === 'live' ? 'Live adapter' : 'Adapter pending';

                return $gateway;
            })
            ->all();
    }

    public static function gatewayOptions(): array
    {
        return collect(self::onlineGateways())
            ->mapWithKeys(fn (array $gateway, string $key): array => [
                $key => $gateway['name'].($gateway['status'] === 'live' ? ' (live)' : ' (coming soon)'),
            ])
            ->all();
    }

    public static function gatewayName(?string $gateway): string
    {
        return self::onlineGateways()[$gateway ?: self::FLUTTERWAVE]['name'] ?? str((string) $gateway)->replace('_', ' ')->headline()->toString();
    }

    public static function gatewayLogoUrl(?string $gateway): string
    {
        $path = self::gateway($gateway ?: self::FLUTTERWAVE)['logo_path'] ?? null;

        return $path && file_exists(public_path($path))
            ? asset($path)
            : '';
    }

    public static function credentialFields(?string $gateway): array
    {
        return (array) (self::gateway($gateway ?: self::FLUTTERWAVE)['fields'] ?? []);
    }

    public static function secretFieldKeys(?string $gateway): array
    {
        return (array) (self::gateway($gateway ?: self::FLUTTERWAVE)['secret_fields'] ?? []);
    }

    /**
     * Fields that render as a fixed choice (e.g. Environment: Live/Test)
     * instead of a free-text credential input. Rare -- most gateways have
     * none of these; `PaymentSettingsCard` renders any field listed here as
     * a select using its option map instead of a text box.
     *
     * @return array<string, array<string, string>> field key => (option value => option label)
     */
    public static function selectFields(?string $gateway): array
    {
        return (array) (self::gateway($gateway ?: self::FLUTTERWAVE)['select_fields'] ?? []);
    }

    /**
     * Unlike Squad/Monnify (genuinely different API base URLs per environment,
     * so `environment` is a real, editable `select_fields` choice), Paystack
     * and Stripe use exactly ONE API host for both modes -- the secret key
     * itself is the only thing that determines live vs test, via the
     * `sk_test_`/`sk_live_` prefix convention both providers share. Making
     * this an independently-editable setting for those two would let it
     * drift out of sync with what's actually saved (pick "Live" but the key
     * is still a test key, or vice versa) -- a setting that can lie. This
     * derives the true answer straight from the key instead, so the UI can
     * show it as a read-only fact rather than a second, possibly-wrong
     * source of truth. Returns null when the key is blank or doesn't match
     * either known prefix.
     */
    public static function detectedEnvironment(?string $secretKey): ?string
    {
        return match (true) {
            str_starts_with((string) $secretKey, 'sk_test_') => 'test',
            str_starts_with((string) $secretKey, 'sk_live_') => 'live',
            default => null,
        };
    }

    public static function implementedGatewayKeys(): array
    {
        return [self::FLUTTERWAVE, self::PAYSTACK, self::MONNIFY, self::SQUAD, self::STRIPE, self::MANUAL_BANK];
    }

    /**
     * A gateway being "live" for tenant/shop hotspot checkout (implementedGatewayKeys()
     * above) says nothing about whether platform billing (tenants paying HotspotFreeRAD
     * itself) also has a working adapter for it -- those are two separate integrations.
     * Only these five have a real Platform*Service class at all (PlatformFlutterwaveService,
     * PlatformStripeService, PlatformMonnifyService, PlatformPaystackService,
     * PlatformSquadService); manual_bank can still be selected as the platform's "Active
     * gateway" for planning purposes (the settings card's own copy says as much), but
     * PlatformPaymentSettingsService::activeGatewayIsImplemented() keeps checkout disabled
     * for it until a matching platform service exists.
     *
     * @return list<string>
     */
    public static function platformImplementedGatewayKeys(): array
    {
        return [self::FLUTTERWAVE, self::STRIPE, self::MONNIFY, self::PAYSTACK, self::SQUAD];
    }

    /**
     * Used to be narrower than platformImplementedGatewayKeys() above, back
     * when wallet mode needed more than a working platform-billing adapter --
     * it needed the *tenant-facing* gateway service itself
     * (FlutterwaveService/StripeService/MonnifyService) to carry its own
     * usesWalletCredentials() branch, which PaystackService/SquadService never
     * gained. That per-service branching no longer exists at all: the later
     * gateway consolidation (2026-09-26) replaced every tenant-facing gateway
     * service with one shared `*Gateway` class per provider, and
     * `App\Services\Payments\GatewayCredentialResolver::forPayment()` now
     * substitutes platform-owned credentials for a wallet-enabled shop
     * *before* any gateway-specific branching runs -- generically, for
     * whichever gateway is passed in, Paystack/Squad included. Confirmed live
     * 2026-09-27: a super admin setting the platform's "Active gateway" to
     * Paystack still saw wallet-mode tenant checkout silently keep using
     * Flutterwave, because this list was never updated after the
     * consolidation closed the actual gap it existed to guard against. Now
     * identical to platformImplementedGatewayKeys() -- kept as its own named
     * method since the two answer conceptually different questions ("does
     * platform billing have an adapter" vs "can wallet-mode tenant checkout
     * use this gateway"), even though every currently-implemented gateway
     * satisfies both today.
     *
     * @return list<string>
     */
    public static function walletCapableGatewayKeys(): array
    {
        return [self::FLUTTERWAVE, self::STRIPE, self::MONNIFY, self::PAYSTACK, self::SQUAD];
    }

    /**
     * Platform billing's credential fields per gateway -- identical to
     * credentialFields() above. Flutterwave's `secret_key` (v3 card checkout)
     * used to be stripped out here on the theory that platform billing only
     * ever called the v4 orchestration API, but that made the field
     * impossible to save at all, including for wallet-mode tenant card
     * checkout, which also reads this same platform-level credential --
     * see PlatformFlutterwaveService::createStandardHostedCheckout().
     */
    public static function platformCredentialFields(string $gateway): array
    {
        return self::credentialFields($gateway);
    }

    public static function tenantProvider(?string $gatewayKey = null): array
    {
        $gatewayKey = $gatewayKey ?: self::FLUTTERWAVE;
        $gateway = self::onlineGateways()[$gatewayKey] ?? self::onlineGateways()[self::FLUTTERWAVE];
        $channels = [
            'opay_transfer' => [
                'label' => 'OPay and transfer',
                'requires' => 'v4 Client ID + Client Secret',
                'description' => 'Used by the live gateway adapter for direct charge, OPay, and bank transfer collection from the captive portal.',
            ],
            'card' => [
                'label' => 'Card checkout',
                'requires' => 'v3 Secret Key',
                'description' => 'Used when the customer chooses card checkout from the hosted payment page.',
            ],
            'webhook' => [
                'label' => 'Webhook confirmation',
                'requires' => 'Webhook secret hash',
                'description' => 'Allows the selected gateway to confirm payments even if the customer closes the browser.',
            ],
        ];

        if ($gatewayKey === self::PAYSTACK) {
            $channels = [
                'checkout' => [
                    'label' => 'Hosted checkout',
                    'requires' => 'Paystack Secret Key',
                    'description' => 'Used to redirect hotspot customers to Paystack checkout for card, transfer, USSD, and supported local channels.',
                ],
                'webhook' => [
                    'label' => 'Webhook confirmation',
                    'requires' => 'x-paystack-signature validation with Secret Key',
                    'description' => 'Allows Paystack to confirm completed payments even if the customer closes the browser.',
                ],
            ];
        }

        if ($gatewayKey === self::MONNIFY) {
            $channels = [
                'checkout' => [
                    'label' => 'Hosted checkout',
                    'requires' => 'Monnify API Key + Secret Key + Contract Code',
                    'description' => 'Used to redirect hotspot customers to Monnify checkout for card, account transfer, USSD, and phone-number payment.',
                ],
                'webhook' => [
                    'label' => 'Webhook confirmation',
                    'requires' => 'monnify-signature validation with Secret Key',
                    'description' => 'Allows Monnify to confirm completed payments even if the customer closes the browser.',
                ],
            ];
        }

        if ($gatewayKey === self::SQUAD) {
            $channels = [
                'checkout' => [
                    'label' => 'Hosted checkout',
                    'requires' => 'Squad Secret Key',
                    'description' => 'Used to redirect hotspot customers to Squad checkout for card, bank transfer, and USSD payments.',
                ],
                'webhook' => [
                    'label' => 'Webhook confirmation',
                    'requires' => 'x-squad-encrypted-body validation with Secret Key',
                    'description' => 'Allows Squad to confirm completed payments even if the customer closes the browser.',
                ],
            ];
        }

        if ($gatewayKey === self::STRIPE) {
            $channels = [
                'checkout' => [
                    'label' => 'Hosted Checkout',
                    'requires' => 'Stripe Secret Key',
                    'description' => 'Used to redirect hotspot customers to Stripe Checkout for card, wallet, and supported local payment methods.',
                ],
                'webhook' => [
                    'label' => 'Webhook confirmation',
                    'requires' => 'stripe-signature validation with webhook signing secret',
                    'description' => 'Allows Stripe to confirm completed payments even if the customer closes the browser.',
                ],
            ];
        }

        if ($gatewayKey === self::MANUAL_BANK) {
            $channels = [
                'instructions' => [
                    'label' => 'Bank details',
                    'requires' => 'Bank name + account name + account number',
                    'description' => 'Shown to customers on the captive portal when online checkout is not required.',
                ],
                'confirmation' => [
                    'label' => 'Admin confirmation',
                    'requires' => 'Tenant admin verifies the bank alert or statement',
                    'description' => 'Access is provisioned only after an admin confirms the pending payment.',
                ],
            ];
        }

        return [
            'key' => $gateway['key'],
            'name' => $gateway['name'],
            'logo_url' => self::gatewayLogoUrl($gateway['key']),
            'brand_color' => $gateway['brand_color'],
            'label' => 'Default tenant gateway',
            'summary' => 'Customer hotspot payments settle into the payment account configured for each tenant shop.',
            'status' => $gateway['status'],
            'channels' => $channels,
        ];
    }

    public static function platformProvider(?string $gatewayKey = null): array
    {
        $settings = app(PlatformPaymentSettingsService::class);
        $gatewayKey = $gatewayKey ?: $settings->activeGateway();
        $gateway = self::onlineGateways()[$gatewayKey] ?? self::onlineGateways()[self::FLUTTERWAVE];

        $channels = collect(self::platformReadiness($gatewayKey))
            ->mapWithKeys(fn (array $item, string $key): array => [
                $key => [
                    'label' => $item['label'],
                    'requires' => $item['label'],
                    'description' => $item['hint'],
                    'ready' => $item['ready'],
                ],
            ])
            ->all();

        return [
            'key' => $gateway['key'],
            'name' => $gateway['name'],
            'logo_url' => self::gatewayLogoUrl($gateway['key']),
            'brand_color' => $gateway['brand_color'],
            'label' => 'Default platform gateway',
            'summary' => 'Tenant subscription payments settle into the MMS Radius platform billing account.',
            'status' => $gateway['status'],
            'channels' => $channels,
        ];
    }

    /**
     * One ready/missing badge per platform credential field for the given
     * gateway (defaults to the currently active one) -- the platform-side
     * mirror of tenantReadiness(Shop $shop)'s generic non-Flutterwave branch,
     * applied uniformly to every platform gateway rather than special-casing
     * Flutterwave's old 2-channel (checkout/webhook) shape. Select fields
     * (e.g. Environment) are excluded, same reasoning as tenantReadiness().
     */
    public static function platformReadiness(?string $gatewayKey = null): array
    {
        $settings = app(PlatformPaymentSettingsService::class);
        $gatewayKey = $gatewayKey ?: $settings->activeGateway();
        $stored = $settings->gatewaySettings($gatewayKey);
        $selectFieldKeys = array_keys(self::selectFields($gatewayKey));

        return collect(self::platformCredentialFields($gatewayKey))
            ->reject(fn (string $label, string $key): bool => in_array($key, $selectFieldKeys, true))
            ->map(fn (string $label, string $key): array => [
                'label' => $label,
                'ready_badge' => $label.' saved',
                'missing_badge' => $label.' missing',
                'ready' => filled($stored[$key] ?? null),
                'hint' => filled($stored[$key] ?? null)
                    ? 'Saved securely for platform billing'
                    : 'Required before platform billing can use this gateway',
            ])
            ->all();
    }

    /**
     * 2026-10-10, confirmed live: used $shop->paymentGateway() throughout
     * -- which silently returns the PLATFORM's wallet gateway for a
     * wallet-enabled tenant, ignoring whatever this shop's own
     * payment_gateway column actually says. PaymentSettingsCard (the UI
     * for editing a shop's OWN gateway choice) renders this readiness
     * block, so a wallet-enabled tenant picking Paystack for their own
     * account saw readiness computed against the platform's gateway
     * (Monnify) instead -- checking Monnify's fields against settings
     * that were never meant to hold Monnify credentials at all, so
     * everything showed "missing" regardless of what was actually saved.
     * Reads the shop's own raw gateway now -- this answers "is this
     * shop's own configured gateway ready," not "what does checkout
     * actually use right now" (that's still Shop::paymentGateway()'s job,
     * used correctly elsewhere e.g. the real checkout dispatch).
     */
    public static function tenantReadiness(Shop $shop): array
    {
        $gateway = $shop->payment_gateway ?: self::FLUTTERWAVE;

        if ($gateway !== self::FLUTTERWAVE) {
            // 2026-10-10, confirmed live alongside the fix above:
            // paymentGatewaySettings() is the tenant's FULL multi-gateway
            // map ({paystack: {...}, monnify: {...}}), not one gateway's
            // sub-array -- the lookups below used to read $settings[$key]
            // directly (e.g. $settings['secret_key']), which only exists
            // one level deeper under the gateway's own key, so every
            // readiness badge for every non-Flutterwave gateway has
            // always shown "missing" regardless of what was actually
            // saved. Pre-existing, unrelated to the wallet-gateway bug
            // above -- caught by the new regression test for that fix.
            $settings = (array) ($shop->paymentGatewaySettings()[$gateway] ?? []);
            $selectFieldKeys = array_keys(self::selectFields($gateway));

            return collect(self::credentialFields($gateway))
                ->reject(fn (string $label, string $key): bool => in_array($key, $selectFieldKeys, true))
                ->map(function (string $label, string $key) use ($settings): array {
                    return [
                        'label' => $label,
                        'ready_badge' => $label.' saved',
                        'missing_badge' => $label.' missing',
                        'ready' => filled($settings[$key] ?? null),
                        'hint' => filled($settings[$key] ?? null)
                            ? 'Saved securely for this gateway'
                            : 'Required before this gateway adapter can be activated',
                    ];
                })
                ->all();
        }

        return [
            'opay_transfer' => [
                'label' => 'OPay/transfer',
                'ready_badge' => 'OPay/transfer ready',
                'missing_badge' => 'OPay/transfer missing',
                'ready' => $shop->hasCompleteFlutterwaveCredentials(),
                'hint' => $shop->hasCompleteFlutterwaveCredentials()
                    ? 'v4 client credentials saved'
                    : 'Needs v4 Client ID and Client Secret',
            ],
            'card' => [
                'label' => 'Card checkout',
                'ready_badge' => 'Card checkout ready',
                'missing_badge' => 'Card key missing',
                'ready' => $shop->hasFlutterwaveHostedCheckoutKey(),
                'hint' => $shop->hasFlutterwaveHostedCheckoutKey()
                    ? 'v3 secret key saved'
                    : 'Needs v3 Secret Key',
            ],
            'webhook' => [
                'label' => 'Webhook',
                'ready_badge' => 'Webhook ready',
                'missing_badge' => 'Webhook missing',
                'ready' => $shop->hasFlutterwaveWebhookSecret(),
                'hint' => $shop->hasFlutterwaveWebhookSecret()
                    ? 'secret hash saved'
                    : 'Recommended for automatic confirmation',
            ],
        ];
    }

    public static function paymentMethods(): array
    {
        return [
            self::FLUTTERWAVE => 'Flutterwave',
            self::PAYSTACK => 'Paystack',
            self::MONNIFY => 'Monnify',
            self::SQUAD => 'Squad',
            self::STRIPE => 'Stripe',
            self::MANUAL_BANK => 'Manual bank transfer',
            'voucher_cash' => 'Voucher cash',
        ];
    }

    public static function providerLabel(?string $provider): string
    {
        return self::paymentMethods()[$provider] ?? str((string) $provider)->replace('_', ' ')->headline()->toString();
    }
}
