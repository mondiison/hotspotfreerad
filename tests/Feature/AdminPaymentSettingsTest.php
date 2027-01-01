<?php

namespace Tests\Feature;

use App\Jobs\SyncRouterWalledGarden;
use App\Livewire\Admin\PaymentSettingsCard;
use App\Models\Router;
use App\Models\Shop;
use App\Models\Tenant;
use App\Models\User;
use App\Services\PaymentSettingsService;
use App\Support\PaymentGatewayCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\TestCase;

class AdminPaymentSettingsTest extends TestCase
{
    use RefreshDatabase;

    public function test_tenant_admin_sees_only_own_shop_payment_settings(): void
    {
        [$tenantOne, $tenantTwo] = $this->tenants();
        $ownShop = $this->shop($tenantOne, 'Own Shop', true);
        $otherShop = $this->shop($tenantTwo, 'Other Shop', false);

        $user = User::factory()->create([
            'tenant_id' => $tenantOne->id,
            'role' => 'tenant_admin',
            'is_active' => true,
        ]);

        $this->actingAs($user)
            ->get(route('admin.payment-settings.index'))
            ->assertOk()
            ->assertSee('Payment Setup')
            ->assertSee($ownShop->name)
            ->assertSee('OPay/transfer ready')
            ->assertSee('Card checkout ready')
            ->assertDontSee($otherShop->name);
    }

    public function test_tenant_admin_can_update_own_shop_payment_settings(): void
    {
        [$tenant] = $this->tenants();
        $shop = $this->shop($tenant, 'Main Shop', false);
        $user = User::factory()->create([
            'tenant_id' => $tenant->id,
            'role' => 'tenant_admin',
            'is_active' => true,
        ]);

        $this->actingAs($user)
            ->put(route('admin.payment-settings.update', $shop), [
                'payment_gateway' => 'flutterwave',
                'flutterwave_client_id' => 'tenant-client-id',
                'flutterwave_client_secret' => 'tenant-client-secret',
                'flutterwave_secret_key' => 'FLWSECK_TEST-tenant-secret-key',
                'flutterwave_webhook_secret' => 'tenant-webhook-secret',
            ])
            ->assertRedirect(route('admin.payment-settings.index'));

        $shop->refresh();

        $this->assertTrue($shop->hasCompleteFlutterwaveCredentials());
        $this->assertTrue($shop->hasFlutterwaveHostedCheckoutKey());
        $this->assertTrue($shop->hasFlutterwaveWebhookSecret());
        $this->assertSame('flutterwave', $shop->payment_gateway);
        $this->assertSame('tenant-client-id', $shop->flutterwave_client_id);
        $this->assertSame('tenant-client-secret', $shop->flutterwave_client_secret);
        $this->assertSame('FLWSECK_TEST-tenant-secret-key', $shop->flutterwave_secret_key);
        $this->assertSame('tenant-webhook-secret', $shop->flutterwave_webhook_secret);
    }

    /**
     * 2026-12-14: a super admin can turn off online payments for a
     * cash/voucher-only tenant -- the nav link already hides this page
     * (see NavGroupsTest), this confirms the real backstop if the route
     * is still reached directly (a bookmark, a stale tab).
     */
    public function test_payment_settings_page_is_forbidden_when_the_tenants_online_payments_are_off(): void
    {
        [$tenant] = $this->tenants();
        $tenant->update(['online_payments_enabled' => false]);
        $shop = $this->shop($tenant, 'Main Shop', false);
        $user = User::factory()->create([
            'tenant_id' => $tenant->id,
            'role' => 'tenant_admin',
            'is_active' => true,
        ]);

        $this->actingAs($user)
            ->get(route('admin.payment-settings.index'))
            ->assertForbidden();

        $this->actingAs($user)
            ->put(route('admin.payment-settings.update', $shop), [
                'payment_gateway' => 'flutterwave',
            ])
            ->assertForbidden();
    }

    /**
     * updateBankTransferFallback() is reached only via PaymentSettingsCard's
     * own Livewire action, never PaymentSettingsController -- a genuinely
     * separate entry point from the test above, so it needs its own
     * direct confirmation that the service-layer guard actually covers it.
     */
    public function test_bank_transfer_fallback_update_is_rejected_when_the_tenants_online_payments_are_off(): void
    {
        [$tenant] = $this->tenants();
        $tenant->update(['online_payments_enabled' => false]);
        $shop = $this->shop($tenant, 'Main Shop', false);
        $user = User::factory()->create([
            'tenant_id' => $tenant->id,
            'role' => 'tenant_admin',
            'is_active' => true,
        ]);

        $this->expectException(ValidationException::class);

        app(PaymentSettingsService::class)->updateBankTransferFallback($shop, [
            'show_bank_transfer_fallback' => true,
        ], $user);
    }

    public function test_catalog_knows_which_gateways_charge_in_a_currency(): void
    {
        $this->assertTrue(PaymentGatewayCatalog::supportsCurrency('flutterwave', 'KES'));
        $this->assertTrue(PaymentGatewayCatalog::supportsCurrency('paystack', 'ghs'));
        $this->assertFalse(PaymentGatewayCatalog::supportsCurrency('monnify', 'USD'));
        $this->assertFalse(PaymentGatewayCatalog::supportsCurrency('squad', 'KES'));
        $this->assertTrue(PaymentGatewayCatalog::supportsCurrency('stripe', 'JPY'));
        $this->assertTrue(PaymentGatewayCatalog::supportsCurrency('manual_bank', 'INR'));
        $this->assertSame(['stripe', 'manual_bank'], PaymentGatewayCatalog::gatewaysForCurrency('JPY'));
    }

    public function test_a_gateway_that_cannot_charge_in_the_tenants_currency_is_rejected(): void
    {
        [$tenant] = $this->tenants();
        $tenant->update(['currency' => 'USD']);
        $shop = $this->shop($tenant, 'Main Shop', false);
        $user = User::factory()->create(['tenant_id' => $tenant->id, 'role' => 'tenant_admin', 'is_active' => true]);

        try {
            app(PaymentSettingsService::class)->update($shop, ['payment_gateway' => 'monnify'], $user);
            $this->fail('Monnify should not be allowed for a USD tenant.');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString("can't charge in USD", $exception->errors()['payment_gateway'][0]);
        }

        app(PaymentSettingsService::class)->update($shop, ['payment_gateway' => 'stripe'], $user);
        $this->assertSame('stripe', $shop->fresh()->payment_gateway);
    }

    public function test_re_saving_the_gateway_a_shop_already_uses_is_still_allowed(): void
    {
        [$tenant] = $this->tenants();
        $shop = $this->shop($tenant, 'Main Shop', false);
        $shop->update(['payment_gateway' => 'monnify']);
        $tenant->update(['currency' => 'USD']);
        $user = User::factory()->create(['tenant_id' => $tenant->id, 'role' => 'tenant_admin', 'is_active' => true]);

        app(PaymentSettingsService::class)->update($shop->fresh(), ['payment_gateway' => 'monnify'], $user);

        $this->assertSame('monnify', $shop->fresh()->payment_gateway);
    }

    public function test_tenant_admin_cannot_update_another_tenants_shop_payment_settings(): void
    {
        [$tenantOne, $tenantTwo] = $this->tenants();
        $otherShop = $this->shop($tenantTwo, 'Other Shop', false);
        $user = User::factory()->create([
            'tenant_id' => $tenantOne->id,
            'role' => 'tenant_admin',
            'is_active' => true,
        ]);

        $this->actingAs($user)
            ->put(route('admin.payment-settings.update', $otherShop), [
                'flutterwave_client_id' => 'blocked-client-id',
                'flutterwave_client_secret' => 'blocked-client-secret',
            ])
            ->assertForbidden();

        $this->assertNull($otherShop->refresh()->flutterwave_client_id);
    }

    public function test_tenant_admin_can_select_future_shop_gateway_without_credentials(): void
    {
        [$tenant] = $this->tenants();
        $shop = $this->shop($tenant, 'Future Gateway Shop', false);
        $user = User::factory()->create([
            'tenant_id' => $tenant->id,
            'role' => 'tenant_admin',
            'is_active' => true,
        ]);

        $this->actingAs($user)
            ->put(route('admin.payment-settings.update', $shop), [
                'payment_gateway' => 'monnify',
            ])
            ->assertRedirect(route('admin.payment-settings.index'));

        $this->assertSame('monnify', $shop->refresh()->payment_gateway);
    }

    public function test_switching_gateway_dispatches_a_walled_garden_sync_for_every_shop_router(): void
    {
        Queue::fake();

        [$tenant] = $this->tenants();
        $shop = $this->shop($tenant, 'Multi Router Shop', false);
        $routerOne = Router::create([
            'shop_id' => $shop->id,
            'name' => 'Router One',
            'nas_identifier' => 'multi-router-one',
            'wireguard_internal_ip' => '10.8.0.200',
            'shared_secret' => 'radius-secret',
        ]);
        $routerTwo = Router::create([
            'shop_id' => $shop->id,
            'name' => 'Router Two',
            'nas_identifier' => 'multi-router-two',
            'wireguard_internal_ip' => '10.8.0.201',
            'shared_secret' => 'radius-secret',
        ]);
        $user = User::factory()->create([
            'tenant_id' => $tenant->id,
            'role' => 'tenant_admin',
            'is_active' => true,
        ]);

        $this->actingAs($user)
            ->put(route('admin.payment-settings.update', $shop), [
                'payment_gateway' => 'squad',
            ])
            ->assertRedirect(route('admin.payment-settings.index'));

        Queue::assertPushed(SyncRouterWalledGarden::class, 2);
        Queue::assertPushed(fn (SyncRouterWalledGarden $job): bool => $job->routerId() === $routerOne->id);
        Queue::assertPushed(fn (SyncRouterWalledGarden $job): bool => $job->routerId() === $routerTwo->id);
    }

    public function test_saving_without_changing_gateway_does_not_dispatch_a_walled_garden_sync(): void
    {
        Queue::fake();

        [$tenant] = $this->tenants();
        $shop = $this->shop($tenant, 'Same Gateway Shop', false);
        $shop->update(['payment_gateway' => 'squad']);
        Router::create([
            'shop_id' => $shop->id,
            'name' => 'Router One',
            'nas_identifier' => 'same-gateway-router',
            'wireguard_internal_ip' => '10.8.0.202',
            'shared_secret' => 'radius-secret',
        ]);
        $user = User::factory()->create([
            'tenant_id' => $tenant->id,
            'role' => 'tenant_admin',
            'is_active' => true,
        ]);

        $this->actingAs($user)
            ->put(route('admin.payment-settings.update', $shop), [
                'payment_gateway' => 'squad',
            ])
            ->assertRedirect(route('admin.payment-settings.index'));

        Queue::assertNotPushed(SyncRouterWalledGarden::class);
    }

    public function test_client_credentials_must_be_saved_together(): void
    {
        [$tenant] = $this->tenants();
        $shop = $this->shop($tenant, 'Main Shop', false);
        $user = User::factory()->create([
            'tenant_id' => $tenant->id,
            'role' => 'tenant_admin',
            'is_active' => true,
        ]);

        $this->actingAs($user)
            ->from(route('admin.payment-settings.index'))
            ->put(route('admin.payment-settings.update', $shop), [
                'flutterwave_client_id' => 'tenant-client-id',
            ])
            ->assertRedirect(route('admin.payment-settings.index'))
            ->assertSessionHasErrors('flutterwave_client_secret');
    }

    public function test_livewire_payment_settings_card_saves_credentials(): void
    {
        [$tenant] = $this->tenants();
        $shop = $this->shop($tenant, 'Livewire Shop', false)->load('tenant');
        $shop->payments_count = 0;
        $user = User::factory()->create([
            'tenant_id' => $tenant->id,
            'role' => 'tenant_admin',
            'is_active' => true,
        ]);

        $this->actingAs($user);

        Livewire::test(PaymentSettingsCard::class, ['shop' => $shop])
            ->set('flutterwave_client_id', 'livewire-client-id')
            ->set('flutterwave_client_secret', 'livewire-client-secret')
            ->set('flutterwave_secret_key', 'FLWSECK_TEST-livewire-secret-key')
            ->set('flutterwave_webhook_secret', 'livewire-webhook-secret')
            ->call('save')
            ->assertHasNoErrors()
            ->assertSee('Payment settings updated for Livewire Shop.')
            ->assertSee('OPay/transfer ready')
            ->assertSee('Card checkout ready')
            ->assertSee('Webhook ready');

        $shop->refresh();

        $this->assertSame('livewire-client-id', $shop->flutterwave_client_id);
        $this->assertSame('livewire-client-secret', $shop->flutterwave_client_secret);
        $this->assertSame('FLWSECK_TEST-livewire-secret-key', $shop->flutterwave_secret_key);
        $this->assertSame('livewire-webhook-secret', $shop->flutterwave_webhook_secret);
    }

    /**
     * 2026-11-09, direct request: a tenant can show bank transfer details
     * on the hotspot portal (under "Don't have a code?") as a fallback for
     * customers who can't finish online checkout, without that choice
     * changing which gateway real checkout actually uses -- the form above
     * (payment_gateway/gateway_settings) stays completely untouched by
     * this independent save.
     */
    public function test_livewire_payment_settings_card_saves_bank_transfer_fallback_independently_of_the_active_gateway(): void
    {
        [$tenant] = $this->tenants();
        $shop = $this->shop($tenant, 'Fallback Shop', false)->load('tenant');
        $shop->update(['payment_gateway' => 'monnify']);
        $shop->payments_count = 0;
        $user = User::factory()->create([
            'tenant_id' => $tenant->id,
            'role' => 'tenant_admin',
            'is_active' => true,
        ]);

        $this->actingAs($user);

        Livewire::test(PaymentSettingsCard::class, ['shop' => $shop])
            ->set('show_bank_transfer_fallback', true)
            ->set('bank_transfer_fallback.bank_name', 'GTBank')
            ->set('bank_transfer_fallback.account_name', 'Fallback Shop')
            ->set('bank_transfer_fallback.account_number', '0123456789')
            ->set('bank_transfer_fallback.instructions', 'Message us your reference after paying.')
            ->call('saveBankTransferFallback')
            ->assertHasNoErrors()
            ->assertSee('Bank transfer fallback updated for Fallback Shop.');

        $shop->refresh();
        $shop->load('tenant');

        $this->assertTrue((bool) $shop->show_bank_transfer_fallback);
        $this->assertSame('monnify', $shop->payment_gateway);
        $this->assertSame([
            'bank_name' => 'GTBank',
            'account_name' => 'Fallback Shop',
            'account_number' => '0123456789',
            'instructions' => 'Message us your reference after paying.',
        ], $shop->paymentGatewaySettings()[PaymentGatewayCatalog::MANUAL_BANK]);
    }

    public function test_livewire_payment_settings_card_bank_transfer_fallback_prefills_saved_values(): void
    {
        [$tenant] = $this->tenants();
        $shop = $this->shop($tenant, 'Prefill Shop', false)->load('tenant');
        $shop->payments_count = 0;
        $tenant->update([
            'payment_gateway_settings' => [
                PaymentGatewayCatalog::MANUAL_BANK => [
                    'bank_name' => 'Zenith Bank',
                    'account_number' => '9988776655',
                ],
            ],
        ]);
        $user = User::factory()->create([
            'tenant_id' => $tenant->id,
            'role' => 'tenant_admin',
            'is_active' => true,
        ]);

        $this->actingAs($user);

        Livewire::test(PaymentSettingsCard::class, ['shop' => $shop->refresh()])
            ->assertSet('bank_transfer_fallback.bank_name', 'Zenith Bank')
            ->assertSet('bank_transfer_fallback.account_number', '9988776655');
    }

    /**
     * Regression test for a 2026-09-24 live report: the rendered form's
     * Flutterwave credential inputs are bound to gateway_settings.{field}
     * (PaymentSettingsCard's generic per-gateway field loop -- the same
     * binding every other gateway already uses), never directly to the
     * dedicated flutterwave_* Livewire properties. PaymentSettingsService::
     * updates() used `??` to fall back from those dedicated properties to
     * gateway_settings, but `??` only triggers on null, and the dedicated
     * properties are always an empty string (never null) since nothing
     * binds to them -- so a credential typed into the real form field could
     * never actually reach the encrypted shop columns FlutterwaveService
     * reads from, no matter how many times it was saved. The other test
     * above (saves_credentials) exercises the dedicated properties directly
     * and was passing the whole time, masking this -- it doesn't reflect
     * what the real form actually submits.
     */
    public function test_livewire_payment_settings_card_saves_flutterwave_credentials_via_the_real_form_fields(): void
    {
        [$tenant] = $this->tenants();
        $shop = $this->shop($tenant, 'Real Form Shop', false)->load('tenant');
        $shop->payments_count = 0;
        $user = User::factory()->create([
            'tenant_id' => $tenant->id,
            'role' => 'tenant_admin',
            'is_active' => true,
        ]);

        $this->actingAs($user);

        Livewire::test(PaymentSettingsCard::class, ['shop' => $shop])
            ->set('gateway_settings.client_id', 'real-form-client-id')
            ->set('gateway_settings.client_secret', 'real-form-client-secret')
            ->set('gateway_settings.secret_key', 'FLWSECK_TEST-real-form-secret-key')
            ->set('gateway_settings.webhook_secret', 'real-form-webhook-secret')
            ->call('save')
            ->assertHasNoErrors()
            ->assertSee('OPay/transfer ready')
            ->assertSee('Card checkout ready')
            ->assertSee('Webhook ready');

        $shop->refresh();

        $this->assertSame('real-form-client-id', $shop->flutterwave_client_id);
        $this->assertSame('real-form-client-secret', $shop->flutterwave_client_secret);
        $this->assertSame('FLWSECK_TEST-real-form-secret-key', $shop->flutterwave_secret_key);
        $this->assertSame('real-form-webhook-secret', $shop->flutterwave_webhook_secret);
    }

    public function test_livewire_payment_settings_card_saves_branded_gateway_settings(): void
    {
        [$tenant] = $this->tenants();
        $shop = $this->shop($tenant, 'Monnify Shop', false)->load('tenant');
        $shop->payments_count = 0;
        $user = User::factory()->create([
            'tenant_id' => $tenant->id,
            'role' => 'tenant_admin',
            'is_active' => true,
        ]);

        $this->actingAs($user);

        Livewire::test(PaymentSettingsCard::class, ['shop' => $shop])
            ->set('payment_gateway', 'monnify')
            ->set('gateway_settings.public_key', 'MK_TEST_PUBLIC')
            ->set('gateway_settings.secret_key', 'MK_TEST_SECRET')
            ->set('gateway_settings.contract_code', '1234567890')
            ->call('save')
            ->assertHasNoErrors()
            ->assertSee('Monnify');

        $shop->refresh();
        $tenant->refresh();

        $this->assertSame('monnify', $shop->payment_gateway);
        $this->assertSame('MK_TEST_PUBLIC', $tenant->payment_gateway_settings['monnify']['public_key']);
        $this->assertSame('MK_TEST_SECRET', $tenant->payment_gateway_settings['monnify']['secret_key']);
        $this->assertSame('1234567890', $tenant->payment_gateway_settings['monnify']['contract_code']);
    }

    /**
     * 2026-10-10, confirmed live: picking Paystack and saving on a
     * wallet-enabled tenant's shop used to snap the gateway dropdown
     * straight back to whatever the platform's own wallet gateway
     * happened to be (Monnify in production) the instant the form
     * re-hydrated after save, and readiness showed everything "missing"
     * -- both read $shop->paymentGateway() (wallet-aware) instead of the
     * shop's own raw payment_gateway column this form actually edits.
     * The save itself was never broken; only the post-save display was.
     */
    public function test_wallet_enabled_tenant_can_still_pick_their_own_gateway_for_this_shop(): void
    {
        [$tenant] = $this->tenants();
        $tenant->forceFill(['wallet_enabled' => true])->save();
        $shop = $this->shop($tenant, 'Wallet Tenant Shop', false)->load('tenant');
        $shop->payments_count = 0;
        $user = User::factory()->create([
            'tenant_id' => $tenant->id,
            'role' => 'tenant_admin',
            'is_active' => true,
        ]);

        $this->actingAs($user);

        Livewire::test(PaymentSettingsCard::class, ['shop' => $shop])
            ->set('payment_gateway', 'paystack')
            ->set('gateway_settings.public_key', 'PK_TEST_PUBLIC')
            ->set('gateway_settings.secret_key', 'PK_TEST_SECRET')
            ->call('save')
            ->assertHasNoErrors()
            // Previously failed here: reverted to 'monnify' after save.
            ->assertSet('payment_gateway', 'paystack')
            ->assertSee('Secret Key saved')
            ->assertSee('wallet mode on');

        $shop->refresh();
        $this->assertSame('paystack', $shop->payment_gateway);
        $this->assertTrue($shop->hasConfiguredPaymentGateway());
    }

    public function test_leaving_a_gateway_field_blank_keeps_its_saved_value_instead_of_wiping_it(): void
    {
        [$tenant] = $this->tenants();
        $shop = $this->shop($tenant, 'Squad Shop', false)->load('tenant');
        $shop->payments_count = 0;
        $user = User::factory()->create([
            'tenant_id' => $tenant->id,
            'role' => 'tenant_admin',
            'is_active' => true,
        ]);

        $this->actingAs($user);

        // First save: public_key + secret_key.
        Livewire::test(PaymentSettingsCard::class, ['shop' => $shop])
            ->set('payment_gateway', 'squad')
            ->set('gateway_settings.public_key', 'sq_pk_original')
            ->set('gateway_settings.secret_key', 'sq_sk_original')
            ->call('save')
            ->assertHasNoErrors();

        $shop->refresh();
        $tenant->refresh();
        $this->assertSame('sq_pk_original', $tenant->payment_gateway_settings['squad']['public_key']);
        $this->assertSame('sq_sk_original', $tenant->payment_gateway_settings['squad']['secret_key']);

        // Second save: only change environment, leave secret fields blank
        // (as the "leave blank to keep saved value" placeholder promises).
        Livewire::test(PaymentSettingsCard::class, ['shop' => $shop])
            ->set('gateway_settings.environment', 'live')
            ->call('save')
            ->assertHasNoErrors();

        $tenant->refresh();
        $this->assertSame('sq_pk_original', $tenant->payment_gateway_settings['squad']['public_key']);
        $this->assertSame('sq_sk_original', $tenant->payment_gateway_settings['squad']['secret_key']);
        $this->assertSame('live', $tenant->payment_gateway_settings['squad']['environment']);
    }

    public function test_gateway_environment_only_accepts_live_or_test(): void
    {
        [$tenant] = $this->tenants();
        $shop = $this->shop($tenant, 'Squad Shop', false)->load('tenant');
        $shop->payments_count = 0;
        $user = User::factory()->create([
            'tenant_id' => $tenant->id,
            'role' => 'tenant_admin',
            'is_active' => true,
        ]);

        $this->actingAs($user);

        Livewire::test(PaymentSettingsCard::class, ['shop' => $shop])
            ->set('payment_gateway', 'squad')
            ->set('gateway_settings.environment', 'production')
            ->call('save')
            ->assertHasErrors('gateway_settings.environment');
    }

    public function test_environment_is_excluded_from_gateway_readiness_badges(): void
    {
        [$tenant] = $this->tenants();
        $shop = $this->shop($tenant, 'Squad Shop', false)->load('tenant');
        $shop->update(['payment_gateway' => 'squad']);

        $readiness = PaymentGatewayCatalog::tenantReadiness($shop->fresh());

        $this->assertArrayNotHasKey('environment', $readiness);
        $this->assertArrayHasKey('public_key', $readiness);
        $this->assertArrayHasKey('secret_key', $readiness);
    }

    public function test_paystack_environment_dropdown_is_saved_alongside_detected_key_badge(): void
    {
        [$tenant] = $this->tenants();
        $shop = $this->shop($tenant, 'Paystack Shop', false)->load('tenant');
        $shop->payments_count = 0;
        $user = User::factory()->create([
            'tenant_id' => $tenant->id,
            'role' => 'tenant_admin',
            'is_active' => true,
        ]);

        $this->actingAs($user);

        $this->assertArrayHasKey('environment', PaymentGatewayCatalog::selectFields('paystack'));

        Livewire::test(PaymentSettingsCard::class, ['shop' => $shop])
            ->set('payment_gateway', 'paystack')
            ->set('gateway_settings.public_key', 'pk_test_paystack')
            ->set('gateway_settings.secret_key', 'sk_test_paystack')
            ->set('gateway_settings.environment', 'test')
            ->call('save')
            ->assertHasNoErrors();

        $tenant->refresh();
        $this->assertSame('test', $tenant->payment_gateway_settings['paystack']['environment']);

        Livewire::test(PaymentSettingsCard::class, ['shop' => $shop->refresh()])
            ->assertSee('Detected: Test key')
            ->assertDontSee("doesn't match the saved key", false);
    }

    public function test_paystack_environment_dropdown_warns_when_it_disagrees_with_the_saved_key(): void
    {
        [$tenant] = $this->tenants();
        $shop = $this->shop($tenant, 'Paystack Mismatch Shop', false)->load('tenant');
        $shop->payments_count = 0;
        $user = User::factory()->create([
            'tenant_id' => $tenant->id,
            'role' => 'tenant_admin',
            'is_active' => true,
        ]);

        $this->actingAs($user);

        Livewire::test(PaymentSettingsCard::class, ['shop' => $shop])
            ->set('payment_gateway', 'paystack')
            ->set('gateway_settings.public_key', 'pk_test_paystack')
            ->set('gateway_settings.secret_key', 'sk_test_paystack')
            ->set('gateway_settings.environment', 'live')
            ->call('save')
            ->assertHasNoErrors();

        Livewire::test(PaymentSettingsCard::class, ['shop' => $shop->refresh()])
            ->assertSee('Detected: Test key')
            ->assertSee("doesn't match the saved key", false);
    }

    public function test_stripe_detected_environment_badge_reflects_live_key(): void
    {
        [$tenant] = $this->tenants();
        $shop = $this->shop($tenant, 'Stripe Shop', false)->load('tenant');
        $shop->payments_count = 0;
        $user = User::factory()->create([
            'tenant_id' => $tenant->id,
            'role' => 'tenant_admin',
            'is_active' => true,
        ]);

        $this->actingAs($user);

        Livewire::test(PaymentSettingsCard::class, ['shop' => $shop])
            ->set('payment_gateway', 'stripe')
            ->set('gateway_settings.publishable_key', 'pk_live_stripe')
            ->set('gateway_settings.secret_key', 'sk_live_stripe')
            ->call('save')
            ->assertHasNoErrors();

        Livewire::test(PaymentSettingsCard::class, ['shop' => $shop->refresh()])
            ->assertSee('Detected: Live key');
    }

    public function test_squad_keeps_editable_environment_field_without_detected_badge(): void
    {
        [$tenant] = $this->tenants();
        $shop = $this->shop($tenant, 'Squad Shop', false)->load('tenant');
        $shop->payments_count = 0;
        $user = User::factory()->create([
            'tenant_id' => $tenant->id,
            'role' => 'tenant_admin',
            'is_active' => true,
        ]);

        $this->actingAs($user);

        Livewire::test(PaymentSettingsCard::class, ['shop' => $shop])
            ->set('payment_gateway', 'squad')
            ->assertDontSee('Detected: Live key')
            ->assertDontSee('Detected: Test key')
            ->assertDontSee('Environment not detected');
    }

    public function test_livewire_payment_settings_card_validates_credentials_together(): void
    {
        [$tenant] = $this->tenants();
        $shop = $this->shop($tenant, 'Livewire Shop', false)->load('tenant');
        $shop->payments_count = 0;
        $user = User::factory()->create([
            'tenant_id' => $tenant->id,
            'role' => 'tenant_admin',
            'is_active' => true,
        ]);

        $this->actingAs($user);

        Livewire::test(PaymentSettingsCard::class, ['shop' => $shop])
            ->set('flutterwave_client_id', 'livewire-client-id')
            ->call('save')
            ->assertHasErrors('flutterwave_client_secret');
    }

    public function test_livewire_payment_settings_card_clears_saved_credentials(): void
    {
        [$tenant] = $this->tenants();
        $shop = $this->shop($tenant, 'Configured Shop', true)->load('tenant');
        $shop->payments_count = 0;
        $user = User::factory()->create([
            'tenant_id' => $tenant->id,
            'role' => 'tenant_admin',
            'is_active' => true,
        ]);

        $this->actingAs($user);

        Livewire::test(PaymentSettingsCard::class, ['shop' => $shop])
            ->set('clear_flutterwave_credentials', true)
            ->set('clear_flutterwave_secret_key', true)
            ->set('clear_flutterwave_webhook_secret', true)
            ->call('save')
            ->assertHasNoErrors()
            ->assertSee('Payment settings updated for Configured Shop.')
            ->assertSee('OPay/transfer missing')
            ->assertSee('Card key missing')
            ->assertSee('Webhook missing');

        $shop->refresh();

        $this->assertNull($shop->flutterwave_client_id);
        $this->assertNull($shop->flutterwave_client_secret);
        $this->assertNull($shop->flutterwave_secret_key);
        $this->assertNull($shop->flutterwave_webhook_secret);
    }

    private function tenants(): array
    {
        return [
            Tenant::create([
                'company_name' => 'Tenant One',
                'owner_email' => 'one@example.com',
            ]),
            Tenant::create([
                'company_name' => 'Tenant Two',
                'owner_email' => 'two@example.com',
            ]),
        ];
    }

    private function shop(Tenant $tenant, string $name, bool $configured): Shop
    {
        return Shop::create([
            'tenant_id' => $tenant->id,
            'name' => $name,
            'is_active' => true,
            'flutterwave_client_id' => $configured ? 'client-id' : null,
            'flutterwave_client_secret' => $configured ? 'client-secret' : null,
            'flutterwave_secret_key' => $configured ? 'FLWSECK_TEST-secret-key' : null,
            'flutterwave_webhook_secret' => $configured ? 'webhook-secret' : null,
        ]);
    }
}
