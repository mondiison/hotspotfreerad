<?php

namespace Tests\Feature;

use App\Models\Package;
use App\Models\PppoeSubscriber;
use App\Models\Router;
use App\Models\Shop;
use App\Models\Tenant;
use App\Models\User;
use App\Services\ShopManagementService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Per-shop "Take online payments" switch (2027-01-01), plus hiding the pay
 * button automatically when a shop has nothing to charge through.
 */
class ShopOnlinePaymentsTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_configured_shop_shows_the_pay_button(): void
    {
        [$router] = $this->fixture(shop: ['flutterwave_client_id' => 'id', 'flutterwave_client_secret' => 'secret']);

        $this->portal($router)->assertSee(route('hotspot.pay'), false);
    }

    public function test_the_shop_switch_hides_the_pay_button_and_free_access(): void
    {
        [$router] = $this->fixture(shop: [
            'flutterwave_client_id' => 'id',
            'flutterwave_client_secret' => 'secret',
            'online_payments_enabled' => false,
            'trial_enabled' => true,
            'contact_phone' => '+2348000000000',
        ]);

        $this->portal($router)
            ->assertDontSee(route('hotspot.pay'), false)
            ->assertSee('Contact us to get a code for this package')
            ->assertSee('tel:+2348000000000', false)
            ->assertDontSee('Free trial');
    }

    public function test_the_shop_switch_blocks_checkout_directly(): void
    {
        [$router, $package] = $this->fixture(shop: ['online_payments_enabled' => false]);

        $this->post(route('hotspot.pay'), [
            'mac' => 'AA:BB:CC:DD:EE:FF',
            'nasid' => $router->nas_identifier,
            'package_id' => $package->id,
        ])->assertForbidden();
    }

    public function test_an_unconfigured_shop_hides_the_pay_button_but_keeps_the_free_trial(): void
    {
        [$router] = $this->fixture(shop: ['trial_enabled' => true]);

        $this->portal($router)
            ->assertDontSee(route('hotspot.pay'), false)
            ->assertSee('Contact us to get a code for this package')
            ->assertSee('Free trial');
    }

    public function test_wallet_mode_counts_as_configured(): void
    {
        [$router] = $this->fixture(tenant: ['wallet_enabled' => true]);

        $this->portal($router)->assertSee(route('hotspot.pay'), false);
    }

    public function test_manual_bank_transfer_counts_once_an_account_number_is_saved(): void
    {
        [$router] = $this->fixture(
            tenant: ['payment_gateway_settings' => ['manual_bank' => ['account_number' => '0123456789']]],
            shop: ['payment_gateway' => 'manual_bank'],
        );

        $this->portal($router)->assertSee(route('hotspot.pay'), false);
    }

    public function test_pppoe_renewal_shows_contact_details_instead_of_paying_when_unavailable(): void
    {
        [$router, , $shop] = $this->fixture(shop: ['contact_phone' => '+2348000000000']);
        $subscriber = $this->pppoeSubscriber($shop);

        $this->get(route('pppoe.renewal.show', $subscriber->public_token))
            ->assertOk()
            ->assertDontSee(route('pppoe.renewal.pay', $subscriber->public_token), false)
            ->assertSee('tel:+2348000000000', false);

        $this->post(route('pppoe.renewal.pay', $subscriber->public_token))
            ->assertRedirect(route('pppoe.renewal.show', $subscriber->public_token));
        $this->assertDatabaseCount('payments', 0);
    }

    public function test_saving_a_shop_without_the_field_leaves_the_switch_alone(): void
    {
        [, , $shop] = $this->fixture(shop: ['online_payments_enabled' => false]);
        $admin = User::factory()->create(['tenant_id' => $shop->tenant_id, 'role' => 'tenant_admin', 'is_active' => true]);

        app(ShopManagementService::class)->update($shop, ['tenant_id' => $shop->tenant_id, 'name' => 'Renamed'], $admin);

        $this->assertFalse($shop->fresh()->online_payments_enabled);
        $this->assertSame('Renamed', $shop->fresh()->name);
    }

    private function portal(Router $router)
    {
        return $this->get('/hotspot/portal?mac=AA:BB:CC:DD:EE:FF&nasid='.$router->nas_identifier)->assertOk();
    }

    private function fixture(array $tenant = [], array $shop = []): array
    {
        $tenantModel = Tenant::create(array_merge([
            'company_name' => 'Demo ISP',
            'owner_email' => 'owner@example.com',
        ], $tenant));

        $shopModel = Shop::create(array_merge([
            'tenant_id' => $tenantModel->id,
            'name' => 'Demo Shop',
        ], $shop));

        $router = Router::create([
            'shop_id' => $shopModel->id,
            'name' => 'Main Router',
            'nas_identifier' => 'demo-router',
            'wireguard_internal_ip' => '10.8.0.10',
            'shared_secret' => 'radius-secret',
        ]);

        $package = Package::create([
            'shop_id' => $shopModel->id,
            'name' => 'One Hour Ultra',
            'price' => 500,
            'currency' => 'NGN',
            'limit_uptime_seconds' => 3600,
            'speed_limit_profile' => '5M/5M',
            'is_active' => true,
        ]);

        return [$router, $package, $shopModel];
    }

    private function pppoeSubscriber(Shop $shop): PppoeSubscriber
    {
        $package = Package::create([
            'shop_id' => $shop->id,
            'name' => 'Home 10M',
            'service_type' => 'pppoe',
            'price' => 12000,
            'currency' => 'NGN',
            'limit_uptime_seconds' => 2592000,
            'speed_limit_profile' => '10M/10M',
            'is_active' => true,
        ]);

        return PppoeSubscriber::create([
            'shop_id' => $shop->id,
            'package_id' => $package->id,
            'username' => 'customer001',
            'password' => 'secret-pass',
            'starts_at' => now()->subMonth(),
            'expires_at' => now()->addDay(),
            'is_active' => true,
        ]);
    }
}
