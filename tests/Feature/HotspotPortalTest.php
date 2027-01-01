<?php

namespace Tests\Feature;

use App\Jobs\RetryMacAuthOnShopRouters;
use App\Jobs\VerifyHotspotPaymentWebhook;
use App\Models\BillingPlan;
use App\Models\Package;
use App\Models\Payment;
use App\Models\PlatformSetting;
use App\Models\PosDevice;
use App\Models\Router;
use App\Models\Shop;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Models\TenantBillingSubscription;
use App\Models\TrialRedemption;
use App\Models\TrustedWifiDevice;
use App\Models\Voucher;
use App\Models\VoucherBatch;
use App\Models\Wallet;
use App\Support\HotspotTemplateCatalog;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

class HotspotPortalTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        $this->createRadiusTables();
    }

    public function test_portal_resolves_router_and_lists_active_packages(): void
    {
        $tenant = Tenant::create([
            'company_name' => 'Demo ISP',
            'owner_email' => 'owner@example.com',
            'brand_color' => '#2563eb',
            'public_site_tagline' => 'Premium guest Wi-Fi.',
            'hero_image_path' => 'tenant-brand/1/hero.jpg',
            'flyer_image_path' => 'tenant-brand/1/flyer.jpg',
            'public_site_slides' => ['tenant-brand/1/slides/offer.jpg'],
        ]);

        $shop = Shop::create([
            'tenant_id' => $tenant->id,
            'name' => 'Demo Shop',
            'allow_test_access' => true,
            'flutterwave_client_id' => 'client-id',
            'flutterwave_client_secret' => 'client-secret',
        ]);

        Router::create([
            'shop_id' => $shop->id,
            'name' => 'Main Router',
            'nas_identifier' => 'demo-router',
            'wireguard_internal_ip' => '10.8.0.10',
            'shared_secret' => 'radius-secret',
        ]);

        Package::create([
            'shop_id' => $shop->id,
            'name' => 'One Hour Ultra',
            'price' => 500,
            'currency' => 'NGN',
            'limit_uptime_seconds' => 3600,
            'data_limit_bytes' => 5368709120,
            'speed_limit_profile' => '5M/5M',
            'fup_data_threshold_bytes' => 2147483648,
            'fup_speed_limit_profile' => '1M/1M',
            'is_active' => true,
        ]);

        $this->get('/hotspot/portal?mac=AA:BB:CC:DD:EE:FF&nasid=demo-router')
            ->assertOk()
            ->assertSee('Demo Shop')
            ->assertSee('Premium guest Wi-Fi.')
            ->assertSee('#2563eb')
            ->assertSee('/storage/tenant-brand/1/hero.jpg', false)
            ->assertSee('/storage/tenant-brand/1/flyer.jpg', false)
            ->assertSee('/storage/tenant-brand/1/slides/offer.jpg', false)
            ->assertSee('AA:BB:CC:DD:EE:FF')
            ->assertSee('One Hour Ultra')
            ->assertSee('NGN 500')
            ->assertSee('1 hour')
            ->assertSee('5 GB')
            ->assertSee('After 2 GB: 1M/1M')
            ->assertSee('Continue to payment')
            ->assertSee('Opening payment...')
            ->assertSee('Pay with')
            ->assertSee('Card')
            ->assertSee('Transfer')
            ->assertSee('Start test access')
            ->assertSee('Have a voucher?')
            ->assertSee('exclusive', false)
            ->assertSee('x-cloak', false)
            ->assertSee('grid-cols-3 gap-2', false);
    }

    public function test_portal_shows_a_call_to_get_a_voucher_link_when_tenant_has_a_contact_phone(): void
    {
        [$router, $package] = $this->routerWithPackage([
            'contact_phone' => '+2348000000000',
        ]);

        $this->get('/hotspot/portal?mac=AA:BB:CC:DD:EE:FF&nasid='.$router->nas_identifier)
            ->assertOk()
            ->assertSee('tel:+2348000000000', false)
            ->assertSee('sms:+2348000000000', false)
            ->assertSee('Reach us to get one');
    }

    public function test_portal_hides_the_call_to_get_a_voucher_link_when_tenant_has_no_contact_phone(): void
    {
        [$router, $package] = $this->routerWithPackage();

        $this->get('/hotspot/portal?mac=AA:BB:CC:DD:EE:FF&nasid='.$router->nas_identifier)
            ->assertOk()
            ->assertDontSee('to get one.');
    }

    /**
     * 2026-12-14, direct request: a super admin can switch off online
     * payments for a cash/voucher-only tenant. The customer-facing portal
     * still shows every package (so customers know what's on offer/priced)
     * and the voucher-redeem box, but the actual "pay now" mechanism is
     * replaced with a call/SMS/WhatsApp request-a-code prompt -- the
     * free-trial box and the debug test-access button are also hidden,
     * since both are "free access, no admin mediation" paths that would
     * otherwise undercut the point of forcing a call/WhatsApp request.
     */
    public function test_portal_shows_packages_and_voucher_box_but_no_pay_form_when_online_payments_disabled(): void
    {
        [$router, $package] = $this->routerWithPackage([
            'online_payments_enabled' => false,
            'contact_phone' => '+2348000000000',
        ]);
        $router->shop->update([
            'allow_test_access' => true,
            'trial_enabled' => true,
        ]);

        $this->get('/hotspot/portal?mac=AA:BB:CC:DD:EE:FF&nasid='.$router->nas_identifier)
            ->assertOk()
            ->assertSee('One Hour Ultra')
            ->assertSee('Have a voucher?')
            ->assertSee('Contact us to get a code for this package')
            ->assertSee('tel:+2348000000000', false)
            ->assertSee('sms:+2348000000000', false)
            ->assertDontSee(route('hotspot.pay'), false)
            ->assertDontSee('Start test access')
            ->assertDontSee('Free trial');
    }

    public function test_pay_is_blocked_when_online_payments_disabled(): void
    {
        [$router, $package] = $this->routerWithPackage([
            'online_payments_enabled' => false,
        ]);

        $this->post(route('hotspot.pay'), [
            'mac' => 'AA:BB:CC:DD:EE:FF',
            'nasid' => $router->nas_identifier,
            'package_id' => $package->id,
        ])->assertForbidden();

        $this->assertDatabaseMissing('payments', [
            'shop_id' => $router->shop_id,
            'package_id' => $package->id,
        ]);
    }

    public function test_grant_is_blocked_when_online_payments_disabled(): void
    {
        [$router, $package] = $this->routerWithPackage([
            'online_payments_enabled' => false,
        ]);
        $router->shop->update(['allow_test_access' => true]);

        $this->post('/hotspot/grant', [
            'mac' => 'AA:BB:CC:DD:EE:FF',
            'nasid' => $router->nas_identifier,
            'package_id' => $package->id,
        ])->assertForbidden();

        $this->assertDatabaseMissing('subscriptions', [
            'shop_id' => $router->shop_id,
            'mac_address' => 'AA:BB:CC:DD:EE:FF',
        ]);
    }

    public function test_start_trial_is_blocked_when_online_payments_disabled(): void
    {
        [$router, $package] = $this->routerWithPackage([
            'online_payments_enabled' => false,
        ]);
        $router->shop->update(['trial_enabled' => true]);

        $this->post('/hotspot/trial/start', [
            'mac' => 'AA:BB:CC:DD:EE:FF',
            'nasid' => $router->nas_identifier,
        ])->assertForbidden();

        $this->assertDatabaseMissing('subscriptions', [
            'shop_id' => $router->shop_id,
            'mac_address' => 'AA:BB:CC:DD:EE:FF',
        ]);
    }

    public function test_voucher_redemption_still_works_when_online_payments_disabled(): void
    {
        [$router, $package] = $this->routerWithPackage([
            'online_payments_enabled' => false,
        ]);
        // Voucher redemption separately requires a usable platform billing
        // subscription (BillingPlanLimits::tenantHasUsableBillingAccess()) --
        // unrelated to this feature's own online_payments_enabled flag, but
        // routerWithPackage()'s tenant has neither by default.
        $plan = BillingPlan::create([
            'name' => 'Growth',
            'slug' => 'growth-'.$router->shop->tenant_id,
            'monthly_price' => 10000,
            'currency' => 'NGN',
            'is_active' => true,
        ]);
        TenantBillingSubscription::create([
            'tenant_id' => $router->shop->tenant_id,
            'billing_plan_id' => $plan->id,
            'status' => 'active',
            'amount' => $plan->monthly_price,
            'currency' => $plan->currency,
            'current_period_starts_at' => now(),
            'current_period_ends_at' => now()->addMonth(),
        ]);
        $batch = VoucherBatch::create([
            'shop_id' => $router->shop_id,
            'package_id' => $package->id,
            'name' => 'Offline Batch',
            'quantity' => 1,
            'code_length' => 8,
            'status' => 'active',
        ]);
        $voucher = Voucher::create([
            'voucher_batch_id' => $batch->id,
            'shop_id' => $router->shop_id,
            'package_id' => $package->id,
            'code' => 'MMS-OFFLINE1',
            'status' => 'unused',
        ]);

        $this->post(route('hotspot.voucher.redeem'), [
            'mac' => 'AA:BB:CC:DD:EE:FF',
            'nasid' => $router->nas_identifier,
            'voucher_code' => 'mms-offline1',
            'link-login' => 'http://hotspot.local/login',
        ])
            ->assertOk()
            ->assertSee('Access provisioned');

        $voucher->refresh();
        $this->assertSame('used', $voucher->status);
    }

    /**
     * 2026-10-16, direct request: some tenants need to follow up with a
     * customer struggling to pay online, so the optional phone/email
     * fields dropped from the portal on 2026-09-25 come back here as a
     * per-shop opt-in (collect_customer_phone/collect_customer_email,
     * both off by default) -- never required either way, matching how
     * PortalController::pay()'s own validation has always treated both.
     */
    public function test_portal_shows_optional_phone_and_email_fields_when_the_shop_enables_them(): void
    {
        [$router, $package] = $this->routerWithPackage();
        $this->withConfiguredGateway($router->shop);
        $router->shop->update([
            'collect_customer_phone' => true,
            'collect_customer_email' => true,
        ]);

        $this->get('/hotspot/portal?mac=AA:BB:CC:DD:EE:FF&nasid='.$router->nas_identifier)
            ->assertOk()
            ->assertSee('Phone number (optional)')
            ->assertSee('Email (optional)')
            ->assertSee('name="phone"', false)
            ->assertSee('name="email"', false);
    }

    public function test_portal_hides_phone_and_email_fields_by_default(): void
    {
        [$router, $package] = $this->routerWithPackage();

        $this->get('/hotspot/portal?mac=AA:BB:CC:DD:EE:FF&nasid='.$router->nas_identifier)
            ->assertOk()
            ->assertDontSee('Phone number (optional)')
            ->assertDontSee('Email (optional)')
            ->assertDontSee('name="phone"', false)
            ->assertDontSee('name="email"', false);
    }

    public function test_portal_shows_only_the_one_field_the_shop_enabled(): void
    {
        [$router, $package] = $this->routerWithPackage();
        $this->withConfiguredGateway($router->shop);
        $router->shop->update(['collect_customer_phone' => true]);

        $this->get('/hotspot/portal?mac=AA:BB:CC:DD:EE:FF&nasid='.$router->nas_identifier)
            ->assertOk()
            ->assertSee('Phone number (optional)')
            ->assertDontSee('Email (optional)');
    }

    /**
     * 2026-10-22, direct request: "can i make phone number compulsory toogle
     * settings... some shops have lots of failed transactions and want to
     * follow up." A second, independent toggle (require_customer_phone) on
     * top of the opt-in-but-optional collect_customer_phone above -- blocks
     * checkout outright when phone is blank, enforced server-side in
     * PortalController::pay() (not just the form's own `required` attribute,
     * which a direct POST would skip).
     */
    public function test_portal_marks_phone_field_as_required_and_shows_it_without_optional_label(): void
    {
        [$router, $package] = $this->routerWithPackage();
        $this->withConfiguredGateway($router->shop);
        $router->shop->update([
            'collect_customer_phone' => true,
            'require_customer_phone' => true,
        ]);

        $this->get('/hotspot/portal?mac=AA:BB:CC:DD:EE:FF&nasid='.$router->nas_identifier)
            ->assertOk()
            ->assertSee('Phone number</label>', false)
            ->assertDontSee('Phone number (optional)');
    }

    public function test_checkout_fails_with_a_clear_error_when_phone_is_required_but_blank(): void
    {
        [$router, $package] = $this->routerWithPackage();
        $router->shop->update([
            'collect_customer_phone' => true,
            'require_customer_phone' => true,
        ]);

        $this->from('/hotspot/portal?mac=AA:BB:CC:DD:EE:FF&nasid='.$router->nas_identifier)
            ->post(route('hotspot.pay'), [
                'mac' => 'AA:BB:CC:DD:EE:FF',
                'nasid' => $router->nas_identifier,
                'package_id' => $package->id,
            ])
            ->assertRedirect()
            ->assertSessionHasErrors('phone');

        $this->assertDatabaseMissing('payments', [
            'shop_id' => $router->shop_id,
            'package_id' => $package->id,
        ]);
    }

    public function test_checkout_succeeds_when_required_phone_is_provided(): void
    {
        [$router, $package] = $this->routerWithPackage();
        $router->shop->update([
            'collect_customer_phone' => true,
            'require_customer_phone' => true,
        ]);

        $this->post(route('hotspot.pay'), [
            'mac' => 'AA:BB:CC:DD:EE:FF',
            'nasid' => $router->nas_identifier,
            'package_id' => $package->id,
            'phone' => '08000000000',
        ])->assertOk();

        $this->assertDatabaseHas('payments', [
            'shop_id' => $router->shop_id,
            'package_id' => $package->id,
        ]);
        $this->assertDatabaseHas('customers', [
            'shop_id' => $router->shop_id,
            'mac_address' => 'AA:BB:CC:DD:EE:FF',
            'phone' => '+2348000000000',
        ]);
    }

    /**
     * require_customer_phone should never block checkout on a field the
     * customer was never even shown -- self-healed server-side by
     * ShopManagementService::normalize() on every save, but the controller
     * guards against a drifted row too (e.g. one updated directly, as here).
     */
    public function test_requiring_phone_has_no_effect_when_the_field_is_not_collected(): void
    {
        [$router, $package] = $this->routerWithPackage();
        $router->shop->update([
            'collect_customer_phone' => false,
            'require_customer_phone' => true,
        ]);

        $this->post(route('hotspot.pay'), [
            'mac' => 'AA:BB:CC:DD:EE:FF',
            'nasid' => $router->nas_identifier,
            'package_id' => $package->id,
        ])->assertOk();

        $this->assertDatabaseHas('payments', [
            'shop_id' => $router->shop_id,
            'package_id' => $package->id,
        ]);
    }

    /**
     * 2026-09-27, direct follow-up: a tenant with several shops may staff
     * each one with a different attendant, so the "call to get a voucher"
     * number needs a per-shop override rather than always using the
     * tenant-wide contact_phone.
     */
    public function test_portal_prefers_the_shops_own_contact_phone_over_the_tenants(): void
    {
        [$router, $package] = $this->routerWithPackage([
            'contact_phone' => '+2348000000000',
        ]);
        $router->shop->update(['contact_phone' => '+2349000000001']);

        $this->get('/hotspot/portal?mac=AA:BB:CC:DD:EE:FF&nasid='.$router->nas_identifier)
            ->assertOk()
            ->assertSee('tel:+2349000000001', false)
            ->assertDontSee('+2348000000000');
    }

    public function test_portal_shows_the_shops_active_non_flutterwave_gateway_instead_of_opay_transfer_card(): void
    {
        $tenant = Tenant::create([
            'company_name' => 'Demo ISP',
            'owner_email' => 'owner@example.com',
            'payment_gateway_settings' => ['paystack' => ['secret_key' => 'sk_test_demo']],
        ]);

        $shop = Shop::create([
            'tenant_id' => $tenant->id,
            'name' => 'Demo Shop',
            'payment_gateway' => 'paystack',
        ]);

        Router::create([
            'shop_id' => $shop->id,
            'name' => 'Main Router',
            'nas_identifier' => 'demo-router',
            'wireguard_internal_ip' => '10.8.0.10',
            'shared_secret' => 'radius-secret',
        ]);

        Package::create([
            'shop_id' => $shop->id,
            'name' => 'One Hour Ultra',
            'price' => 500,
            'currency' => 'NGN',
            'limit_uptime_seconds' => 3600,
            'speed_limit_profile' => '5M/5M',
            'is_active' => true,
        ]);

        $this->get('/hotspot/portal?mac=AA:BB:CC:DD:EE:FF&nasid=demo-router')
            ->assertOk()
            ->assertSee('Pay with')
            ->assertSee('Paystack')
            ->assertDontSee('OPay')
            ->assertDontSee('Transfer')
            ->assertDontSee('name="payment_method" value="card"', false);
    }

    /**
     * Regression/feature test for a 2026-09-27 direct request: a POS
     * terminal whose package expired used to land on this exact same view,
     * showing the generic customer package-purchase portal (since it has no
     * hotspot Subscription for its MAC and the portal had no idea it was a
     * POS device at all) -- confusing, since POS renewal isn't done through
     * this page. A registered PosDevice on this MAC/shop should now render
     * the dedicated pos-status view instead.
     */
    public function test_portal_shows_pos_status_page_for_an_expired_pos_device(): void
    {
        [$router, $package] = $this->routerWithPackage();

        PosDevice::create([
            'shop_id' => $router->shop_id,
            'package_id' => $package->id,
            'device_name' => 'Front Till',
            'mac_address' => 'AA:BB:CC:DD:EE:FF',
            'starts_at' => now()->subDays(30),
            'expires_at' => now()->subDay(),
            'is_active' => true,
        ]);

        $this->get('/hotspot/portal?mac=AA:BB:CC:DD:EE:FF&nasid=demo-router')
            ->assertOk()
            ->assertSee('POS package expired')
            ->assertSee('Front Till')
            ->assertSee('AA:BB:CC:DD:EE:FF')
            ->assertSee('One Hour Ultra')
            ->assertDontSee('Continue to payment')
            ->assertDontSee('Pay with');
    }

    public function test_portal_shows_reconnecting_message_for_a_still_active_pos_device(): void
    {
        [$router, $package] = $this->routerWithPackage();

        PosDevice::create([
            'shop_id' => $router->shop_id,
            'package_id' => $package->id,
            'device_name' => 'Bar Till',
            'mac_address' => 'AA:BB:CC:DD:EE:FF',
            'starts_at' => now()->subDay(),
            'expires_at' => now()->addDays(30),
            'is_active' => true,
        ]);

        $this->get('/hotspot/portal?mac=AA:BB:CC:DD:EE:FF&nasid=demo-router')
            ->assertOk()
            ->assertSee('Reconnecting')
            ->assertSee('Bar Till')
            ->assertDontSee('POS package expired');
    }

    public function test_portal_still_shows_generic_portal_when_mac_is_not_a_pos_device(): void
    {
        [$router] = $this->routerWithPackage();
        $this->withConfiguredGateway($router->shop);

        $this->get('/hotspot/portal?mac=AA:BB:CC:DD:EE:FF&nasid=demo-router')
            ->assertOk()
            ->assertSee('Pay with')
            ->assertDontSee('POS package expired');
    }

    /**
     * Regression/feature test for a 2026-09-27 direct request (same day as
     * the POS status page above): a Staff/Management Wi-Fi trusted device
     * whose access expired used to land on the same generic customer
     * portal too, for the identical reason -- no hotspot Subscription, and
     * the portal had no idea TrustedWifiDevice existed. Deliberately scoped
     * to the registered-but-expired case only (per direct choice) -- an
     * *unregistered* device on Staff/Mgmt is indistinguishable from a new
     * hotspot customer with the information available here, so it's left
     * falling through to the generic portal unchanged.
     */
    public function test_portal_shows_staff_wifi_status_page_for_an_expired_trusted_device(): void
    {
        [$router] = $this->routerWithPackage();

        TrustedWifiDevice::create([
            'shop_id' => $router->shop_id,
            'network' => TrustedWifiDevice::NETWORK_STAFF,
            'device_name' => 'Manager Laptop',
            'mac_address' => 'AA:BB:CC:DD:EE:FF',
            'is_active' => true,
            'expires_at' => now()->subDay(),
        ]);

        $this->get('/hotspot/portal?mac=AA:BB:CC:DD:EE:FF&nasid=demo-router')
            ->assertOk()
            ->assertSee('Staff Wi-Fi access expired')
            ->assertSee('Manager Laptop')
            ->assertSee('AA:BB:CC:DD:EE:FF')
            ->assertDontSee('Continue to payment')
            ->assertDontSee('Pay with');
    }

    public function test_portal_shows_reconnecting_message_for_a_still_active_trusted_device(): void
    {
        [$router] = $this->routerWithPackage();

        TrustedWifiDevice::create([
            'shop_id' => $router->shop_id,
            'network' => TrustedWifiDevice::NETWORK_MGMT,
            'device_name' => 'Admin Phone',
            'mac_address' => 'AA:BB:CC:DD:EE:FF',
            'is_active' => true,
            'expires_at' => now()->addDays(30),
        ]);

        $this->get('/hotspot/portal?mac=AA:BB:CC:DD:EE:FF&nasid=demo-router')
            ->assertOk()
            ->assertSee('Reconnecting')
            ->assertSee('Admin Phone')
            ->assertSee('Management')
            ->assertDontSee('Wi-Fi access expired');
    }

    /**
     * Regression/feature test for a 2026-09-27 direct request ("that would
     * be better") to close the gap the two status pages above deliberately
     * left open: a request carrying &network=pos|staff|mgmt came through
     * that network's own MAC-auth hotspot login page (pushed by
     * RouterOsConnectionService::pushNetworkLoginPage() to mms-pos-profile/
     * mms-staff-profile/mms-mgmt-profile's own flash/pos|staff|mgmt
     * directory), so an unrecognized MAC on one of these networks is now
     * shown "not allowed on this network" instead of the customer portal --
     * unlike the legacy (no $network param) fallback chain, this is
     * definitive, since the network itself is known, not inferred.
     */
    public function test_portal_shows_not_allowed_for_an_unregistered_device_on_the_pos_network(): void
    {
        [$router] = $this->routerWithPackage();

        $this->get('/hotspot/portal?mac=AA:BB:CC:DD:EE:FF&nasid=demo-router&network=pos')
            ->assertOk()
            ->assertSee('Not allowed on this network')
            ->assertSee('not registered for POS access')
            ->assertDontSee('Pay with');
    }

    public function test_portal_shows_expired_pos_status_via_the_network_param_too(): void
    {
        [$router, $package] = $this->routerWithPackage();

        PosDevice::create([
            'shop_id' => $router->shop_id,
            'package_id' => $package->id,
            'device_name' => 'Front Till',
            'mac_address' => 'AA:BB:CC:DD:EE:FF',
            'starts_at' => now()->subDays(30),
            'expires_at' => now()->subDay(),
            'is_active' => true,
        ]);

        $this->get('/hotspot/portal?mac=AA:BB:CC:DD:EE:FF&nasid=demo-router&network=pos')
            ->assertOk()
            ->assertSee('POS package expired')
            ->assertSee('Front Till');
    }

    /**
     * Confirmed live 2026-12-31: a POS phone that joined before it was
     * registered stayed on this page until its hotspot host entry was
     * removed by hand. Landing here now asks the router to re-check it,
     * once a minute at most; an unregistered device never triggers it.
     */
    public function test_a_registered_pos_device_on_its_status_page_asks_the_router_to_recheck_it(): void
    {
        config(['hotspot.retry_mac_auth' => true]);
        Queue::fake();
        [$router, $package] = $this->routerWithPackage();

        PosDevice::create([
            'shop_id' => $router->shop_id,
            'package_id' => $package->id,
            'device_name' => 'Front Till',
            'mac_address' => 'AA:BB:CC:DD:EE:FF',
            'starts_at' => now()->subHour(),
            'expires_at' => now()->addDay(),
            'is_active' => true,
        ]);

        $this->get('/hotspot/portal?mac=AA:BB:CC:DD:EE:FF&nasid=demo-router&network=pos')
            ->assertOk()
            ->assertSee('connecting this device now');
        $this->get('/hotspot/portal?mac=AA:BB:CC:DD:EE:FF&nasid=demo-router&network=pos')->assertOk();

        Queue::assertPushed(
            RetryMacAuthOnShopRouters::class,
            fn ($job) => $job->shopId === $router->shop_id && $job->macAddress === 'AA:BB:CC:DD:EE:FF',
        );
        Queue::assertPushedTimes(RetryMacAuthOnShopRouters::class, 1);

        $this->get('/hotspot/portal?mac=11:22:33:44:55:66&nasid=demo-router&network=pos')->assertOk();
        Queue::assertPushedTimes(RetryMacAuthOnShopRouters::class, 1);
    }

    public function test_portal_shows_not_allowed_for_an_unregistered_device_on_the_staff_network(): void
    {
        [$router] = $this->routerWithPackage();

        $this->get('/hotspot/portal?mac=AA:BB:CC:DD:EE:FF&nasid=demo-router&network=staff')
            ->assertOk()
            ->assertSee('Not allowed on this network')
            ->assertSee('not registered for staff Wi-Fi access')
            ->assertSee('Staff')
            ->assertDontSee('Pay with');
    }

    public function test_portal_shows_not_allowed_for_an_unregistered_device_on_the_mgmt_network(): void
    {
        [$router] = $this->routerWithPackage();

        $this->get('/hotspot/portal?mac=AA:BB:CC:DD:EE:FF&nasid=demo-router&network=mgmt')
            ->assertOk()
            ->assertSee('Not allowed on this network')
            ->assertSee('not registered for management Wi-Fi access')
            ->assertSee('Management')
            ->assertDontSee('Pay with');
    }

    public function test_portal_hides_pppoe_only_packages(): void
    {
        $tenant = Tenant::create([
            'company_name' => 'Demo ISP',
            'owner_email' => 'owner@example.com',
        ]);
        $shop = Shop::create([
            'tenant_id' => $tenant->id,
            'name' => 'Demo Shop',
        ]);
        Router::create([
            'shop_id' => $shop->id,
            'name' => 'Main Router',
            'nas_identifier' => 'demo-router',
            'wireguard_internal_ip' => '10.8.0.10',
            'shared_secret' => 'radius-secret',
        ]);
        Package::create([
            'shop_id' => $shop->id,
            'name' => 'Home PPPoE 10M',
            'service_type' => 'pppoe',
            'price' => 12000,
            'currency' => 'NGN',
            'limit_uptime_seconds' => 2592000,
            'speed_limit_profile' => '10M/10M',
            'is_active' => true,
        ]);
        Package::create([
            'shop_id' => $shop->id,
            'name' => 'Shared Daily',
            'service_type' => 'both',
            'price' => 500,
            'currency' => 'NGN',
            'limit_uptime_seconds' => 86400,
            'speed_limit_profile' => '5M/5M',
            'is_active' => true,
        ]);

        $this->get('/hotspot/portal?mac=AA:BB:CC:DD:EE:FF&nasid=demo-router')
            ->assertOk()
            ->assertSee('Shared Daily')
            ->assertDontSee('Home PPPoE 10M');
    }

    public function test_portal_displays_helpful_page_for_unknown_router(): void
    {
        $this->get('/hotspot/portal?mac=AA:BB:CC:DD:EE:FF&nasid=missing-router')
            ->assertOk()
            ->assertSee('Router not registered')
            ->assertSee('missing-router')
            ->assertSee('AA:BB:CC:DD:EE:FF');
    }

    public function test_portal_displays_helpful_page_when_mikrotik_parameters_are_missing(): void
    {
        $this->get('/hotspot/portal')
            ->assertOk()
            ->assertSee('Redirect incomplete')
            ->assertSee('Device MAC')
            ->assertSee('Missing');
    }

    public function test_portal_auto_connects_device_with_active_subscription(): void
    {
        [$router, $package] = $this->routerWithPackage();

        Subscription::create([
            'shop_id' => $router->shop_id,
            'package_id' => $package->id,
            'mac_address' => 'AA:BB:CC:DD:EE:FF',
            'starts_at' => now()->subMinutes(5),
            'expires_at' => now()->addHour(),
            'is_throttled' => false,
        ]);

        $this->get('/hotspot/portal?mac=AA:BB:CC:DD:EE:FF&nasid='.$router->nas_identifier.'&link-login='.urlencode('http://10.5.50.1/login').'&link-orig='.urlencode('http://example.com'))
            ->assertOk()
            ->assertSee('Access provisioned')
            ->assertSee('Connecting this device...')
            ->assertSee('Connect now')
            ->assertSee('id="mikrotik-login"', false)
            ->assertSee('http://10.5.50.1/login', false)
            ->assertSee('document.getElementById', false)
            ->assertDontSee('Choose internet access');
    }

    /**
     * A GET request to link-login-only was tried instead of this POST form (to dodge a
     * suspected but never actually confirmed browser "insecure form" warning for HTTPS ->
     * HTTP form submissions), but live testing (Chrome DevTools) showed RouterOS just
     * serving the static login.html file again for that GET -- cache/expires headers, no
     * login processed -- confirming this RouterOS version does not treat a GET to
     * link-login-only as a login submission at all. Reverted back to a real POST form,
     * confirmed live 2026-09-22 to be what MikroTik's login-only method actually needs.
     */
    public function test_access_granted_posts_username_and_password_to_mikrotiks_login_endpoint(): void
    {
        [$router, $package] = $this->routerWithPackage();

        Subscription::create([
            'shop_id' => $router->shop_id,
            'package_id' => $package->id,
            'mac_address' => 'AA:BB:CC:DD:EE:FF',
            'starts_at' => now()->subMinutes(5),
            'expires_at' => now()->addHour(),
            'is_throttled' => false,
        ]);

        $response = $this->get('/hotspot/portal?mac=AA:BB:CC:DD:EE:FF&nasid='.$router->nas_identifier.'&link-login-only='.urlencode('http://10.5.50.1/login').'&link-orig='.urlencode('http://example.com'));

        $response
            ->assertOk()
            ->assertSee('<form', false)
            ->assertSee('method="POST"', false)
            ->assertSee('action="http://10.5.50.1/login"', false)
            ->assertSee('id="mikrotik-login"', false)
            ->assertSee('name="username" value="AA:BB:CC:DD:EE:FF"', false)
            ->assertSee('name="password" value="authenticated_device_pass"', false)
            ->assertSee('name="dst" value="http://example.com"', false)
            ->assertSee('.submit()', false)
            ->assertDontSee('View packages');
    }

    public function test_portal_prefers_mikrotik_login_only_url_for_auto_connect(): void
    {
        [$router, $package] = $this->routerWithPackage();

        Subscription::create([
            'shop_id' => $router->shop_id,
            'package_id' => $package->id,
            'mac_address' => 'AA:BB:CC:DD:EE:FF',
            'starts_at' => now()->subMinutes(5),
            'expires_at' => now()->addHour(),
            'is_throttled' => false,
        ]);

        $this->get('/hotspot/portal?mac=AA:BB:CC:DD:EE:FF&nasid='.$router->nas_identifier.'&link-login='.urlencode('http://10.5.50.1/login').'&link-login-only='.urlencode('http://10.5.50.1/login?dst=http%3A%2F%2Fneverssl.com').'&link-orig='.urlencode('http://neverssl.com'))
            ->assertOk()
            ->assertSee('Access provisioned')
            ->assertSee('http://10.5.50.1/login?dst=http%3A%2F%2Fneverssl.com', false)
            ->assertDontSee('action="http://10.5.50.1/login"', false);
    }

    public function test_portal_keeps_showing_plans_for_expired_subscription(): void
    {
        [$router, $package] = $this->routerWithPackage();

        Subscription::create([
            'shop_id' => $router->shop_id,
            'package_id' => $package->id,
            'mac_address' => 'AA:BB:CC:DD:EE:FF',
            'starts_at' => now()->subHours(2),
            'expires_at' => now()->subHour(),
            'is_throttled' => false,
        ]);

        $this->get('/hotspot/portal?mac=AA:BB:CC:DD:EE:FF&nasid='.$router->nas_identifier)
            ->assertOk()
            ->assertSee('Choose internet access')
            ->assertSee($package->name)
            ->assertDontSee('Access provisioned');
    }

    public function test_grant_creates_subscription_and_radius_access(): void
    {
        [$router, $package] = $this->routerWithPackage();
        $router->shop->update(['allow_test_access' => true]);

        $this->post('/hotspot/grant', [
            'mac' => 'AA:BB:CC:DD:EE:FF',
            'nasid' => $router->nas_identifier,
            'package_id' => $package->id,
            'link-login' => 'http://hotspot.local/login',
            'link-orig' => 'http://neverssl.com',
        ])
            ->assertOk()
            ->assertSee('Access provisioned')
            ->assertSee('Demo ISP')
            ->assertSee('#0f766e')
            ->assertSee('/storage/tenant-brand/demo/fallback-flyer.jpg', false)
            ->assertSee('AA:BB:CC:DD:EE:FF')
            ->assertSee('http://hotspot.local/login', false);

        $this->assertDatabaseHas('customers', [
            'shop_id' => $router->shop_id,
            'mac_address' => 'AA:BB:CC:DD:EE:FF',
        ]);
        $this->assertDatabaseHas('subscriptions', [
            'shop_id' => $router->shop_id,
            'package_id' => $package->id,
            'mac_address' => 'AA:BB:CC:DD:EE:FF',
        ]);
        $this->assertDatabaseHas('radcheck', [
            'username' => 'AA:BB:CC:DD:EE:FF',
            'attribute' => 'Cleartext-Password',
            'op' => ':=',
            'value' => 'authenticated_device_pass',
        ]);
        $this->assertDatabaseHas('radusergroup', [
            'username' => 'AA:BB:CC:DD:EE:FF',
            'groupname' => "tenant_{$router->shop->tenant_id}_shop_{$router->shop_id}_one_hour_ultra",
        ]);
    }

    /**
     * 2026-09-25, direct request: the free "Start test access" button was
     * shown unconditionally on every shop's portal with no way to turn it
     * off, granting full access with zero payment. Now off by default per
     * shop (allow_test_access), with the route itself rejecting a direct
     * POST -- not just the button hidden -- since hiding the button alone
     * wouldn't stop a request sent straight to the endpoint.
     */
    public function test_grant_is_blocked_when_shop_disallows_test_access(): void
    {
        [$router, $package] = $this->routerWithPackage();
        $this->assertFalse($router->shop->fresh()->allow_test_access);

        $this->post('/hotspot/grant', [
            'mac' => 'AA:BB:CC:DD:EE:FF',
            'nasid' => $router->nas_identifier,
            'package_id' => $package->id,
        ])->assertForbidden();

        $this->assertDatabaseMissing('subscriptions', [
            'shop_id' => $router->shop_id,
            'mac_address' => 'AA:BB:CC:DD:EE:FF',
        ]);
    }

    public function test_portal_hides_start_test_access_button_when_disabled(): void
    {
        [$router, $package] = $this->routerWithPackage();

        $this->get('/hotspot/portal?mac=AA:BB:CC:DD:EE:FF&nasid='.$router->nas_identifier)
            ->assertOk()
            ->assertDontSee('Start test access');
    }

    public function test_portal_shows_start_test_access_button_when_enabled(): void
    {
        [$router, $package] = $this->routerWithPackage();
        $router->shop->update(['allow_test_access' => true]);

        $this->get('/hotspot/portal?mac=AA:BB:CC:DD:EE:FF&nasid='.$router->nas_identifier)
            ->assertOk()
            ->assertSee('Start test access');
    }

    /**
     * Regression test for a 2026-09-25 live report: the checkout-unavailable
     * fallback page (resources/views/hotspot/checkout.blade.php, shown when
     * online checkout can't start) has its own separate "Start test access"
     * form that was missed when the portal's own button was first gated --
     * it was still showing unconditionally even for a shop with test access
     * turned off (the button itself would have hit PortalController::grant()'s
     * server-side guard and been rejected, but showing it at all was
     * confusing and inconsistent with the portal page).
     */
    public function test_checkout_unavailable_page_hides_start_test_access_button_when_disabled(): void
    {
        Http::fake();
        [$router, $package] = $this->routerWithPackage();
        $router->shop->update([
            'flutterwave_client_id' => 'tenant-client-id',
            'flutterwave_client_secret' => 'tenant-client-secret',
        ]);

        $this->post(route('hotspot.pay'), [
            'mac' => 'AA:BB:CC:DD:EE:FF',
            'nasid' => $router->nas_identifier,
            'package_id' => $package->id,
            'payment_method' => 'card',
        ])
            ->assertOk()
            ->assertSee('Card checkout needs the tenant gateway secret key')
            ->assertDontSee('Start test access');
    }

    /**
     * 2026-09-27, direct request: an admin-configured free trial, deliberately
     * separate from the per-package "Start test access" debugging button
     * (allow_test_access/grant()) covered above -- this is a customer-facing
     * promotion with its own duration, bandwidth throttle, and a daily
     * per-device use cap, independent of any package.
     */
    public function test_portal_hides_free_trial_when_disabled(): void
    {
        [$router, $package] = $this->routerWithPackage();

        $this->get('/hotspot/portal?mac=AA:BB:CC:DD:EE:FF&nasid='.$router->nas_identifier)
            ->assertOk()
            ->assertDontSee('Free trial');
    }

    public function test_portal_shows_free_trial_with_remaining_uses_when_enabled(): void
    {
        [$router, $package] = $this->routerWithPackage();
        $router->shop->update([
            'trial_enabled' => true,
            'trial_duration_minutes' => 20,
            'trial_max_uses_per_day' => 2,
            'trial_speed_limit_profile' => '2M/2M',
        ]);

        $this->get('/hotspot/portal?mac=AA:BB:CC:DD:EE:FF&nasid='.$router->nas_identifier)
            ->assertOk()
            ->assertSee('Free trial')
            ->assertSee('2 left today')
            ->assertSee('Start free trial')
            ->assertSee('20 minutes')
            ->assertSee('2M/2M');
    }

    public function test_start_trial_creates_subscription_and_radius_access_with_shop_settings(): void
    {
        [$router, $package] = $this->routerWithPackage();
        $router->shop->update([
            'trial_enabled' => true,
            'trial_duration_minutes' => 20,
            'trial_max_uses_per_day' => 1,
            'trial_speed_limit_profile' => '2M/2M',
        ]);

        $this->post('/hotspot/trial/start', [
            'mac' => 'AA:BB:CC:DD:EE:FF',
            'nasid' => $router->nas_identifier,
            'link-login' => 'http://hotspot.local/login',
            'link-orig' => 'http://neverssl.com',
        ])
            ->assertOk()
            ->assertSee('Access provisioned')
            ->assertSee('AA:BB:CC:DD:EE:FF');

        $this->assertDatabaseHas('subscriptions', [
            'shop_id' => $router->shop_id,
            'mac_address' => 'AA:BB:CC:DD:EE:FF',
        ]);
        $this->assertDatabaseHas('trial_redemptions', [
            'shop_id' => $router->shop_id,
            'mac_address' => 'AA:BB:CC:DD:EE:FF',
        ]);
        $this->assertDatabaseHas('radcheck', [
            'username' => 'AA:BB:CC:DD:EE:FF',
            'attribute' => 'Cleartext-Password',
        ]);

        $trialPackage = Package::where('shop_id', $router->shop_id)->where('name', 'Free Trial')->firstOrFail();
        $this->assertSame(20 * 60, $trialPackage->limit_uptime_seconds);
        $this->assertSame('2M/2M', $trialPackage->speed_limit_profile);
        $this->assertFalse($trialPackage->is_active);

        $this->assertDatabaseHas('radgroupreply', [
            'groupname' => $trialPackage->radius_group_name,
            'attribute' => 'Mikrotik-Rate-Limit',
            'value' => '2M/2M',
        ]);

        // The real package this shop already sells must be untouched by the
        // hidden trial package's own RADIUS group/provisioning.
        $this->assertDatabaseHas('packages', [
            'id' => $package->id,
            'name' => 'One Hour Ultra',
            'is_active' => true,
        ]);
    }

    /**
     * 2026-09-30, direct follow-up to the trial-browsing fix above: an
     * ordinary grant sends the post-login `dst` to wherever the customer was
     * originally headed (right for a real purchase), but for the trial that
     * whisked the browser straight off the package page the instant access
     * was granted. The "View packages" link below reuses the portal's own
     * return URL so a customer who navigates away can still find their way
     * back during the rest of the trial window.
     */
    public function test_start_trial_shows_a_view_packages_link_back_to_the_portal(): void
    {
        [$router, $package] = $this->routerWithPackage();
        $router->shop->update(['trial_enabled' => true]);

        $response = $this->post('/hotspot/trial/start', [
            'mac' => 'AA:BB:CC:DD:EE:FF',
            'nasid' => $router->nas_identifier,
            'link-login' => 'http://hotspot.local/login',
            'link-orig' => 'http://neverssl.com',
        ])->assertOk();

        $response->assertSee(config('app.url').'/hotspot/portal', false);
        $response->assertSee('View packages');
    }

    /**
     * 2026-10-02, direct live report: the hidden-iframe submission tried
     * 2026-09-30 showed "You're connected" (a fixed 2s timer, not a real
     * confirmation) while the device genuinely had no internet -- a
     * captive-portal mini-browser (iOS's CNA, Android's equivalent) is
     * known to silently refuse an iframe's mixed-content form POST (HTTPS
     * portal -> MikroTik's own plain-HTTP login endpoint) with no visible
     * error. Reverted to the exact same main-window POST the paid/voucher
     * flow already uses in production (proven to actually authenticate),
     * just pointed at the portal instead of the customer's original
     * destination, and with popup=true dropped (never confirmed as the
     * real cause of the original interception, only suspected -- removing
     * it is the smaller, safer change). No fake "connected" text: the
     * browser only reaches the portal once MikroTik has actually processed
     * the login and redirected it there.
     */
    public function test_start_trial_submits_login_in_the_main_window_without_popup(): void
    {
        [$router, $package] = $this->routerWithPackage();
        $router->shop->update(['trial_enabled' => true]);

        $response = $this->post('/hotspot/trial/start', [
            'mac' => 'AA:BB:CC:DD:EE:FF',
            'nasid' => $router->nas_identifier,
            'link-login-only' => 'http://10.5.50.1/login',
        ])->assertOk();

        $response
            ->assertSee('id="mikrotik-login"', false)
            ->assertSee('action="http://10.5.50.1/login"', false)
            ->assertSee('name="dst" value="'.config('app.url').'/hotspot/portal', false)
            ->assertDontSee('name="popup"', false)
            ->assertDontSee('<iframe', false)
            ->assertDontSee("You're connected");
    }

    /**
     * 2026-10-02, direct request: the dst/View-packages fallbacks above only
     * ever work while the OS's own captive-portal browser is still open --
     * both iOS and Android auto-close it the instant real internet is
     * confirmed, regardless of what's showing, which is standard behavior
     * no redirect can out-race. The trial grant now also shows a QR code
     * and a plain link (PortalController::connect(), MikroTikProvisioningService::connectUrl())
     * that works from the customer's *own* browser, any time during (or
     * after) the trial.
     */
    public function test_start_trial_access_granted_page_shows_a_connect_qr_and_link(): void
    {
        [$router, $package] = $this->routerWithPackage();
        $router->shop->update(['trial_enabled' => true]);

        $response = $this->post('/hotspot/trial/start', [
            'mac' => 'AA:BB:CC:DD:EE:FF',
            'nasid' => $router->nas_identifier,
        ])->assertOk();

        $connectUrl = config('app.url').'/hotspot/go/'.$router->fresh()->public_token;

        $response
            ->assertSee($connectUrl, false)
            ->assertSee('<svg', false)
            ->assertSee('Save this for later');
    }

    public function test_captive_portal_visit_sets_a_device_recognition_cookie(): void
    {
        [$router, $package] = $this->routerWithPackage();

        $response = $this->get('/hotspot/portal?mac=AA:BB:CC:DD:EE:FF&nasid='.$router->nas_identifier)
            ->assertOk();

        $cookie = $response->getCookie('hotspot_device');
        $this->assertNotNull($cookie);

        $payload = json_decode((string) $cookie->getValue(), true);
        $this->assertSame($router->shop_id, $payload['shop_id']);
        $this->assertSame('AA:BB:CC:DD:EE:FF', $payload['mac']);
    }

    /**
     * The actual payoff of the whole self-service link: once a device has
     * been through the normal captive-portal flow at least once (setting
     * the recognition cookie), visiting the QR/bookmark link later -- with
     * no mac/nasid query params at all, exactly how a customer's own
     * browser would reach it -- still shows their real packages/trial
     * status, reusing the same rendering show() uses.
     */
    public function test_connect_shows_the_portal_for_a_device_recognized_by_cookie(): void
    {
        [$router, $package] = $this->routerWithPackage();

        $portalVisit = $this->get('/hotspot/portal?mac=AA:BB:CC:DD:EE:FF&nasid='.$router->nas_identifier)
            ->assertOk();

        $rawCookie = $portalVisit->getCookie('hotspot_device')->getValue();

        $this->withCookie('hotspot_device', $rawCookie)
            ->get('/hotspot/go/'.$router->public_token)
            ->assertOk()
            ->assertSee('Choose internet access')
            ->assertSee($package->name);
    }

    /**
     * 2026-10-02, direct request: a customer who's already connected (the
     * common case reaching this via connect(), with nothing left to log
     * in to) should be able to use the same self-service link to check
     * their actual remaining time/data, not just see a static expiry date.
     */
    public function test_connect_shows_a_real_balance_for_an_active_subscription(): void
    {
        [$router, $package] = $this->routerWithPackage();
        $package->update(['data_limit_bytes' => 2 * 1073741824]); // 2 GB cap

        Subscription::create([
            'shop_id' => $router->shop_id,
            'package_id' => $package->id,
            'mac_address' => 'AA:BB:CC:DD:EE:FF',
            'starts_at' => now()->subMinutes(10),
            'expires_at' => now()->addMinutes(50),
            'is_throttled' => false,
        ]);

        DB::table('radacct')->insert([
            'acctsessionid' => 'balance-session-1',
            'acctuniqueid' => 'balance-unique-1',
            'username' => 'AA:BB:CC:DD:EE:FF',
            'nasipaddress' => $router->wireguard_internal_ip,
            'acctstarttime' => now()->subMinutes(9),
            'acctinputoctets' => 536870912, // 0.5 GB
            'acctoutputoctets' => 536870912, // 0.5 GB
        ]);

        $portalVisit = $this->get('/hotspot/portal?mac=AA:BB:CC:DD:EE:FF&nasid='.$router->nas_identifier)
            ->assertOk();

        $cookieValue = $portalVisit->getCookie('hotspot_device')->getValue();

        $this->withCookie('hotspot_device', $cookieValue)
            ->get('/hotspot/go/'.$router->public_token)
            ->assertOk()
            ->assertSee('Your balance')
            ->assertSee('1 GB') // 2 GB cap minus 1 GB used
            ->assertSee("You're already connected on this plan")
            ->assertDontSee('Reopen a website');
    }

    public function test_connect_shows_connect_first_when_device_is_not_recognized(): void
    {
        [$router, $package] = $this->routerWithPackage();

        $this->get('/hotspot/go/'.$router->public_token)
            ->assertOk()
            ->assertSee('Connect to Wi-Fi first');
    }

    public function test_connect_shows_connect_first_for_a_cookie_set_at_a_different_shop(): void
    {
        [$router, $package] = $this->routerWithPackage();

        $otherTenant = Tenant::create([
            'company_name' => 'Other ISP',
            'owner_email' => 'other-owner@example.com',
        ]);
        $otherShop = Shop::create(['tenant_id' => $otherTenant->id, 'name' => 'Other Shop']);
        $otherRouter = Router::create([
            'shop_id' => $otherShop->id,
            'name' => 'Other Router',
            'nas_identifier' => 'other-router',
            'wireguard_internal_ip' => '10.8.0.11',
            'shared_secret' => 'radius-secret-2',
        ]);

        $portalVisit = $this->get('/hotspot/portal?mac=AA:BB:CC:DD:EE:FF&nasid='.$otherRouter->nas_identifier)
            ->assertOk();

        $rawCookie = $portalVisit->getCookie('hotspot_device')->getValue();

        $this->withCookie('hotspot_device', $rawCookie)
            ->get('/hotspot/go/'.$router->public_token)
            ->assertOk()
            ->assertSee('Connect to Wi-Fi first');
    }

    public function test_connect_shows_unknown_router_for_an_invalid_token(): void
    {
        $this->get('/hotspot/go/not-a-real-token')
            ->assertOk()
            ->assertSee('Router not registered');
    }

    /**
     * 2026-10-09, direct request: purely a customer-experience
     * improvement so a customer whose phone presents a new (randomized)
     * MAC never has to contact support at all. The recognition cookie
     * (set on the earlier visit, under the OLD mac) survives the MAC
     * change since it lives in browser storage, not the Wi-Fi radio --
     * reused here to auto-heal the exact "paid but stuck on login" case.
     */
    public function test_auto_recover_mac_changes_moves_access_to_the_new_mac_when_enabled(): void
    {
        [$router, $package] = $this->routerWithPackage();
        $router->shop->update(['auto_recover_mac_changes' => true]);

        Subscription::create([
            'shop_id' => $router->shop_id,
            'package_id' => $package->id,
            'mac_address' => 'AA:BB:CC:DD:EE:01',
            'starts_at' => now()->subMinutes(5),
            'expires_at' => now()->addHour(),
            'is_throttled' => false,
        ]);

        $firstVisit = $this->get('/hotspot/portal?mac=AA:BB:CC:DD:EE:01&nasid='.$router->nas_identifier)
            ->assertOk();
        $rawCookie = $firstVisit->getCookie('hotspot_device')->getValue();

        $this->withCookie('hotspot_device', $rawCookie)
            ->get('/hotspot/portal?mac=AA:BB:CC:DD:EE:02&nasid='.$router->nas_identifier)
            ->assertOk()
            ->assertSee('Access provisioned');

        $this->assertDatabaseHas('subscriptions', [
            'shop_id' => $router->shop_id,
            'mac_address' => 'AA:BB:CC:DD:EE:02',
            'mac_recovered_from' => 'AA:BB:CC:DD:EE:01',
        ]);
        $this->assertDatabaseMissing('subscriptions', [
            'shop_id' => $router->shop_id,
            'mac_address' => 'AA:BB:CC:DD:EE:01',
        ]);
        $this->assertDatabaseHas('radcheck', ['username' => 'AA:BB:CC:DD:EE:02']);
        $this->assertDatabaseMissing('radcheck', ['username' => 'AA:BB:CC:DD:EE:01']);

        $this->assertNotNull(Subscription::where('mac_address', 'AA:BB:CC:DD:EE:02')->first()->mac_auto_recovered_at);
    }

    public function test_auto_recover_mac_changes_does_nothing_when_shop_has_not_enabled_it(): void
    {
        [$router, $package] = $this->routerWithPackage();
        $this->assertFalse($router->shop->fresh()->auto_recover_mac_changes);

        $subscription = Subscription::create([
            'shop_id' => $router->shop_id,
            'package_id' => $package->id,
            'mac_address' => 'AA:BB:CC:DD:EE:01',
            'starts_at' => now()->subMinutes(5),
            'expires_at' => now()->addHour(),
            'is_throttled' => false,
        ]);

        $firstVisit = $this->get('/hotspot/portal?mac=AA:BB:CC:DD:EE:01&nasid='.$router->nas_identifier)
            ->assertOk();
        $rawCookie = $firstVisit->getCookie('hotspot_device')->getValue();

        $this->withCookie('hotspot_device', $rawCookie)
            ->get('/hotspot/portal?mac=AA:BB:CC:DD:EE:02&nasid='.$router->nas_identifier)
            ->assertOk()
            ->assertSee('Choose internet access')
            ->assertDontSee('Access provisioned');

        // Compared against the fixture's own stored value rather than a
        // freshly recomputed now()->addHour() -- a few elapsed milliseconds
        // between fixture creation and this assertion can cross a second
        // boundary and make two independently-computed "now" values
        // genuinely differ, unrelated to whether recovery actually ran.
        $this->assertDatabaseHas('subscriptions', [
            'shop_id' => $router->shop_id,
            'mac_address' => 'AA:BB:CC:DD:EE:01',
            'expires_at' => $subscription->expires_at,
        ]);
    }

    public function test_auto_recover_mac_changes_does_not_clobber_a_devices_own_active_subscription(): void
    {
        [$router, $package] = $this->routerWithPackage();
        $router->shop->update(['auto_recover_mac_changes' => true]);

        Subscription::create([
            'shop_id' => $router->shop_id,
            'package_id' => $package->id,
            'mac_address' => 'AA:BB:CC:DD:EE:01',
            'starts_at' => now()->subMinutes(5),
            'expires_at' => now()->addHour(),
            'is_throttled' => false,
        ]);
        Subscription::create([
            'shop_id' => $router->shop_id,
            'package_id' => $package->id,
            'mac_address' => 'AA:BB:CC:DD:EE:02',
            'starts_at' => now()->subMinutes(5),
            'expires_at' => now()->addMinutes(30),
            'is_throttled' => false,
        ]);

        $firstVisit = $this->get('/hotspot/portal?mac=AA:BB:CC:DD:EE:01&nasid='.$router->nas_identifier)
            ->assertOk();
        $rawCookie = $firstVisit->getCookie('hotspot_device')->getValue();

        $this->withCookie('hotspot_device', $rawCookie)
            ->get('/hotspot/portal?mac=AA:BB:CC:DD:EE:02&nasid='.$router->nas_identifier)
            ->assertOk()
            ->assertSee('Access provisioned');

        // Both rows survive untouched -- the device's own active subscription
        // was never at risk of being overwritten by someone else's cookie.
        $this->assertDatabaseHas('subscriptions', [
            'shop_id' => $router->shop_id,
            'mac_address' => 'AA:BB:CC:DD:EE:01',
        ]);
        $this->assertDatabaseHas('subscriptions', [
            'shop_id' => $router->shop_id,
            'mac_address' => 'AA:BB:CC:DD:EE:02',
        ]);
    }

    public function test_auto_recover_mac_changes_does_nothing_when_previous_mac_has_no_active_subscription(): void
    {
        [$router, $package] = $this->routerWithPackage();
        $router->shop->update(['auto_recover_mac_changes' => true]);

        $firstVisit = $this->get('/hotspot/portal?mac=AA:BB:CC:DD:EE:01&nasid='.$router->nas_identifier)
            ->assertOk();
        $rawCookie = $firstVisit->getCookie('hotspot_device')->getValue();

        $this->withCookie('hotspot_device', $rawCookie)
            ->get('/hotspot/portal?mac=AA:BB:CC:DD:EE:02&nasid='.$router->nas_identifier)
            ->assertOk()
            ->assertSee('Choose internet access')
            ->assertDontSee('Access provisioned');

        $this->assertDatabaseMissing('subscriptions', ['shop_id' => $router->shop_id]);
    }

    public function test_start_trial_is_blocked_when_shop_disables_free_trial(): void
    {
        [$router, $package] = $this->routerWithPackage();
        $this->assertFalse($router->shop->fresh()->trial_enabled);

        $this->post('/hotspot/trial/start', [
            'mac' => 'AA:BB:CC:DD:EE:FF',
            'nasid' => $router->nas_identifier,
        ])->assertForbidden();

        $this->assertDatabaseMissing('subscriptions', [
            'shop_id' => $router->shop_id,
            'mac_address' => 'AA:BB:CC:DD:EE:FF',
        ]);
    }

    public function test_start_trial_enforces_daily_use_limit_per_device(): void
    {
        [$router, $package] = $this->routerWithPackage();
        $router->shop->update([
            'trial_enabled' => true,
            'trial_max_uses_per_day' => 1,
        ]);

        $this->post('/hotspot/trial/start', [
            'mac' => 'AA:BB:CC:DD:EE:FF',
            'nasid' => $router->nas_identifier,
        ])->assertOk();

        $this->assertSame(1, TrialRedemption::where('shop_id', $router->shop_id)->count());

        $this->post('/hotspot/trial/start', [
            'mac' => 'AA:BB:CC:DD:EE:FF',
            'nasid' => $router->nas_identifier,
        ])->assertSessionHasErrors('trial');

        // Still only one redemption logged -- the second attempt must not
        // have granted anything or logged a second use.
        $this->assertSame(1, TrialRedemption::where('shop_id', $router->shop_id)->count());
    }

    public function test_start_trial_allows_a_second_use_for_a_different_device_the_same_day(): void
    {
        [$router, $package] = $this->routerWithPackage();
        $router->shop->update([
            'trial_enabled' => true,
            'trial_max_uses_per_day' => 1,
        ]);

        $this->post('/hotspot/trial/start', [
            'mac' => 'AA:BB:CC:DD:EE:FF',
            'nasid' => $router->nas_identifier,
        ])->assertOk();

        $this->post('/hotspot/trial/start', [
            'mac' => 'AA:BB:CC:DD:EE:00',
            'nasid' => $router->nas_identifier,
        ])->assertOk();

        $this->assertDatabaseHas('subscriptions', ['mac_address' => 'AA:BB:CC:DD:EE:FF']);
        $this->assertDatabaseHas('subscriptions', ['mac_address' => 'AA:BB:CC:DD:EE:00']);
    }

    /**
     * 2026-09-30, direct report: once a free trial was granted, reloading the
     * portal (e.g. a re-triggered captive-portal check, or the customer
     * manually navigating back) showed the access-granted screen for the
     * entire trial window with no way back to the package grid -- the trial
     * is meant to let a customer browse and buy a real package *during* it.
     * A real (non-trial) subscription must still short-circuit to
     * access-granted, since there's nothing to upsell there.
     */
    public function test_portal_shows_packages_during_an_active_free_trial_instead_of_access_granted(): void
    {
        [$router, $package] = $this->routerWithPackage();
        $router->shop->update([
            'trial_enabled' => true,
            'trial_duration_minutes' => 20,
        ]);

        $this->post('/hotspot/trial/start', [
            'mac' => 'AA:BB:CC:DD:EE:FF',
            'nasid' => $router->nas_identifier,
        ])->assertOk();

        $this->get('/hotspot/portal?mac=AA:BB:CC:DD:EE:FF&nasid='.$router->nas_identifier)
            ->assertOk()
            ->assertSee('Choose internet access')
            ->assertSee($package->name)
            ->assertSee('Free trial active')
            ->assertDontSee('Access provisioned');
    }

    /**
     * The two features must coexist independently -- enabling one must never
     * imply or require the other.
     */
    public function test_free_trial_and_debug_test_access_coexist_independently(): void
    {
        [$router, $package] = $this->routerWithPackage();
        $router->shop->update([
            'allow_test_access' => true,
            'trial_enabled' => true,
        ]);

        $this->get('/hotspot/portal?mac=AA:BB:CC:DD:EE:FF&nasid='.$router->nas_identifier)
            ->assertOk()
            ->assertSee('Start test access')
            ->assertSee('Free trial')
            ->assertSee('Start free trial');

        // The debug button still needs an explicit package_id and grants that
        // package's own duration/bandwidth -- unaffected by the trial feature.
        $this->post('/hotspot/grant', [
            'mac' => 'AA:BB:CC:DD:EE:FF',
            'nasid' => $router->nas_identifier,
            'package_id' => $package->id,
        ])->assertOk();

        $this->assertDatabaseHas('subscriptions', [
            'mac_address' => 'AA:BB:CC:DD:EE:FF',
            'package_id' => $package->id,
        ]);
    }

    public function test_payment_step_creates_pending_payment_and_customer(): void
    {
        [$router, $package] = $this->routerWithPackage();
        $router->shop->update(['allow_test_access' => true]);

        $this->post(route('hotspot.pay'), [
            'mac' => 'AA:BB:CC:DD:EE:FF',
            'nasid' => $router->nas_identifier,
            'package_id' => $package->id,
            'email' => 'customer@example.com',
            'phone' => '08000000000',
            'link-login' => 'http://hotspot.local/login',
            'link-orig' => 'http://neverssl.com',
        ])
            ->assertOk()
            ->assertSee('Confirm internet access')
            ->assertSee('Demo ISP')
            ->assertSee('#0f766e')
            ->assertSee('/storage/tenant-brand/demo/fallback-hero.jpg', false)
            ->assertSee('One Hour Ultra')
            ->assertSee('NGN 500.00')
            ->assertSee('Start test access');

        $this->assertDatabaseHas('customers', [
            'shop_id' => $router->shop_id,
            'mac_address' => 'AA:BB:CC:DD:EE:FF',
            'email' => 'customer@example.com',
            'phone' => '+2348000000000',
        ]);
        $this->assertDatabaseHas('payments', [
            'shop_id' => $router->shop_id,
            'package_id' => $package->id,
            'amount' => 500,
            'gross_amount' => 500,
            'platform_fee_amount' => 0,
            'tenant_net_amount' => 500,
            'billing_model' => 'subscription',
            'currency' => 'NGN',
            'status' => 'pending',
            'provider' => 'flutterwave',
        ]);

        $this->assertNull(data_get(Payment::firstOrFail()->payload, 'payment_method'));
    }

    public function test_payment_step_captures_commission_snapshot_for_commission_tenant(): void
    {
        [$router, $package] = $this->routerWithPackage([
            'billing_model' => 'commission',
            'commission_rate' => 10,
        ]);

        $this->post(route('hotspot.pay'), [
            'mac' => 'AA:BB:CC:DD:EE:FF',
            'nasid' => $router->nas_identifier,
            'package_id' => $package->id,
            'email' => 'customer@example.com',
        ])
            ->assertOk();

        $this->assertDatabaseHas('payments', [
            'shop_id' => $router->shop_id,
            'package_id' => $package->id,
            'amount' => 500,
            'gross_amount' => 500,
            'platform_fee_amount' => 50,
            'tenant_net_amount' => 450,
            'commission_rate' => 10,
            'billing_model' => 'commission',
            'status' => 'pending',
        ]);
    }

    /**
     * 2026-11-09, direct request: the portal's own "Buy as a voucher code"
     * checkbox just needs to survive onto the Payment's payload --
     * everything else (not granting this device, creating the voucher
     * instead) is HotspotPaymentConfirmationService's job, covered by
     * test_voucher_purchase_payment_shows_the_code_instead_of_access_granted
     * above.
     */
    public function test_as_voucher_checkbox_is_saved_on_the_payment_payload(): void
    {
        [$router, $package] = $this->routerWithPackage();

        $this->post(route('hotspot.pay'), [
            'mac' => 'AA:BB:CC:DD:EE:FF',
            'nasid' => $router->nas_identifier,
            'package_id' => $package->id,
            'as_voucher' => '1',
        ])->assertOk();

        $this->assertDatabaseHas('payments', [
            'shop_id' => $router->shop_id,
            'package_id' => $package->id,
        ]);

        $payment = Payment::firstOrFail();
        $this->assertTrue((bool) data_get($payment->payload, 'as_voucher'));
    }

    public function test_as_voucher_defaults_to_false_when_not_checked(): void
    {
        [$router, $package] = $this->routerWithPackage();

        $this->post(route('hotspot.pay'), [
            'mac' => 'AA:BB:CC:DD:EE:FF',
            'nasid' => $router->nas_identifier,
            'package_id' => $package->id,
        ])->assertOk();

        $payment = Payment::firstOrFail();
        $this->assertFalse((bool) data_get($payment->payload, 'as_voucher'));
    }

    /**
     * 2026-11-09, direct request: the "Bank transfer fallback" settings
     * (PaymentSettingsCard::saveBankTransferFallback()) show under "Don't
     * have a code?" on the portal only once the toggle is on AND an
     * account number is actually saved -- an admin turning the toggle on
     * with nothing filled in yet shouldn't show a broken/empty affordance.
     */
    public function test_portal_shows_bank_transfer_fallback_when_enabled_and_filled_in(): void
    {
        [$router] = $this->routerWithPackage();
        $router->shop->update(['show_bank_transfer_fallback' => true]);
        $router->shop->tenant->update([
            'payment_gateway_settings' => [
                'manual_bank' => [
                    'bank_name' => 'GTBank',
                    'account_name' => 'Demo Shop',
                    'account_number' => '0123456789',
                    'instructions' => 'Message us your reference on WhatsApp.',
                ],
            ],
        ]);

        $this->get('/hotspot/portal?mac=AA:BB:CC:DD:EE:FF&nasid='.$router->nas_identifier)
            ->assertOk()
            ->assertSee('Prefer to pay by transfer?')
            ->assertSee('GTBank')
            ->assertSee('0123456789')
            ->assertSee('Message us your reference on WhatsApp.');
    }

    /**
     * "custom hotspot login screen, template builder... those with basic
     * plan would help us advertise the app at the footer" (2026-12-12) --
     * a shop with no platform billing plan at all is the default/most
     * common case and must always show the footer ad on the free
     * template, link included.
     */
    public function test_portal_shows_powered_by_footer_link_by_default(): void
    {
        [$router] = $this->routerWithPackage();

        $this->get('/hotspot/portal?mac=AA:BB:CC:DD:EE:FF&nasid='.$router->nas_identifier)
            ->assertOk()
            ->assertSee('Powered by', false)
            ->assertSee('href="'.route('home').'"', false);
    }

    private function subscribeTenantToAPremiumHotspotTemplatePlan(Tenant $tenant): void
    {
        $plan = BillingPlan::create([
            'name' => 'Premium Templates',
            'slug' => 'premium-templates-'.$tenant->id,
            'monthly_price' => 10000,
            'currency' => 'NGN',
            'supports_premium_hotspot_templates' => true,
            'supports_remove_powered_by' => true,
            'is_active' => true,
        ]);

        TenantBillingSubscription::create([
            'tenant_id' => $tenant->id,
            'billing_plan_id' => $plan->id,
            'status' => 'active',
            'amount' => $plan->monthly_price,
            'currency' => $plan->currency,
            'current_period_starts_at' => now(),
            'current_period_ends_at' => now()->addMonth(),
        ]);
    }

    public function test_portal_hides_powered_by_footer_only_for_a_premium_tenant_that_opted_out(): void
    {
        [$router] = $this->routerWithPackage();
        $this->subscribeTenantToAPremiumHotspotTemplatePlan($router->shop->tenant);
        $router->shop->update(['hide_powered_by' => true]);

        $this->get('/hotspot/portal?mac=AA:BB:CC:DD:EE:FF&nasid='.$router->nas_identifier)
            ->assertOk()
            ->assertDontSee('Powered by');
    }

    public function test_portal_ignores_hide_powered_by_for_a_non_premium_tenant(): void
    {
        [$router] = $this->routerWithPackage();
        // No billing plan at all -- the self-heal must hold even if the
        // column itself somehow still has `true` stored (e.g. the
        // tenant's plan lapsed/downgraded after they turned this on).
        $router->shop->update(['hide_powered_by' => true]);

        $this->get('/hotspot/portal?mac=AA:BB:CC:DD:EE:FF&nasid='.$router->nas_identifier)
            ->assertOk()
            ->assertSee('Powered by', false);
    }

    public function test_portal_renders_the_bright_minimal_template_for_a_premium_tenant(): void
    {
        [$router] = $this->routerWithPackage();
        $this->subscribeTenantToAPremiumHotspotTemplatePlan($router->shop->tenant);
        $router->shop->update(['hotspot_template' => 'bright_minimal']);

        $this->get('/hotspot/portal?mac=AA:BB:CC:DD:EE:FF&nasid='.$router->nas_identifier)
            ->assertOk()
            // A precise fingerprint, not a bare "bg-zinc-50" substring --
            // several unrelated, un-themed inner cards already use
            // bg-zinc-50 regardless of which outer theme is active, so
            // only the exact <body> class combination actually
            // discriminates between the two templates.
            ->assertSee('min-h-screen bg-zinc-50 text-zinc-900 antialiased', false)
            ->assertDontSee('min-h-screen bg-zinc-950 text-white antialiased', false);
    }

    /**
     * "more premium and executive templates" (2026-12-12, direct
     * follow-up) -- widened from 1 free + 1 premium to 2 free + 4
     * premium. A plain count check, not a render check (the render
     * checks below cover that).
     */
    public function test_hotspot_template_catalog_has_two_free_and_four_premium_templates(): void
    {
        $templates = collect(HotspotTemplateCatalog::all());

        $this->assertCount(2, $templates->where('is_premium', false));
        $this->assertCount(4, $templates->where('is_premium', true));
    }

    /**
     * Every free template must render with no billing plan at all -- the
     * default, most common case for a brand-new shop.
     */
    public function test_portal_renders_every_free_template_with_no_billing_plan_at_all(): void
    {
        $fingerprints = [
            'classic_dark' => 'min-h-screen bg-zinc-950 text-white antialiased',
            'midnight_blue' => 'min-h-screen bg-slate-950 text-white antialiased',
        ];

        foreach ($fingerprints as $key => $fingerprint) {
            [$router] = $this->routerWithPackageForKey($key);
            $router->shop->update(['hotspot_template' => $key]);

            $this->get('/hotspot/portal?mac=AA:BB:CC:DD:EE:FF&nasid='.$router->nas_identifier)
                ->assertOk()
                ->assertSee($fingerprint, false);
        }
    }

    /**
     * Every premium/executive template must render correctly for a
     * tenant genuinely entitled to it -- each with its own distinct
     * <body> class fingerprint, not just "not classic_dark".
     */
    public function test_portal_renders_every_premium_template_for_a_premium_tenant(): void
    {
        $fingerprints = [
            'bright_minimal' => 'min-h-screen bg-zinc-50 text-zinc-900 antialiased',
            'executive_slate' => 'min-h-screen bg-neutral-900 text-amber-50 antialiased',
            'emerald_luxe' => 'min-h-screen bg-emerald-950 text-white antialiased',
            'sunset_warm' => 'min-h-screen bg-orange-50 text-zinc-900 antialiased',
        ];

        foreach ($fingerprints as $key => $fingerprint) {
            [$router] = $this->routerWithPackageForKey($key);
            $this->subscribeTenantToAPremiumHotspotTemplatePlan($router->shop->tenant);
            $router->shop->update(['hotspot_template' => $key]);

            $this->get('/hotspot/portal?mac=AA:BB:CC:DD:EE:FF&nasid='.$router->nas_identifier)
                ->assertOk()
                ->assertSee($fingerprint, false);
        }
    }

    /**
     * A tenant's plan can lapse/downgrade after they picked a premium
     * template -- the portal must still render correctly for a real
     * customer, silently falling back to the free template rather than
     * ever failing the whole page.
     */
    public function test_portal_falls_back_to_classic_dark_when_a_premium_template_is_no_longer_entitled(): void
    {
        [$router] = $this->routerWithPackage();
        $router->shop->update(['hotspot_template' => 'bright_minimal']);

        $this->get('/hotspot/portal?mac=AA:BB:CC:DD:EE:FF&nasid='.$router->nas_identifier)
            ->assertOk()
            ->assertSee('min-h-screen bg-zinc-950 text-white antialiased', false)
            ->assertDontSee('min-h-screen bg-zinc-50 text-zinc-900 antialiased', false);
    }

    /**
     * "can we have preview of the template on mobile" (2026-12-12) --
     * covers HotspotTemplatePreviewController directly (a signed-URL-only
     * route, no admin auth guard). The mobile/API side (minting the
     * signed URL itself) is covered separately in MobileApiTest.
     */
    public function test_template_preview_renders_the_requested_template_with_sample_packages(): void
    {
        [$router] = $this->routerWithPackage();
        $shop = $router->shop;
        // No real packages created for this shop at all -- the preview
        // must still render something realistic, not an empty page.
        $shop->packages()->delete();

        $url = URL::signedRoute('hotspot-template-preview', [
            'shop' => $shop->id,
            'template' => 'executive_slate',
        ]);

        $this->get($url)
            ->assertOk()
            ->assertSee('min-h-screen bg-neutral-900 text-amber-50 antialiased', false)
            ->assertSee('Preview mode', false)
            ->assertSee('Daily 5GB');
    }

    public function test_template_preview_shows_a_shops_real_packages_when_any_exist(): void
    {
        [$router, $package] = $this->routerWithPackage();

        $url = URL::signedRoute('hotspot-template-preview', [
            'shop' => $router->shop->id,
            'template' => 'classic_dark',
        ]);

        $this->get($url)
            ->assertOk()
            ->assertSee($package->name)
            ->assertDontSee('Daily 5GB');
    }

    public function test_template_preview_rejects_a_tampered_url(): void
    {
        [$router] = $this->routerWithPackage();

        $url = URL::signedRoute('hotspot-template-preview', [
            'shop' => $router->shop->id,
            'template' => 'classic_dark',
        ]);

        $this->get($url.'&tampered=1')->assertForbidden();
    }

    /**
     * A locked (premium, not-yet-entitled) template still has to be
     * visible in a preview -- that's the whole point, a tenant deciding
     * whether to upgrade -- unlike the real portal, which silently falls
     * back instead.
     */
    public function test_template_preview_shows_a_locked_premium_template_without_falling_back(): void
    {
        [$router] = $this->routerWithPackage();

        $url = URL::signedRoute('hotspot-template-preview', [
            'shop' => $router->shop->id,
            'template' => 'sunset_warm',
        ]);

        $this->get($url)
            ->assertOk()
            ->assertSee('min-h-screen bg-orange-50 text-zinc-900 antialiased', false);
    }

    public function test_portal_hides_bank_transfer_fallback_when_disabled(): void
    {
        [$router] = $this->routerWithPackage();
        $router->shop->tenant->update([
            'payment_gateway_settings' => [
                'manual_bank' => [
                    'bank_name' => 'GTBank',
                    'account_number' => '0123456789',
                ],
            ],
        ]);

        $this->get('/hotspot/portal?mac=AA:BB:CC:DD:EE:FF&nasid='.$router->nas_identifier)
            ->assertOk()
            ->assertDontSee('Prefer to pay by transfer?');
    }

    public function test_portal_hides_bank_transfer_fallback_when_enabled_but_not_filled_in(): void
    {
        [$router] = $this->routerWithPackage();
        $router->shop->update(['show_bank_transfer_fallback' => true]);

        $this->get('/hotspot/portal?mac=AA:BB:CC:DD:EE:FF&nasid='.$router->nas_identifier)
            ->assertOk()
            ->assertDontSee('Prefer to pay by transfer?');
    }

    public function test_payment_step_redirects_to_flutterwave_when_configured(): void
    {
        $this->configureFlutterwave();
        config(['services.flutterwave.default_payment_method' => null]);
        Http::fake([
            'idp.flutterwave.com/*' => Http::response([
                'access_token' => 'FLW_V4_TOKEN',
                'expires_in' => 600,
            ]),
            'developersandbox-api.flutterwave.com/orchestration/direct-charges' => Http::response([
                'status' => 'success',
                'data' => [
                    'id' => 'chg_12345',
                    'reference' => 'pending',
                    'next_action' => [
                        'type' => 'redirect_url',
                        'redirect_url' => [
                            'url' => 'https://developer-sandbox-ui-sit.flutterwave.cloud/redirects/opay/demo',
                        ],
                    ],
                ],
            ]),
        ]);
        [$router, $package] = $this->routerWithPackage();
        $router->shop->update([
            'flutterwave_client_id' => 'tenant-client-id',
            'flutterwave_client_secret' => 'tenant-client-secret',
        ]);

        $this->post(route('hotspot.pay'), [
            'mac' => 'AA:BB:CC:DD:EE:FF',
            'nasid' => $router->nas_identifier,
            'package_id' => $package->id,
            'email' => 'customer@example.com',
        ])
            ->assertRedirect('https://developer-sandbox-ui-sit.flutterwave.cloud/redirects/opay/demo');

        $payment = Payment::firstOrFail();

        Http::assertSent(fn ($request) => str_contains($request->url(), '/orchestration/direct-charges')
            && $request->hasHeader('Authorization', 'Bearer FLW_V4_TOKEN')
            && $request->hasHeader('X-Trace-Id')
            && $request->hasHeader('X-Idempotency-Key')
            && $request['reference']
            && $request['amount'] === 500.0
            && $request['currency'] === 'NGN'
            && data_get($request->data(), 'payment_method.type') === 'opay'
            && data_get($request->data(), 'customer.address.postal_code') === '100001'
            && $request['meta']['credential_source'] === 'tenant'
            && $request['meta']['credential_label'] === 'Demo ISP / Demo Shop'
            && $request['meta']['tenant_name'] === 'Demo ISP'
            && $request['meta']['shop_name'] === 'Demo Shop'
            && $request['meta']['package_name'] === 'One Hour Ultra'
            && $request['meta']['device_mac'] === 'AA:BB:CC:DD:EE:FF'
            && $request['meta']['nas_identifier'] === $router->nas_identifier
            && $request['redirect_url'] === route('hotspot.payment.callback', ['tx_ref' => $payment->tx_ref]));

        $this->assertSame('tenant', data_get($payment->payload, 'flutterwave_account.source'));
    }

    /**
     * USSD was removed entirely 2026-09-25 -- confirmed live that Flutterwave's
     * v4 orchestration API rejects every bank code as "Invalid bank code",
     * including their own documented example value, meaning inline USSD via
     * this endpoint isn't actually functional for this account regardless of
     * payload shape. Kept as a validation-rejection test the same way `nqr`
     * already is, rather than silently accepting a method that's guaranteed
     * to fail checkout.
     */
    public function test_payment_step_rejects_ussd_method_value(): void
    {
        [$router, $package] = $this->routerWithPackage();

        $this->post(route('hotspot.pay'), [
            'mac' => 'AA:BB:CC:DD:EE:FF',
            'nasid' => $router->nas_identifier,
            'package_id' => $package->id,
            'email' => 'customer@example.com',
            'payment_method' => 'ussd',
        ])
            ->assertSessionHasErrors('payment_method');
    }

    public function test_payment_step_rejects_nqr_method_value(): void
    {
        [$router, $package] = $this->routerWithPackage();

        $this->post(route('hotspot.pay'), [
            'mac' => 'AA:BB:CC:DD:EE:FF',
            'nasid' => $router->nas_identifier,
            'package_id' => $package->id,
            'email' => 'customer@example.com',
            'payment_method' => 'nqr',
        ])
            ->assertSessionHasErrors('payment_method');
    }

    public function test_payment_step_rejects_legacy_bank_transfer_method_value(): void
    {
        [$router, $package] = $this->routerWithPackage();

        $this->post(route('hotspot.pay'), [
            'mac' => 'AA:BB:CC:DD:EE:FF',
            'nasid' => $router->nas_identifier,
            'package_id' => $package->id,
            'email' => 'customer@example.com',
            'payment_method' => 'banktransfer',
        ])
            ->assertSessionHasErrors('payment_method');
    }

    public function test_payment_step_creates_hosted_checkout_session_for_card(): void
    {
        Http::fake([
            'api.flutterwave.com/v3/payments' => Http::response([
                'status' => 'success',
                'data' => [
                    'amount' => 500,
                    'currency' => 'NGN',
                    'link' => 'https://checkout.flutterwave.com/v3/hosted/pay/flwlnk_12345',
                    'tx_ref' => 'pending',
                ],
            ]),
        ]);
        [$router, $package] = $this->routerWithPackage();
        $router->shop->update([
            'flutterwave_secret_key' => 'FLWSECK_TEST-tenant-secret-key',
        ]);

        $this->post(route('hotspot.pay'), [
            'mac' => 'AA:BB:CC:DD:EE:FF',
            'nasid' => $router->nas_identifier,
            'package_id' => $package->id,
            'email' => 'customer@example.com',
            'phone' => '08000000000',
            'payment_method' => 'card',
        ])
            ->assertRedirect('https://checkout.flutterwave.com/v3/hosted/pay/flwlnk_12345');

        $payment = Payment::firstOrFail();

        Http::assertSent(fn ($request) => str_contains($request->url(), '/v3/payments')
            && $request['tx_ref'] === $payment->tx_ref
            && $request['amount'] === 500.0
            && $request['currency'] === 'NGN'
            && $request['payment_options'] === 'card'
            && $request['customer']['email'] === 'customer@example.com'
            && $request['redirect_url'] === route('hotspot.payment.callback', ['tx_ref' => $payment->tx_ref]));
        Http::assertNotSent(fn ($request) => str_contains($request->url(), '/orchestration/direct-charges'));

        $this->assertSame('card', data_get($payment->payload, 'payment_method'));
        $this->assertNull($payment->provider_reference);
        $this->assertSame('standard_v3', data_get($payment->payload, 'flutterwave_checkout_version'));
        $this->assertSame('https://checkout.flutterwave.com/v3/hosted/pay/flwlnk_12345', data_get($payment->payload, 'checkout_url'));
    }

    public function test_card_checkout_requires_tenant_secret_key(): void
    {
        Http::fake();
        [$router, $package] = $this->routerWithPackage();
        $router->shop->update([
            'flutterwave_client_id' => 'tenant-client-id',
            'flutterwave_client_secret' => 'tenant-client-secret',
        ]);

        $this->post(route('hotspot.pay'), [
            'mac' => 'AA:BB:CC:DD:EE:FF',
            'nasid' => $router->nas_identifier,
            'package_id' => $package->id,
            'email' => 'customer@example.com',
            'phone' => '08000000000',
            'payment_method' => 'card',
        ])
            ->assertOk()
            ->assertSee('Card checkout needs the tenant gateway secret key');

        $payment = Payment::firstOrFail();

        $this->assertNull(data_get($payment->payload, 'checkout_url'));
        Http::assertNothingSent();
    }

    public function test_card_checkout_shows_helpful_message_for_invalid_secret_key(): void
    {
        Http::fake([
            'api.flutterwave.com/v3/payments' => Http::response([
                'status' => 'error',
                'message' => 'Invalid authorization key',
                'data' => null,
            ], 401),
        ]);
        [$router, $package] = $this->routerWithPackage();
        $router->shop->update([
            'flutterwave_secret_key' => 'wrong-secret',
        ]);

        $this->post(route('hotspot.pay'), [
            'mac' => 'AA:BB:CC:DD:EE:FF',
            'nasid' => $router->nas_identifier,
            'package_id' => $package->id,
            'email' => 'customer@example.com',
            'phone' => '08000000000',
            'payment_method' => 'card',
        ])
            ->assertOk()
            ->assertSee('The payment gateway rejected the saved card checkout secret key');
    }

    public function test_card_checkout_accepts_secret_key_pasted_with_bearer_prefix(): void
    {
        Http::fake([
            'api.flutterwave.com/v3/payments' => Http::response([
                'status' => 'success',
                'data' => [
                    'link' => 'https://checkout.flutterwave.com/v3/hosted/pay/flwlnk_12345',
                ],
            ]),
        ]);
        [$router, $package] = $this->routerWithPackage();
        $router->shop->update([
            'flutterwave_secret_key' => 'Bearer FLWSECK_TEST-tenant-secret-key',
        ]);

        $this->post(route('hotspot.pay'), [
            'mac' => 'AA:BB:CC:DD:EE:FF',
            'nasid' => $router->nas_identifier,
            'package_id' => $package->id,
            'email' => 'customer@example.com',
            'phone' => '08000000000',
            'payment_method' => 'card',
        ])
            ->assertRedirect('https://checkout.flutterwave.com/v3/hosted/pay/flwlnk_12345');

        Http::assertSent(fn ($request) => $request->hasHeader('Authorization', 'Bearer FLWSECK_TEST-tenant-secret-key'));
    }

    public function test_payment_step_creates_dynamic_virtual_account_for_bank_transfer(): void
    {
        $this->configureFlutterwave();
        Http::fake([
            'idp.flutterwave.com/*' => Http::response([
                'access_token' => 'FLW_V4_TOKEN',
                'expires_in' => 600,
            ]),
            'developersandbox-api.flutterwave.com/customers' => Http::response([
                'status' => 'success',
                'data' => [
                    'id' => 'cus_12345',
                ],
            ], 201),
            'developersandbox-api.flutterwave.com/virtual-accounts' => Http::response([
                'status' => 'success',
                'data' => [
                    'id' => 'van_12345',
                    'account_number' => '9059273981',
                    'account_bank_name' => 'Flutterwave MFB',
                    'account_type' => 'dynamic',
                    'account_expiration_datetime' => '2026-07-20T18:00:00.000Z',
                    'currency' => 'NGN',
                    'narration' => 'Demo Shop hotspot',
                ],
            ], 201),
        ]);
        [$router, $package] = $this->routerWithPackage();
        $router->shop->update([
            'flutterwave_client_id' => 'tenant-client-id',
            'flutterwave_client_secret' => 'tenant-client-secret',
        ]);

        $this->post(route('hotspot.pay'), [
            'mac' => 'AA:BB:CC:DD:EE:FF',
            'nasid' => $router->nas_identifier,
            'package_id' => $package->id,
            'email' => 'customer@example.com',
            'phone' => '08000000000',
            'payment_method' => 'bank_transfer',
        ])
            ->assertOk()
            ->assertSee('Pay by bank transfer')
            ->assertSee('Flutterwave MFB')
            ->assertSee('9059273981')
            ->assertSee('NGN 500.00')
            ->assertSee('I have paid');

        Http::assertSent(fn ($request) => str_contains($request->url(), '/customers')
            && data_get($request->data(), 'email') === 'customer@example.com');
        Http::assertSent(fn ($request) => str_contains($request->url(), '/virtual-accounts')
            && $request['reference']
            && $request['customer_id'] === 'cus_12345'
            && $request['amount'] === 500.0
            && $request['currency'] === 'NGN'
            && $request['account_type'] === 'dynamic');
        Http::assertNotSent(fn ($request) => str_contains($request->url(), '/orchestration/direct-charges'));

        $payment = Payment::firstOrFail();
        $this->assertSame('bank_transfer', data_get($payment->payload, 'payment_method'));
        $this->assertSame('van_12345', $payment->provider_reference);
        $this->assertSame('9059273981', data_get($payment->payload, 'virtual_account.account_number'));
    }

    public function test_bank_transfer_check_provisions_radius_access_when_charge_is_successful(): void
    {
        [$router, $package] = $this->routerWithPackage();
        $router->shop->update([
            'flutterwave_client_id' => 'tenant-client-id',
            'flutterwave_client_secret' => 'tenant-client-secret',
        ]);

        $payment = Payment::create([
            'shop_id' => $router->shop_id,
            'package_id' => $package->id,
            'provider' => 'flutterwave',
            'tx_ref' => 'HSF-20260720180000-TRANSFER',
            'provider_reference' => 'van_12345',
            'amount' => 500,
            'gross_amount' => 500,
            'platform_fee_amount' => 0,
            'tenant_net_amount' => 500,
            'currency' => 'NGN',
            'status' => 'pending',
            'payload' => [
                'mac' => 'AA:BB:CC:DD:EE:FF',
                'nasid' => $router->nas_identifier,
                'payment_method' => 'bank_transfer',
                'virtual_account' => [
                    'virtual_account_id' => 'van_12345',
                    'account_number' => '9059273981',
                    'bank_name' => 'Flutterwave MFB',
                ],
            ],
        ]);

        $this->configureFlutterwave();
        Http::fake(fn ($request) => match (true) {
            str_contains($request->url(), '/charges/chg_12345') => Http::response([
                'status' => 'success',
                'data' => [
                    'id' => 'chg_12345',
                    'status' => 'succeeded',
                    'reference' => $payment->tx_ref,
                    'amount' => 500,
                    'currency' => 'NGN',
                ],
            ]),
            str_contains($request->url(), '/charges') => Http::response([
                'status' => 'success',
                'data' => [
                    [
                        'id' => 'chg_12345',
                        'status' => 'succeeded',
                        'reference' => $payment->tx_ref,
                        'amount' => 500,
                        'currency' => 'NGN',
                    ],
                ],
            ]),
            default => Http::response(['access_token' => 'FLW_V4_TOKEN']),
        });

        $this->post(route('hotspot.payment.bank-transfer.check'), [
            'tx_ref' => $payment->tx_ref,
        ])
            ->assertOk()
            ->assertSee('Access provisioned');

        $this->assertDatabaseHas('payments', [
            'id' => $payment->id,
            'status' => 'successful',
            'provider_reference' => 'chg_12345',
        ]);
        $this->assertDatabaseHas('subscriptions', [
            'payment_id' => $payment->id,
            'mac_address' => 'AA:BB:CC:DD:EE:FF',
        ]);
        $this->assertDatabaseHas('radcheck', [
            'username' => 'AA:BB:CC:DD:EE:FF',
            'attribute' => 'Cleartext-Password',
        ]);
    }

    public function test_tenant_flutterwave_credentials_are_used_when_complete(): void
    {
        config([
            'services.flutterwave.auth_url' => 'https://idp.flutterwave.com/realms/flutterwave/protocol/openid-connect/token',
            'services.flutterwave.base_url' => 'https://developersandbox-api.flutterwave.com',
            'services.flutterwave.client_id' => 'platform-client-id',
            'services.flutterwave.client_secret' => 'platform-client-secret',
            'services.flutterwave.default_payment_method' => 'opay',
        ]);
        Http::fake([
            'idp.flutterwave.com/*' => Http::response([
                'access_token' => 'TENANT_TOKEN',
                'expires_in' => 600,
            ]),
            'developersandbox-api.flutterwave.com/orchestration/direct-charges' => Http::response([
                'status' => 'success',
                'data' => [
                    'id' => 'chg_tenant_123',
                    'next_action' => [
                        'redirect_url' => [
                            'url' => 'https://developer-sandbox-ui-sit.flutterwave.cloud/redirects/opay/tenant',
                        ],
                    ],
                ],
            ]),
        ]);
        [$router, $package] = $this->routerWithPackage();
        $router->shop->update([
            'flutterwave_client_id' => 'tenant-client-id',
            'flutterwave_client_secret' => 'tenant-client-secret',
        ]);

        $this->post(route('hotspot.pay'), [
            'mac' => 'AA:BB:CC:DD:EE:FF',
            'nasid' => $router->nas_identifier,
            'package_id' => $package->id,
            'email' => 'customer@example.com',
        ])
            ->assertRedirect('https://developer-sandbox-ui-sit.flutterwave.cloud/redirects/opay/tenant');

        Http::assertSent(fn ($request) => str_contains($request->url(), 'idp.flutterwave.com')
            && $request['client_id'] === 'tenant-client-id'
            && $request['client_secret'] === 'tenant-client-secret');
        Http::assertSent(fn ($request) => str_contains($request->url(), '/orchestration/direct-charges')
            && $request['meta']['credential_source'] === 'tenant'
            && $request['meta']['credential_label'] === 'Demo ISP / Demo Shop');

        $payment = Payment::firstOrFail();
        $this->assertSame('tenant', data_get($payment->payload, 'flutterwave_account.source'));
    }

    public function test_incomplete_tenant_flutterwave_credentials_do_not_use_platform_account_for_customer_payments(): void
    {
        $this->configureFlutterwave();
        Http::fake();
        [$router, $package] = $this->routerWithPackage();
        $router->shop->update([
            'flutterwave_client_id' => 'tenant-client-id-only',
        ]);

        $this->post(route('hotspot.pay'), [
            'mac' => 'AA:BB:CC:DD:EE:FF',
            'nasid' => $router->nas_identifier,
            'package_id' => $package->id,
            'email' => 'customer@example.com',
        ])
            ->assertOk()
            ->assertSee('no complete gateway client ID and client secret');

        Http::assertNothingSent();

        $payment = Payment::firstOrFail();
        $this->assertNull(data_get($payment->payload, 'flutterwave_account.source'));
    }

    public function test_configured_tenant_payment_shows_checkout_failure_reason_when_flutterwave_fails(): void
    {
        $this->configureFlutterwave();
        Http::fake([
            'idp.flutterwave.com/*' => Http::response([
                'access_token' => 'TENANT_TOKEN',
                'expires_in' => 600,
            ]),
            'developersandbox-api.flutterwave.com/orchestration/direct-charges' => Http::response([
                'message' => 'Invalid payment method',
            ], 422),
        ]);
        [$router, $package] = $this->routerWithPackage();
        $router->shop->update([
            'flutterwave_client_id' => 'tenant-client-id',
            'flutterwave_client_secret' => 'tenant-client-secret',
        ]);

        $this->post(route('hotspot.pay'), [
            'mac' => 'AA:BB:CC:DD:EE:FF',
            'nasid' => $router->nas_identifier,
            'package_id' => $package->id,
            'email' => 'customer@example.com',
        ])
            ->assertOk()
            ->assertSee('Gateway checkout could not start even though credentials were found')
            ->assertSee('Demo ISP / Demo Shop');

        $payment = Payment::firstOrFail();
        $this->assertNull(data_get($payment->payload, 'checkout_url'));
    }

    public function test_successful_flutterwave_callback_provisions_radius_access(): void
    {
        [$router, $package] = $this->routerWithPackage();

        $this->post(route('hotspot.pay'), [
            'mac' => 'AA:BB:CC:DD:EE:FF',
            'nasid' => $router->nas_identifier,
            'package_id' => $package->id,
            'email' => 'customer@example.com',
        ]);

        $payment = Payment::firstOrFail();
        $router->shop->update([
            'flutterwave_client_id' => 'tenant-client-id',
            'flutterwave_client_secret' => 'tenant-client-secret',
        ]);
        $this->configureFlutterwave();
        Http::fake([
            'idp.flutterwave.com/*' => Http::response([
                'access_token' => 'FLW_V4_TOKEN',
                'expires_in' => 600,
            ]),
            'developersandbox-api.flutterwave.com/orders/ord_12345' => Http::response([
                'status' => 'success',
                'data' => [
                    'id' => 'ord_12345',
                    'status' => 'succeeded',
                    'reference' => $payment->tx_ref,
                    'amount' => 500,
                    'currency' => 'NGN',
                ],
            ]),
        ]);

        $this->get(route('hotspot.payment.callback', [
            'status' => 'succeeded',
            'tx_ref' => $payment->tx_ref,
            'id' => 'ord_12345',
        ]))
            ->assertOk()
            ->assertSee('Access provisioned');

        $this->assertDatabaseHas('payments', [
            'id' => $payment->id,
            'status' => 'successful',
            'provider_reference' => 'ord_12345',
        ]);
        $this->assertDatabaseHas('subscriptions', [
            'payment_id' => $payment->id,
            'mac_address' => 'AA:BB:CC:DD:EE:FF',
        ]);
        $this->assertDatabaseHas('radcheck', [
            'username' => 'AA:BB:CC:DD:EE:FF',
            'attribute' => 'Cleartext-Password',
        ]);
    }

    public function test_wallet_mode_tenant_bears_commission_charges_package_price_and_nets_the_wallet(): void
    {
        [$router, $package] = $this->routerWithPackage([
            'wallet_enabled' => true,
            'billing_model' => 'commission',
            'commission_rate' => 10,
            'wallet_commission_bearer' => 'tenant',
        ]);

        $this->post(route('hotspot.pay'), [
            'mac' => 'AA:BB:CC:DD:EE:FF',
            'nasid' => $router->nas_identifier,
            'package_id' => $package->id,
            'email' => 'customer@example.com',
        ]);

        $payment = Payment::firstOrFail();
        $this->assertSame('flutterwave', $payment->provider);
        $this->assertEquals(500, $payment->amount);
        $this->assertEquals(500, $payment->gross_amount);
        $this->assertEquals(50, $payment->platform_fee_amount);
        $this->assertEquals(450, $payment->tenant_net_amount);

        // Deliberately no shop-level flutterwave_client_id/secret set here -- wallet
        // mode must resolve credentials from the platform's own settings, not the
        // tenant's (which don't exist for this shop at all).
        $this->configureFlutterwave();
        Http::fake([
            'idp.flutterwave.com/*' => Http::response([
                'access_token' => 'FLW_V4_TOKEN',
                'expires_in' => 600,
            ]),
            'developersandbox-api.flutterwave.com/orders/ord_wallet_1' => Http::response([
                'status' => 'success',
                'data' => [
                    'id' => 'ord_wallet_1',
                    'status' => 'succeeded',
                    'reference' => $payment->tx_ref,
                    'amount' => 500,
                    'currency' => 'NGN',
                ],
            ]),
        ]);

        $this->get(route('hotspot.payment.callback', [
            'status' => 'succeeded',
            'tx_ref' => $payment->tx_ref,
            'id' => 'ord_wallet_1',
        ]))
            ->assertOk()
            ->assertSee('Access provisioned');

        $this->assertDatabaseHas('payments', [
            'id' => $payment->id,
            'status' => 'successful',
        ]);

        $wallet = Wallet::where('tenant_id', $router->shop->tenant_id)->firstOrFail();
        $this->assertEquals(450, $wallet->balance);
        $this->assertSame(2, $wallet->transactions()->count());
        $this->assertDatabaseHas('wallet_transactions', [
            'wallet_id' => $wallet->id,
            'payment_id' => $payment->id,
            'type' => 'credit',
            'amount' => 500,
        ]);
        $this->assertDatabaseHas('wallet_transactions', [
            'wallet_id' => $wallet->id,
            'payment_id' => $payment->id,
            'type' => 'debit',
            'amount' => 50,
        ]);
    }

    /**
     * Card checkout used to be permanently unavailable for wallet-mode shops
     * -- no platform-level v3 Secret Key existed to fall back to at all, since
     * platform billing itself never had card support either (confirmed live
     * 2026-09-25: a wallet-enabled shop's card option surfaced a Flutterwave
     * hosted-checkout error, and the platform settings card that would
     * configure it didn't even show the field). Fixed by adding a v3 Secret
     * Key credential to platform payment settings and giving
     * FlutterwaveService::hostedCheckoutSecretKey()/hostedCheckoutCredentialSource()
     * a wallet-mode branch that reads it.
     */
    public function test_wallet_mode_card_checkout_uses_the_platform_secret_key(): void
    {
        [$router, $package] = $this->routerWithPackage(['wallet_enabled' => true]);
        PlatformSetting::query()->updateOrCreate(
            ['key' => 'payments.platform.gateway.flutterwave'],
            ['value' => ['secret_key' => Crypt::encryptString('FLWSECK_TEST-platform-secret')]]
        );
        Cache::flush();

        Http::fake([
            'api.flutterwave.com/v3/payments' => Http::response([
                'status' => 'success',
                'data' => [
                    'link' => 'https://checkout.flutterwave.com/v3/hosted/pay/flwlnk_wallet',
                    'tx_ref' => 'pending',
                ],
            ]),
        ]);

        $this->post(route('hotspot.pay'), [
            'mac' => 'AA:BB:CC:DD:EE:FF',
            'nasid' => $router->nas_identifier,
            'package_id' => $package->id,
            'payment_method' => 'card',
        ])
            ->assertRedirect('https://checkout.flutterwave.com/v3/hosted/pay/flwlnk_wallet');

        $payment = Payment::firstOrFail();

        Http::assertSent(fn ($request) => str_contains($request->url(), '/v3/payments')
            && $request->hasHeader('Authorization', 'Bearer FLWSECK_TEST-platform-secret')
            && $request['tx_ref'] === $payment->tx_ref);

        $this->assertSame('platform', data_get($payment->payload, 'flutterwave_account.source'));
    }

    /**
     * 2026-09-25, direct request: wallet mode used to be hardcoded to
     * Flutterwave regardless of the platform's own "Active gateway" choice
     * (Shop::paymentGateway() always returned FLUTTERWAVE for a wallet-enabled
     * tenant). Now it follows PlatformPaymentSettingsService::walletGateway(),
     * which mirrors the platform's active gateway as long as that gateway has
     * a real platform-credentialed adapter (Flutterwave/Stripe/Monnify).
     */
    public function test_wallet_mode_follows_the_platforms_active_gateway_to_monnify(): void
    {
        PlatformSetting::query()->updateOrCreate(
            ['key' => 'payments.platform.general'],
            ['value' => ['active_gateway' => 'monnify']]
        );
        PlatformSetting::query()->updateOrCreate(
            ['key' => 'payments.platform.gateway.monnify'],
            ['value' => [
                'public_key' => Crypt::encryptString('platform-monnify-api-key'),
                'secret_key' => Crypt::encryptString('platform-monnify-secret-key'),
                'contract_code' => Crypt::encryptString('platform-contract-code'),
            ]]
        );
        Cache::flush();

        [$router, $package] = $this->routerWithPackage([
            'wallet_enabled' => true,
            'billing_model' => 'commission',
            'commission_rate' => 10,
            'wallet_commission_bearer' => 'tenant',
        ]);

        Http::fake([
            'sandbox.monnify.com/api/v1/auth/login' => Http::response([
                'responseBody' => ['accessToken' => 'WALLET_MONNIFY_TOKEN'],
            ]),
            'sandbox.monnify.com/api/v1/merchant/transactions/init-transaction' => Http::response([
                'responseBody' => [
                    'transactionReference' => 'MNFY|wallet|123',
                    'checkoutUrl' => 'https://sandbox.monnify.com/checkout/wallet-hotspot',
                ],
            ]),
        ]);

        // Deliberately no shop-level Monnify gateway_settings saved -- wallet
        // mode must resolve credentials from the platform's own settings.
        $this->post(route('hotspot.pay'), [
            'mac' => 'AA:BB:CC:DD:EE:FF',
            'nasid' => $router->nas_identifier,
            'package_id' => $package->id,
            'email' => 'customer@example.com',
        ])
            ->assertRedirect('https://sandbox.monnify.com/checkout/wallet-hotspot');

        $payment = Payment::firstOrFail();
        $this->assertSame('monnify', $payment->provider);
        $this->assertSame('MNFY|wallet|123', $payment->provider_reference);
        $this->assertSame('platform', data_get($payment->payload, 'monnify_account.source'));

        Http::assertSent(fn ($request) => str_contains($request->url(), '/api/v1/merchant/transactions/init-transaction')
            && $request->hasHeader('Authorization', 'Bearer WALLET_MONNIFY_TOKEN')
            && $request['contractCode'] === 'platform-contract-code');
    }

    /**
     * 2026-11-07, live report: Monnify checkouts stayed "pending" with "No
     * reference" and nothing explained why. The gateway's error is now saved
     * on the payment so the Payments list can show it.
     */
    public function test_a_failed_monnify_checkout_records_the_gateway_error_on_the_payment(): void
    {
        PlatformSetting::query()->updateOrCreate(
            ['key' => 'payments.platform.general'],
            ['value' => ['active_gateway' => 'monnify']]
        );
        PlatformSetting::query()->updateOrCreate(
            ['key' => 'payments.platform.gateway.monnify'],
            ['value' => [
                'public_key' => Crypt::encryptString('platform-monnify-api-key'),
                'secret_key' => Crypt::encryptString('platform-monnify-secret-key'),
                'contract_code' => Crypt::encryptString('platform-contract-code'),
            ]]
        );
        Cache::flush();

        [$router, $package] = $this->routerWithPackage([
            'wallet_enabled' => true,
            'billing_model' => 'commission',
            'commission_rate' => 10,
            'wallet_commission_bearer' => 'tenant',
        ]);

        Http::fake([
            'sandbox.monnify.com/api/v1/auth/login' => Http::response(['responseBody' => ['accessToken' => 'WALLET_MONNIFY_TOKEN']]),
            'sandbox.monnify.com/api/v1/merchant/transactions/init-transaction' => Http::response([
                'requestSuccessful' => false,
                'responseMessage' => 'Invalid contract code',
            ], 400),
        ]);

        $this->post(route('hotspot.pay'), [
            'mac' => 'AA:BB:CC:DD:EE:FF',
            'nasid' => $router->nas_identifier,
            'package_id' => $package->id,
        ]);

        $payment = Payment::firstOrFail();
        $this->assertSame('pending', $payment->status);
        $this->assertNull($payment->provider_reference);
        $this->assertSame('Monnify: Invalid contract code', data_get($payment->payload, 'checkout_failure.message'));
    }

    /**
     * Regression coverage for the same live 2026-09-27 report the fallback
     * test below documents: PaymentGatewayCatalog::walletCapableGatewayKeys()
     * used to exclude Paystack, so setting the platform's "Active gateway" to
     * Paystack silently kept every wallet-enabled tenant's checkout on
     * Flutterwave instead. Mirrors
     * test_wallet_mode_follows_the_platforms_active_gateway_to_monnify()
     * exactly, just against Paystack's simpler bearer-token checkout shape.
     */
    public function test_wallet_mode_follows_the_platforms_active_gateway_to_paystack(): void
    {
        PlatformSetting::query()->updateOrCreate(
            ['key' => 'payments.platform.general'],
            ['value' => ['active_gateway' => 'paystack']]
        );
        PlatformSetting::query()->updateOrCreate(
            ['key' => 'payments.platform.gateway.paystack'],
            ['value' => [
                'public_key' => Crypt::encryptString('pk_test_platform'),
                'secret_key' => Crypt::encryptString('sk_test_platform'),
                'environment' => Crypt::encryptString('test'),
            ]]
        );
        Cache::flush();
        config(['services.paystack.base_url' => 'https://api.paystack.co']);

        [$router, $package] = $this->routerWithPackage([
            'wallet_enabled' => true,
            'billing_model' => 'commission',
            'commission_rate' => 10,
            'wallet_commission_bearer' => 'tenant',
        ]);

        Http::fake([
            'api.paystack.co/transaction/initialize' => fn ($request) => Http::response([
                'status' => true,
                'message' => 'Authorization URL created',
                'data' => [
                    'authorization_url' => 'https://checkout.paystack.com/pay/wallet-hotspot',
                    'access_code' => 'wallet-access-code',
                    'reference' => $request['reference'],
                ],
            ]),
        ]);

        // Deliberately no shop-level Paystack gateway_settings saved -- wallet
        // mode must resolve credentials from the platform's own settings.
        $this->post(route('hotspot.pay'), [
            'mac' => 'AA:BB:CC:DD:EE:FF',
            'nasid' => $router->nas_identifier,
            'package_id' => $package->id,
            'email' => 'customer@example.com',
        ])
            ->assertRedirect('https://checkout.paystack.com/pay/wallet-hotspot');

        $payment = Payment::firstOrFail();
        $this->assertSame('paystack', $payment->provider);

        Http::assertSent(fn ($request) => str_contains($request->url(), '/transaction/initialize')
            && $request->hasHeader('Authorization', 'Bearer sk_test_platform')
            && $request['reference'] === $payment->tx_ref);
    }

    /**
     * Regression coverage for a live 2026-09-27 report: setting the
     * platform's "Active gateway" to Paystack still silently used Flutterwave
     * for wallet-mode tenant checkout, because PaymentGatewayCatalog::
     * walletCapableGatewayKeys() had never been updated after the gateway
     * consolidation gave Paystack/Squad the same generic wallet-credential
     * support Flutterwave/Monnify/Stripe already had (via the shared
     * GatewayCredentialResolver). Every real online gateway is wallet-capable
     * now, so walletGateway()'s Flutterwave fallback is purely defensive --
     * exercised here with "manual_bank" specifically, since that's the one
     * value PlatformPaymentSettingsService::activeGateway() itself still
     * accepts as valid (it's a real onlineGateways() key) while genuinely
     * having no wallet-credential concept at all (there's no "platform-owned
     * bank account" a customer could transfer into).
     */
    public function test_wallet_mode_falls_back_to_flutterwave_when_active_gateway_has_no_wallet_support(): void
    {
        PlatformSetting::query()->updateOrCreate(
            ['key' => 'payments.platform.general'],
            ['value' => ['active_gateway' => 'manual_bank']]
        );
        Cache::flush();
        $this->configureFlutterwave();

        [$router, $package] = $this->routerWithPackage(['wallet_enabled' => true]);

        $this->post(route('hotspot.pay'), [
            'mac' => 'AA:BB:CC:DD:EE:FF',
            'nasid' => $router->nas_identifier,
            'package_id' => $package->id,
            'email' => 'customer@example.com',
        ]);

        $this->assertSame('flutterwave', Payment::firstOrFail()->provider);
    }

    public function test_wallet_mode_customer_bears_commission_charges_extra_and_credits_full_price(): void
    {
        [$router, $package] = $this->routerWithPackage([
            'wallet_enabled' => true,
            'billing_model' => 'commission',
            'commission_rate' => 10,
            'wallet_commission_bearer' => 'customer',
        ]);

        $this->post(route('hotspot.pay'), [
            'mac' => 'AA:BB:CC:DD:EE:FF',
            'nasid' => $router->nas_identifier,
            'package_id' => $package->id,
            'email' => 'customer@example.com',
        ]);

        $payment = Payment::firstOrFail();
        $this->assertEquals(550, $payment->amount);
        $this->assertEquals(550, $payment->gross_amount);
        $this->assertEquals(50, $payment->platform_fee_amount);
        $this->assertEquals(500, $payment->tenant_net_amount);

        $this->configureFlutterwave();
        Http::fake([
            'idp.flutterwave.com/*' => Http::response([
                'access_token' => 'FLW_V4_TOKEN',
                'expires_in' => 600,
            ]),
            'developersandbox-api.flutterwave.com/orders/ord_wallet_2' => Http::response([
                'status' => 'success',
                'data' => [
                    'id' => 'ord_wallet_2',
                    'status' => 'succeeded',
                    'reference' => $payment->tx_ref,
                    'amount' => 550,
                    'currency' => 'NGN',
                ],
            ]),
        ]);

        $this->get(route('hotspot.payment.callback', [
            'status' => 'succeeded',
            'tx_ref' => $payment->tx_ref,
            'id' => 'ord_wallet_2',
        ]))
            ->assertOk()
            ->assertSee('Access provisioned');

        $wallet = Wallet::where('tenant_id', $router->shop->tenant_id)->firstOrFail();
        $this->assertEquals(500, $wallet->balance);
        $this->assertSame(2, $wallet->transactions()->count());
        $this->assertDatabaseHas('wallet_transactions', [
            'wallet_id' => $wallet->id,
            'payment_id' => $payment->id,
            'type' => 'credit',
            'amount' => 550,
        ]);
        $this->assertDatabaseHas('wallet_transactions', [
            'wallet_id' => $wallet->id,
            'payment_id' => $payment->id,
            'type' => 'debit',
            'amount' => 50,
        ]);
    }

    public function test_successful_standard_card_callback_provisions_radius_access(): void
    {
        [$router, $package] = $this->routerWithPackage();

        $payment = Payment::create([
            'shop_id' => $router->shop_id,
            'package_id' => $package->id,
            'provider' => 'flutterwave',
            'tx_ref' => 'HSF-STANDARD-CARD',
            'amount' => 500,
            'gross_amount' => 500,
            'platform_fee_amount' => 0,
            'tenant_net_amount' => 500,
            'currency' => 'NGN',
            'status' => 'pending',
            'payload' => [
                'mac' => 'AA:BB:CC:DD:EE:FF',
                'nasid' => $router->nas_identifier,
                'payment_method' => 'card',
                'flutterwave_checkout_version' => 'standard_v3',
            ],
        ]);
        $router->shop->update([
            'flutterwave_secret_key' => 'FLWSECK_TEST-tenant-secret-key',
        ]);
        Http::fake([
            'api.flutterwave.com/v3/transactions/123456/verify' => Http::response([
                'status' => 'success',
                'data' => [
                    'id' => 123456,
                    'status' => 'successful',
                    'tx_ref' => $payment->tx_ref,
                    'amount' => 500,
                    'currency' => 'NGN',
                ],
            ]),
        ]);

        $this->get(route('hotspot.payment.callback', [
            'tx_ref' => $payment->tx_ref,
            'status' => 'successful',
            'transaction_id' => '123456',
        ]))
            ->assertOk()
            ->assertSee('Access provisioned');

        $this->assertDatabaseHas('payments', [
            'id' => $payment->id,
            'status' => 'successful',
            'provider_reference' => '123456',
        ]);
        $this->assertDatabaseHas('subscriptions', [
            'payment_id' => $payment->id,
            'mac_address' => 'AA:BB:CC:DD:EE:FF',
        ]);
    }

    public function test_flutterwave_callback_without_matching_payment_shows_lookup_message(): void
    {
        $this->get(route('hotspot.payment.callback', [
            'status' => 'succeeded',
            'id' => 'ord_missing_12345',
        ]))
            ->assertOk()
            ->assertSee('Payment lookup needed')
            ->assertSee('ord_missing_12345');
    }

    public function test_failed_payment_page_has_verify_and_whatsapp_support_actions(): void
    {
        [$router, $package] = $this->routerWithPackage();

        $payment = Payment::create([
            'shop_id' => $router->shop_id,
            'package_id' => $package->id,
            'provider' => 'flutterwave',
            'tx_ref' => 'HSF-FAILED-123',
            'provider_reference' => 'ord_failed_123',
            'amount' => 500,
            'gross_amount' => 500,
            'platform_fee_amount' => 0,
            'tenant_net_amount' => 500,
            'currency' => 'NGN',
            'status' => 'verification_failed',
            'payload' => [
                'mac' => 'AA:BB:CC:DD:EE:FF',
                'nasid' => $router->nas_identifier,
            ],
        ]);

        $this->get(route('hotspot.payment.callback', [
            'tx_ref' => $payment->tx_ref,
            'status' => 'failed',
            'id' => 'ord_failed_123',
        ]))
            ->assertOk()
            ->assertSee('Verify and connect')
            ->assertSee('Verifying payment...')
            ->assertSee('x-data="{ verifying: false }"', false)
            ->assertSee('Message support on WhatsApp')
            ->assertSee('2347063218823')
            ->assertSee($payment->tx_ref);
    }

    public function test_manual_payment_verification_provisions_radius_access(): void
    {
        [$router, $package] = $this->routerWithPackage();

        $payment = Payment::create([
            'shop_id' => $router->shop_id,
            'package_id' => $package->id,
            'provider' => 'flutterwave',
            'tx_ref' => 'HSF-MANUAL-VERIFY',
            'provider_reference' => 'ord_manual_123',
            'amount' => 500,
            'gross_amount' => 500,
            'platform_fee_amount' => 0,
            'tenant_net_amount' => 500,
            'currency' => 'NGN',
            'status' => 'pending',
            'payload' => [
                'mac' => 'AA:BB:CC:DD:EE:FF',
                'nasid' => $router->nas_identifier,
                'link_login' => 'http://10.5.50.1/login',
                'link_orig' => 'http://example.com',
            ],
        ]);
        $router->shop->update([
            'flutterwave_client_id' => 'tenant-client-id',
            'flutterwave_client_secret' => 'tenant-client-secret',
        ]);
        $this->configureFlutterwave();
        Http::fake([
            'idp.flutterwave.com/*' => Http::response([
                'access_token' => 'FLW_V4_TOKEN',
                'expires_in' => 600,
            ]),
            'developersandbox-api.flutterwave.com/orders/ord_manual_123' => Http::response([
                'status' => 'success',
                'data' => [
                    'id' => 'ord_manual_123',
                    'status' => 'succeeded',
                    'reference' => $payment->tx_ref,
                    'amount' => 500,
                    'currency' => 'NGN',
                ],
            ]),
        ]);

        $this->post(route('hotspot.payment.verify'), [
            'tx_ref' => $payment->tx_ref,
        ])
            ->assertOk()
            ->assertSee('Access provisioned')
            ->assertSee('Connecting this device...')
            ->assertSee('Connect now')
            ->assertSee('id="mikrotik-login"', false)
            ->assertSee('http://10.5.50.1/login', false)
            ->assertSee('document.getElementById', false);

        $this->assertDatabaseHas('payments', [
            'id' => $payment->id,
            'status' => 'successful',
            'provider_reference' => 'ord_manual_123',
        ]);
        $this->assertDatabaseHas('subscriptions', [
            'payment_id' => $payment->id,
            'mac_address' => 'AA:BB:CC:DD:EE:FF',
        ]);
    }

    /**
     * 2026-11-09, direct request: "buy for another device or another
     * person for later use" -- a payment flagged as_voucher at checkout
     * (PortalController::pay()) gets a voucher code instead of
     * provisioning access to the device that actually paid.
     */
    public function test_voucher_purchase_payment_shows_the_code_instead_of_access_granted(): void
    {
        [$router, $package] = $this->routerWithPackage();

        $payment = Payment::create([
            'shop_id' => $router->shop_id,
            'package_id' => $package->id,
            'provider' => 'flutterwave',
            'tx_ref' => 'HSF-VOUCHER-BUY',
            'provider_reference' => 'ord_voucher_buy_123',
            'amount' => 500,
            'gross_amount' => 500,
            'platform_fee_amount' => 0,
            'tenant_net_amount' => 500,
            'currency' => 'NGN',
            'status' => 'pending',
            'payload' => [
                'mac' => 'AA:BB:CC:DD:EE:FF',
                'nasid' => $router->nas_identifier,
                'as_voucher' => true,
                'link_login' => 'http://10.5.50.1/login',
                'link_orig' => 'http://example.com',
            ],
        ]);
        $router->shop->update([
            'flutterwave_client_id' => 'tenant-client-id',
            'flutterwave_client_secret' => 'tenant-client-secret',
        ]);
        $this->configureFlutterwave();
        Http::fake([
            'idp.flutterwave.com/*' => Http::response([
                'access_token' => 'FLW_V4_TOKEN',
                'expires_in' => 600,
            ]),
            'developersandbox-api.flutterwave.com/orders/ord_voucher_buy_123' => Http::response([
                'status' => 'success',
                'data' => [
                    'id' => 'ord_voucher_buy_123',
                    'status' => 'succeeded',
                    'reference' => $payment->tx_ref,
                    'amount' => 500,
                    'currency' => 'NGN',
                ],
            ]),
        ]);

        $response = $this->post(route('hotspot.payment.verify'), [
            'tx_ref' => $payment->tx_ref,
        ])
            ->assertOk()
            ->assertSee("Here's your voucher code.")
            ->assertSee('One Hour Ultra')
            ->assertDontSee('Access provisioned')
            ->assertDontSee('id="mikrotik-login"', false);

        $this->assertDatabaseHas('payments', [
            'id' => $payment->id,
            'status' => 'successful',
        ]);
        $this->assertDatabaseMissing('subscriptions', [
            'payment_id' => $payment->id,
        ]);

        $payment->refresh();
        $this->assertNotNull($payment->voucher_id);
        $this->assertSame('unused', $payment->voucher->status);
        $response->assertSee($payment->voucher->code);
    }

    public function test_successful_flutterwave_webhook_provisions_radius_access(): void
    {
        [$router, $package] = $this->routerWithPackage();

        $this->post(route('hotspot.pay'), [
            'mac' => 'AA:BB:CC:DD:EE:FF',
            'nasid' => $router->nas_identifier,
            'package_id' => $package->id,
            'email' => 'customer@example.com',
        ]);

        $payment = Payment::firstOrFail();
        $router->shop->update([
            'flutterwave_client_id' => 'tenant-client-id',
            'flutterwave_client_secret' => 'tenant-client-secret',
            'flutterwave_webhook_secret' => 'webhook-secret',
        ]);
        $this->configureFlutterwave();
        Http::fake([
            'idp.flutterwave.com/*' => Http::response([
                'access_token' => 'FLW_V4_TOKEN',
                'expires_in' => 600,
            ]),
            'developersandbox-api.flutterwave.com/orders/ord_12345' => Http::response([
                'status' => 'success',
                'data' => [
                    'id' => 'ord_12345',
                    'status' => 'succeeded',
                    'reference' => $payment->tx_ref,
                    'amount' => 500,
                    'currency' => 'NGN',
                ],
            ]),
        ]);

        $this->postJson(route('hotspot.payment.webhook'), [
            'data' => [
                'id' => 'ord_12345',
                'reference' => $payment->tx_ref,
                'status' => 'succeeded',
            ],
        ], [
            'verif-hash' => 'webhook-secret',
        ])
            ->assertOk()
            ->assertSee('ok');

        $this->assertDatabaseHas('payments', [
            'id' => $payment->id,
            'status' => 'successful',
        ]);
        $this->assertDatabaseHas('subscriptions', [
            'payment_id' => $payment->id,
            'mac_address' => 'AA:BB:CC:DD:EE:FF',
        ]);
    }

    public function test_flutterwave_webhook_dispatches_payment_verification_job(): void
    {
        Queue::fake();
        [$router, $package] = $this->routerWithPackage();

        $this->post(route('hotspot.pay'), [
            'mac' => 'AA:BB:CC:DD:EE:FF',
            'nasid' => $router->nas_identifier,
            'package_id' => $package->id,
            'email' => 'customer@example.com',
        ]);

        $payment = Payment::firstOrFail();
        $router->shop->update(['flutterwave_webhook_secret' => 'webhook-secret']);

        $this->postJson(route('hotspot.payment.webhook'), [
            'data' => [
                'id' => 'ord_12345',
                'reference' => $payment->tx_ref,
                'status' => 'succeeded',
            ],
        ], [
            'verif-hash' => 'webhook-secret',
        ])
            ->assertOk()
            ->assertSee('ok');

        Queue::assertPushed(VerifyHotspotPaymentWebhook::class);
        $this->assertDatabaseHas('payments', [
            'id' => $payment->id,
            'status' => 'pending',
        ]);
    }

    public function test_paystack_checkout_redirects_to_authorization_url(): void
    {
        config(['services.paystack.base_url' => 'https://api.paystack.co']);
        Http::fake([
            'api.paystack.co/transaction/initialize' => fn ($request) => Http::response([
                'status' => true,
                'message' => 'Authorization URL created',
                'data' => [
                    'authorization_url' => 'https://checkout.paystack.com/pay/demo-access-code',
                    'access_code' => 'demo-access-code',
                    'reference' => $request['reference'],
                ],
            ]),
        ]);

        [$router, $package] = $this->routerWithPackage([
            'payment_gateway_settings' => [
                'paystack' => [
                    'public_key' => 'pk_test_demo',
                    'secret_key' => 'sk_test_demo',
                ],
            ],
        ]);
        $router->shop->update(['payment_gateway' => 'paystack']);

        $this->post(route('hotspot.pay'), [
            'mac' => 'AA:BB:CC:DD:EE:FF',
            'nasid' => $router->nas_identifier,
            'package_id' => $package->id,
            'email' => 'customer@example.com',
            'phone' => '08000000000',
            'payment_method' => 'card',
        ])
            ->assertRedirect('https://checkout.paystack.com/pay/demo-access-code');

        $payment = Payment::firstOrFail();

        Http::assertSent(fn ($request) => str_contains($request->url(), '/transaction/initialize')
            && $request->hasHeader('Authorization', 'Bearer sk_test_demo')
            && $request['reference'] === $payment->tx_ref
            && $request['amount'] === 50000
            && $request['currency'] === 'NGN'
            && $request['email'] === 'customer@example.com'
            && $request['callback_url'] === route('hotspot.payment.callback')
            && $request['metadata']['tenant_name'] === 'Demo ISP'
            && $request['metadata']['shop_name'] === 'Demo Shop'
            && $request['metadata']['device_mac'] === 'AA:BB:CC:DD:EE:FF');

        $this->assertSame('paystack', $payment->provider);
        $this->assertSame($payment->tx_ref, $payment->provider_reference);
        $this->assertSame('https://checkout.paystack.com/pay/demo-access-code', data_get($payment->payload, 'checkout_url'));
    }

    public function test_paystack_manual_verification_provisions_radius_access(): void
    {
        config(['services.paystack.base_url' => 'https://api.paystack.co']);
        [$router, $package] = $this->routerWithPackage([
            'payment_gateway_settings' => [
                'paystack' => [
                    'public_key' => 'pk_test_demo',
                    'secret_key' => 'sk_test_demo',
                ],
            ],
        ]);

        $payment = Payment::create([
            'shop_id' => $router->shop_id,
            'package_id' => $package->id,
            'provider' => 'paystack',
            'tx_ref' => 'HSF-PAYSTACK-VERIFY',
            'provider_reference' => 'HSF-PAYSTACK-VERIFY',
            'amount' => 500,
            'gross_amount' => 500,
            'platform_fee_amount' => 0,
            'tenant_net_amount' => 500,
            'currency' => 'NGN',
            'status' => 'pending',
            'payload' => [
                'mac' => 'AA:BB:CC:DD:EE:FF',
                'nasid' => $router->nas_identifier,
                'link_login' => 'http://10.5.50.1/login',
                'link_orig' => 'http://example.com',
            ],
        ]);

        Http::fake([
            'api.paystack.co/transaction/verify/HSF-PAYSTACK-VERIFY' => Http::response([
                'status' => true,
                'message' => 'Verification successful',
                'data' => [
                    'id' => 123456789,
                    'status' => 'success',
                    'reference' => $payment->tx_ref,
                    'amount' => 50000,
                    'currency' => 'NGN',
                ],
            ]),
        ]);

        $this->post(route('hotspot.payment.verify'), [
            'tx_ref' => $payment->tx_ref,
        ])
            ->assertOk()
            ->assertSee('Access provisioned')
            ->assertSee('Connecting this device...');

        $this->assertDatabaseHas('payments', [
            'id' => $payment->id,
            'status' => 'successful',
            'provider_reference' => '123456789',
        ]);
        $this->assertDatabaseHas('subscriptions', [
            'payment_id' => $payment->id,
            'mac_address' => 'AA:BB:CC:DD:EE:FF',
        ]);
    }

    public function test_paystack_callback_uses_reference_and_provisions_access(): void
    {
        config(['services.paystack.base_url' => 'https://api.paystack.co']);
        [$router, $package] = $this->routerWithPackage([
            'payment_gateway_settings' => [
                'paystack' => [
                    'public_key' => 'pk_test_demo',
                    'secret_key' => 'sk_test_demo',
                ],
            ],
        ]);

        $payment = Payment::create([
            'shop_id' => $router->shop_id,
            'package_id' => $package->id,
            'provider' => 'paystack',
            'tx_ref' => 'HSF-PAYSTACK-CALLBACK',
            'provider_reference' => 'HSF-PAYSTACK-CALLBACK',
            'amount' => 500,
            'gross_amount' => 500,
            'platform_fee_amount' => 0,
            'tenant_net_amount' => 500,
            'currency' => 'NGN',
            'status' => 'pending',
            'payload' => [
                'mac' => 'AA:BB:CC:DD:EE:FF',
                'nasid' => $router->nas_identifier,
            ],
        ]);

        Http::fake([
            'api.paystack.co/transaction/verify/HSF-PAYSTACK-CALLBACK' => Http::response([
                'status' => true,
                'message' => 'Verification successful',
                'data' => [
                    'id' => 987654321,
                    'status' => 'success',
                    'reference' => $payment->tx_ref,
                    'amount' => 50000,
                    'currency' => 'NGN',
                ],
            ]),
        ]);

        $this->get(route('hotspot.payment.callback', [
            'reference' => $payment->tx_ref,
        ]))
            ->assertOk()
            ->assertSee('Access provisioned');

        $this->assertDatabaseHas('payments', [
            'id' => $payment->id,
            'status' => 'successful',
            'provider_reference' => '987654321',
        ]);
    }

    public function test_paystack_webhook_validates_signature_and_dispatches_verification(): void
    {
        Queue::fake();
        [$router, $package] = $this->routerWithPackage([
            'payment_gateway_settings' => [
                'paystack' => [
                    'public_key' => 'pk_test_demo',
                    'secret_key' => 'sk_test_demo',
                ],
            ],
        ]);

        Payment::create([
            'shop_id' => $router->shop_id,
            'package_id' => $package->id,
            'provider' => 'paystack',
            'tx_ref' => 'HSF-PAYSTACK-WEBHOOK',
            'provider_reference' => 'HSF-PAYSTACK-WEBHOOK',
            'amount' => 500,
            'gross_amount' => 500,
            'platform_fee_amount' => 0,
            'tenant_net_amount' => 500,
            'currency' => 'NGN',
            'status' => 'pending',
            'payload' => [
                'mac' => 'AA:BB:CC:DD:EE:FF',
                'nasid' => $router->nas_identifier,
            ],
        ]);
        $payload = [
            'event' => 'charge.success',
            'data' => [
                'id' => 123456789,
                'reference' => 'HSF-PAYSTACK-WEBHOOK',
                'status' => 'success',
            ],
        ];
        $rawPayload = json_encode($payload);

        $this->postJson(route('hotspot.payment.webhook'), $payload, [
            'x-paystack-signature' => hash_hmac('sha512', $rawPayload, 'sk_test_demo'),
        ])
            ->assertOk()
            ->assertSee('ok');

        Queue::assertPushed(VerifyHotspotPaymentWebhook::class);
    }

    public function test_checkout_stops_when_the_gateway_cannot_charge_in_the_tenants_currency(): void
    {
        Http::fake();
        [$router, $package] = $this->routerWithPackage([
            'currency' => 'USD',
            'payment_gateway_settings' => [
                'monnify' => ['public_key' => 'MK_TEST_DEMO', 'secret_key' => 'MSK_TEST_DEMO', 'contract_code' => '1234567890'],
            ],
        ]);
        $router->shop->update(['payment_gateway' => 'monnify']);
        $package->update(['currency' => 'USD']);

        $this->post(route('hotspot.pay'), [
            'mac' => 'AA:BB:CC:DD:EE:FF',
            'nasid' => $router->nas_identifier,
            'package_id' => $package->id,
            'payment_method' => 'card',
        ])
            ->assertOk()
            ->assertSee("Monnify can't take payments in USD", false);

        Http::assertNothingSent();
    }

    public function test_monnify_checkout_redirects_to_checkout_url(): void
    {
        config(['services.monnify.base_url' => 'https://sandbox.monnify.com']);
        Http::fake([
            'sandbox.monnify.com/api/v1/auth/login' => Http::response([
                'requestSuccessful' => true,
                'responseMessage' => 'success',
                'responseCode' => '0',
                'responseBody' => [
                    'accessToken' => 'MONNIFY_TOKEN',
                ],
            ]),
            'sandbox.monnify.com/api/v1/merchant/transactions/init-transaction' => Http::response([
                'requestSuccessful' => true,
                'responseMessage' => 'success',
                'responseCode' => '0',
                'responseBody' => [
                    'transactionReference' => 'MNFY|20260804180000|000001',
                    'paymentReference' => 'pending',
                    'checkoutUrl' => 'https://sandbox.sdk.monnify.com/checkout/MNFY-demo',
                ],
            ]),
        ]);

        [$router, $package] = $this->routerWithPackage([
            'payment_gateway_settings' => [
                'monnify' => [
                    'public_key' => 'MK_TEST_DEMO',
                    'secret_key' => 'MSK_TEST_DEMO',
                    'contract_code' => '1234567890',
                ],
            ],
        ]);
        $router->shop->update(['payment_gateway' => 'monnify']);

        $this->post(route('hotspot.pay'), [
            'mac' => 'AA:BB:CC:DD:EE:FF',
            'nasid' => $router->nas_identifier,
            'package_id' => $package->id,
            'email' => 'customer@example.com',
            'phone' => '08000000000',
            'payment_method' => 'card',
        ])
            ->assertRedirect('https://sandbox.sdk.monnify.com/checkout/MNFY-demo');

        $payment = Payment::firstOrFail();

        Http::assertSent(fn ($request) => str_contains($request->url(), '/api/v1/auth/login')
            && $request->hasHeader('Authorization', 'Basic '.base64_encode('MK_TEST_DEMO:MSK_TEST_DEMO')));
        Http::assertSent(fn ($request) => str_contains($request->url(), '/api/v1/merchant/transactions/init-transaction')
            && $request->hasHeader('Authorization', 'Bearer MONNIFY_TOKEN')
            && $request['paymentReference'] === $payment->tx_ref
            && $request['amount'] === 500.0
            && $request['currencyCode'] === 'NGN'
            && $request['contractCode'] === '1234567890'
            && $request['customerEmail'] === 'customer@example.com'
            && $request['redirectUrl'] === route('hotspot.payment.callback')
            && $request['metadata']['tenant_name'] === 'Demo ISP'
            && $request['metadata']['shop_name'] === 'Demo Shop'
            && $request['metadata']['device_mac'] === 'AA:BB:CC:DD:EE:FF');

        $this->assertSame('monnify', $payment->provider);
        $this->assertSame('MNFY|20260804180000|000001', $payment->provider_reference);
        $this->assertSame('https://sandbox.sdk.monnify.com/checkout/MNFY-demo', data_get($payment->payload, 'checkout_url'));
    }

    public function test_monnify_checkout_uses_the_live_base_url_when_shop_environment_is_live(): void
    {
        config([
            'services.monnify.base_url' => 'https://sandbox.monnify.com',
            'services.monnify.live_base_url' => 'https://api.monnify.com',
        ]);
        Http::fake([
            'api.monnify.com/api/v1/auth/login' => Http::response([
                'requestSuccessful' => true,
                'responseBody' => ['accessToken' => 'MONNIFY_LIVE_TOKEN'],
            ]),
            'api.monnify.com/api/v1/merchant/transactions/init-transaction' => Http::response([
                'requestSuccessful' => true,
                'responseBody' => [
                    'transactionReference' => 'MNFY|live|000001',
                    'checkoutUrl' => 'https://sdk.monnify.com/checkout/MNFY-live',
                ],
            ]),
        ]);

        [$router, $package] = $this->routerWithPackage([
            'payment_gateway_settings' => [
                'monnify' => [
                    'public_key' => 'MK_LIVE_DEMO',
                    'secret_key' => 'MSK_LIVE_DEMO',
                    'contract_code' => '1234567890',
                    'environment' => 'live',
                ],
            ],
        ]);
        $router->shop->update(['payment_gateway' => 'monnify']);

        $this->post(route('hotspot.pay'), [
            'mac' => 'AA:BB:CC:DD:EE:FF',
            'nasid' => $router->nas_identifier,
            'package_id' => $package->id,
            'email' => 'customer@example.com',
            'payment_method' => 'card',
        ])
            ->assertRedirect('https://sdk.monnify.com/checkout/MNFY-live');

        Http::assertSent(fn ($request) => str_contains($request->url(), 'api.monnify.com/api/v1/auth/login')
            && ! str_contains($request->url(), 'sandbox'));
    }

    public function test_monnify_manual_verification_provisions_radius_access(): void
    {
        config(['services.monnify.base_url' => 'https://sandbox.monnify.com']);
        [$router, $package] = $this->routerWithPackage([
            'payment_gateway_settings' => [
                'monnify' => [
                    'public_key' => 'MK_TEST_DEMO',
                    'secret_key' => 'MSK_TEST_DEMO',
                    'contract_code' => '1234567890',
                ],
            ],
        ]);

        $payment = Payment::create([
            'shop_id' => $router->shop_id,
            'package_id' => $package->id,
            'provider' => 'monnify',
            'tx_ref' => 'HSF-MONNIFY-VERIFY',
            'provider_reference' => 'MNFY|20260804180000|000002',
            'amount' => 500,
            'gross_amount' => 500,
            'platform_fee_amount' => 0,
            'tenant_net_amount' => 500,
            'currency' => 'NGN',
            'status' => 'pending',
            'payload' => [
                'mac' => 'AA:BB:CC:DD:EE:FF',
                'nasid' => $router->nas_identifier,
                'link_login' => 'http://10.5.50.1/login',
                'link_orig' => 'http://example.com',
            ],
        ]);

        Http::fake([
            'sandbox.monnify.com/api/v1/auth/login' => Http::response([
                'requestSuccessful' => true,
                'responseBody' => [
                    'accessToken' => 'MONNIFY_TOKEN',
                ],
            ]),
            'sandbox.monnify.com/api/v2/transactions/*' => Http::response([
                'requestSuccessful' => true,
                'responseMessage' => 'success',
                'responseCode' => '0',
                'responseBody' => [
                    'transactionReference' => 'MNFY|20260804180000|000002',
                    'paymentReference' => $payment->tx_ref,
                    'paymentStatus' => 'PAID',
                    'amountPaid' => '500.00',
                    'currency' => 'NGN',
                ],
            ]),
        ]);

        $this->post(route('hotspot.payment.verify'), [
            'tx_ref' => $payment->tx_ref,
        ])
            ->assertOk()
            ->assertSee('Access provisioned')
            ->assertSee('Connecting this device...');

        $this->assertDatabaseHas('payments', [
            'id' => $payment->id,
            'status' => 'successful',
            'provider_reference' => 'MNFY|20260804180000|000002',
        ]);
        $this->assertDatabaseHas('subscriptions', [
            'payment_id' => $payment->id,
            'mac_address' => 'AA:BB:CC:DD:EE:FF',
        ]);
    }

    public function test_monnify_callback_uses_payment_reference_and_provisions_access(): void
    {
        config(['services.monnify.base_url' => 'https://sandbox.monnify.com']);
        [$router, $package] = $this->routerWithPackage([
            'payment_gateway_settings' => [
                'monnify' => [
                    'public_key' => 'MK_TEST_DEMO',
                    'secret_key' => 'MSK_TEST_DEMO',
                    'contract_code' => '1234567890',
                ],
            ],
        ]);

        $payment = Payment::create([
            'shop_id' => $router->shop_id,
            'package_id' => $package->id,
            'provider' => 'monnify',
            'tx_ref' => 'HSF-MONNIFY-CALLBACK',
            'provider_reference' => 'MNFY|20260804180000|000003',
            'amount' => 500,
            'gross_amount' => 500,
            'platform_fee_amount' => 0,
            'tenant_net_amount' => 500,
            'currency' => 'NGN',
            'status' => 'pending',
            'payload' => [
                'mac' => 'AA:BB:CC:DD:EE:FF',
                'nasid' => $router->nas_identifier,
            ],
        ]);

        Http::fake([
            'sandbox.monnify.com/api/v1/auth/login' => Http::response([
                'requestSuccessful' => true,
                'responseBody' => [
                    'accessToken' => 'MONNIFY_TOKEN',
                ],
            ]),
            'sandbox.monnify.com/api/v2/merchant/transactions/query?paymentReference=HSF-MONNIFY-CALLBACK' => Http::response([
                'requestSuccessful' => true,
                'responseBody' => [
                    'transactionReference' => 'MNFY|20260804180000|000003',
                    'paymentReference' => $payment->tx_ref,
                    'paymentStatus' => 'PAID',
                    'amountPaid' => '500.00',
                    'currency' => 'NGN',
                ],
            ]),
        ]);

        $this->get(route('hotspot.payment.callback', [
            'paymentReference' => $payment->tx_ref,
        ]))
            ->assertOk()
            ->assertSee('Access provisioned');

        $this->assertDatabaseHas('payments', [
            'id' => $payment->id,
            'status' => 'successful',
        ]);
    }

    public function test_monnify_webhook_validates_signature_and_dispatches_verification(): void
    {
        Queue::fake();
        [$router, $package] = $this->routerWithPackage([
            'payment_gateway_settings' => [
                'monnify' => [
                    'public_key' => 'MK_TEST_DEMO',
                    'secret_key' => 'MSK_TEST_DEMO',
                    'contract_code' => '1234567890',
                ],
            ],
        ]);

        Payment::create([
            'shop_id' => $router->shop_id,
            'package_id' => $package->id,
            'provider' => 'monnify',
            'tx_ref' => 'HSF-MONNIFY-WEBHOOK',
            'provider_reference' => 'MNFY|20260804180000|000004',
            'amount' => 500,
            'gross_amount' => 500,
            'platform_fee_amount' => 0,
            'tenant_net_amount' => 500,
            'currency' => 'NGN',
            'status' => 'pending',
            'payload' => [
                'mac' => 'AA:BB:CC:DD:EE:FF',
                'nasid' => $router->nas_identifier,
            ],
        ]);
        $payload = [
            'eventType' => 'SUCCESSFUL_TRANSACTION',
            'eventData' => [
                'transactionReference' => 'MNFY|20260804180000|000004',
                'paymentReference' => 'HSF-MONNIFY-WEBHOOK',
                'paymentStatus' => 'PAID',
            ],
        ];
        $rawPayload = json_encode($payload);

        $this->postJson(route('hotspot.payment.webhook'), $payload, [
            'monnify-signature' => hash('sha512', 'MSK_TEST_DEMO'.$rawPayload),
        ])
            ->assertOk()
            ->assertSee('ok');

        Queue::assertPushed(VerifyHotspotPaymentWebhook::class);
    }

    public function test_squad_checkout_redirects_to_checkout_url(): void
    {
        config(['services.squad.base_url' => 'https://sandbox-api-d.squadco.com']);
        Http::fake([
            'sandbox-api-d.squadco.com/transaction/initiate' => fn ($request) => Http::response([
                'status' => 200,
                'success' => true,
                'message' => 'Success',
                'data' => [
                    'transaction_amount' => $request['amount'],
                    'transaction_ref' => $request['transaction_ref'],
                    'checkout_url' => 'https://sandbox-pay.squadco.com/demo-checkout',
                ],
            ]),
        ]);

        [$router, $package] = $this->routerWithPackage([
            'payment_gateway_settings' => [
                'squad' => [
                    'public_key' => 'sandbox_pk_demo',
                    'secret_key' => 'sandbox_sk_demo',
                ],
            ],
        ]);
        $router->shop->update(['payment_gateway' => 'squad']);

        $this->post(route('hotspot.pay'), [
            'mac' => 'AA:BB:CC:DD:EE:FF',
            'nasid' => $router->nas_identifier,
            'package_id' => $package->id,
            'email' => 'customer@example.com',
            'phone' => '08000000000',
            'payment_method' => 'card',
        ])
            ->assertRedirect('https://sandbox-pay.squadco.com/demo-checkout');

        $payment = Payment::firstOrFail();

        Http::assertSent(fn ($request) => str_contains($request->url(), '/transaction/initiate')
            && $request->hasHeader('Authorization', 'Bearer sandbox_sk_demo')
            && $request['transaction_ref'] === $payment->tx_ref
            && $request['amount'] === 50000
            && $request['currency'] === 'NGN'
            && $request['email'] === 'customer@example.com'
            && $request['callback_url'] === route('hotspot.payment.callback', ['transaction_ref' => $payment->tx_ref])
            && $request['initiate_type'] === 'inline'
            && $request['payment_channels'] === ['card', 'bank', 'ussd', 'transfer']
            && $request['metadata']['tenant_name'] === 'Demo ISP'
            && $request['metadata']['shop_name'] === 'Demo Shop'
            && $request['metadata']['device_mac'] === 'AA:BB:CC:DD:EE:FF');

        $this->assertSame('squad', $payment->provider);
        $this->assertSame($payment->tx_ref, $payment->provider_reference);
        $this->assertSame('https://sandbox-pay.squadco.com/demo-checkout', data_get($payment->payload, 'checkout_url'));
    }

    public function test_squad_checkout_uses_the_live_base_url_when_shop_environment_is_live(): void
    {
        config([
            'services.squad.base_url' => 'https://sandbox-api-d.squadco.com',
            'services.squad.live_base_url' => 'https://api-d.squadco.com',
        ]);
        Http::fake([
            'api-d.squadco.com/transaction/initiate' => fn ($request) => Http::response([
                'status' => 200,
                'success' => true,
                'data' => ['checkout_url' => 'https://pay.squadco.com/live-checkout'],
            ]),
        ]);

        [$router, $package] = $this->routerWithPackage([
            'payment_gateway_settings' => [
                'squad' => [
                    'public_key' => 'live_pk_demo',
                    'secret_key' => 'live_sk_demo',
                    'environment' => 'live',
                ],
            ],
        ]);
        $router->shop->update(['payment_gateway' => 'squad']);

        $this->post(route('hotspot.pay'), [
            'mac' => 'AA:BB:CC:DD:EE:FF',
            'nasid' => $router->nas_identifier,
            'package_id' => $package->id,
            'email' => 'customer@example.com',
            'payment_method' => 'card',
        ])
            ->assertRedirect('https://pay.squadco.com/live-checkout');

        Http::assertSent(fn ($request) => str_contains($request->url(), 'api-d.squadco.com/transaction/initiate')
            && ! str_contains($request->url(), 'sandbox'));
    }

    public function test_squad_manual_verification_provisions_radius_access(): void
    {
        config(['services.squad.base_url' => 'https://sandbox-api-d.squadco.com']);
        [$router, $package] = $this->routerWithPackage([
            'payment_gateway_settings' => [
                'squad' => [
                    'public_key' => 'sandbox_pk_demo',
                    'secret_key' => 'sandbox_sk_demo',
                ],
            ],
        ]);

        $payment = Payment::create([
            'shop_id' => $router->shop_id,
            'package_id' => $package->id,
            'provider' => 'squad',
            'tx_ref' => 'HSF-SQUAD-VERIFY',
            'provider_reference' => 'HSF-SQUAD-VERIFY',
            'amount' => 500,
            'gross_amount' => 500,
            'platform_fee_amount' => 0,
            'tenant_net_amount' => 500,
            'currency' => 'NGN',
            'status' => 'pending',
            'payload' => [
                'mac' => 'AA:BB:CC:DD:EE:FF',
                'nasid' => $router->nas_identifier,
                'link_login' => 'http://10.5.50.1/login',
                'link_orig' => 'http://example.com',
            ],
        ]);

        Http::fake([
            'sandbox-api-d.squadco.com/transaction/verify/HSF-SQUAD-VERIFY' => Http::response([
                'status' => 200,
                'success' => true,
                'message' => 'Success',
                'data' => [
                    'transaction_ref' => $payment->tx_ref,
                    'transaction_amount' => 50000,
                    'transaction_status' => 'Success',
                    'currency' => 'NGN',
                ],
            ]),
        ]);

        $this->post(route('hotspot.payment.verify'), [
            'tx_ref' => $payment->tx_ref,
        ])
            ->assertOk()
            ->assertSee('Access provisioned')
            ->assertSee('Connecting this device...');

        $this->assertDatabaseHas('payments', [
            'id' => $payment->id,
            'status' => 'successful',
            'provider_reference' => 'HSF-SQUAD-VERIFY',
        ]);
        $this->assertDatabaseHas('subscriptions', [
            'payment_id' => $payment->id,
            'mac_address' => 'AA:BB:CC:DD:EE:FF',
        ]);
    }

    public function test_squad_callback_uses_transaction_ref_and_provisions_access(): void
    {
        config(['services.squad.base_url' => 'https://sandbox-api-d.squadco.com']);
        [$router, $package] = $this->routerWithPackage([
            'payment_gateway_settings' => [
                'squad' => [
                    'public_key' => 'sandbox_pk_demo',
                    'secret_key' => 'sandbox_sk_demo',
                ],
            ],
        ]);

        $payment = Payment::create([
            'shop_id' => $router->shop_id,
            'package_id' => $package->id,
            'provider' => 'squad',
            'tx_ref' => 'HSF-SQUAD-CALLBACK',
            'provider_reference' => 'HSF-SQUAD-CALLBACK',
            'amount' => 500,
            'gross_amount' => 500,
            'platform_fee_amount' => 0,
            'tenant_net_amount' => 500,
            'currency' => 'NGN',
            'status' => 'pending',
            'payload' => [
                'mac' => 'AA:BB:CC:DD:EE:FF',
                'nasid' => $router->nas_identifier,
            ],
        ]);

        Http::fake([
            'sandbox-api-d.squadco.com/transaction/verify/HSF-SQUAD-CALLBACK' => Http::response([
                'status' => 200,
                'success' => true,
                'data' => [
                    'transaction_ref' => $payment->tx_ref,
                    'transaction_amount' => 50000,
                    'transaction_status' => 'Success',
                    'currency' => 'NGN',
                ],
            ]),
        ]);

        $this->get(route('hotspot.payment.callback', [
            'transaction_ref' => $payment->tx_ref,
        ]))
            ->assertOk()
            ->assertSee('Access provisioned');

        $this->assertDatabaseHas('payments', [
            'id' => $payment->id,
            'status' => 'successful',
        ]);
    }

    public function test_squad_webhook_validates_signature_and_dispatches_verification(): void
    {
        Queue::fake();
        [$router, $package] = $this->routerWithPackage([
            'payment_gateway_settings' => [
                'squad' => [
                    'public_key' => 'sandbox_pk_demo',
                    'secret_key' => 'sandbox_sk_demo',
                ],
            ],
        ]);

        Payment::create([
            'shop_id' => $router->shop_id,
            'package_id' => $package->id,
            'provider' => 'squad',
            'tx_ref' => 'HSF-SQUAD-WEBHOOK',
            'provider_reference' => 'HSF-SQUAD-WEBHOOK',
            'amount' => 500,
            'gross_amount' => 500,
            'platform_fee_amount' => 0,
            'tenant_net_amount' => 500,
            'currency' => 'NGN',
            'status' => 'pending',
            'payload' => [
                'mac' => 'AA:BB:CC:DD:EE:FF',
                'nasid' => $router->nas_identifier,
            ],
        ]);
        $payload = [
            'event' => 'charge_successful',
            'data' => [
                'transaction_ref' => 'HSF-SQUAD-WEBHOOK',
                'transaction_amount' => 50000,
                'transaction_status' => 'Success',
            ],
        ];
        $rawPayload = json_encode($payload);

        $this->postJson(route('hotspot.payment.webhook'), $payload, [
            'x-squad-encrypted-body' => hash_hmac('sha512', $rawPayload, 'sandbox_sk_demo'),
        ])
            ->assertOk()
            ->assertSee('ok');

        Queue::assertPushed(VerifyHotspotPaymentWebhook::class);
    }

    public function test_stripe_checkout_redirects_to_checkout_url(): void
    {
        config(['services.stripe.base_url' => 'https://api.stripe.com/v1']);
        Http::fake([
            'api.stripe.com/v1/checkout/sessions' => fn ($request) => Http::response([
                'id' => 'cs_test_demo',
                'object' => 'checkout.session',
                'url' => 'https://checkout.stripe.com/c/pay/cs_test_demo',
                'client_reference_id' => $request['client_reference_id'],
            ]),
        ]);

        [$router, $package] = $this->routerWithPackage([
            'payment_gateway_settings' => [
                'stripe' => [
                    'publishable_key' => 'pk_test_demo',
                    'secret_key' => 'sk_test_demo',
                    'webhook_secret' => 'whsec_demo',
                ],
            ],
        ]);
        $router->shop->update(['payment_gateway' => 'stripe']);

        $this->post(route('hotspot.pay'), [
            'mac' => 'AA:BB:CC:DD:EE:FF',
            'nasid' => $router->nas_identifier,
            'package_id' => $package->id,
            'email' => 'customer@example.com',
            'phone' => '08000000000',
            'payment_method' => 'card',
        ])
            ->assertRedirect('https://checkout.stripe.com/c/pay/cs_test_demo');

        $payment = Payment::firstOrFail();

        Http::assertSent(fn ($request) => str_contains($request->url(), '/checkout/sessions')
            && $request->hasHeader('Authorization', 'Bearer sk_test_demo')
            && $request['client_reference_id'] === $payment->tx_ref
            && $request['customer_email'] === 'customer@example.com'
            && $request['success_url'] === route('hotspot.payment.callback', ['tx_ref' => $payment->tx_ref]).'&session_id={CHECKOUT_SESSION_ID}'
            && $request['line_items'][0]['price_data']['unit_amount'] === 50000
            && $request['metadata']['tenant_name'] === 'Demo ISP'
            && $request['metadata']['shop_name'] === 'Demo Shop'
            && $request['metadata']['device_mac'] === 'AA:BB:CC:DD:EE:FF');

        $this->assertSame('stripe', $payment->provider);
        $this->assertSame('cs_test_demo', $payment->provider_reference);
        $this->assertSame('https://checkout.stripe.com/c/pay/cs_test_demo', data_get($payment->payload, 'checkout_url'));
    }

    public function test_stripe_manual_verification_provisions_radius_access(): void
    {
        config(['services.stripe.base_url' => 'https://api.stripe.com/v1']);
        [$router, $package] = $this->routerWithPackage([
            'payment_gateway_settings' => [
                'stripe' => [
                    'publishable_key' => 'pk_test_demo',
                    'secret_key' => 'sk_test_demo',
                    'webhook_secret' => 'whsec_demo',
                ],
            ],
        ]);

        $payment = Payment::create([
            'shop_id' => $router->shop_id,
            'package_id' => $package->id,
            'provider' => 'stripe',
            'tx_ref' => 'HSF-STRIPE-VERIFY',
            'provider_reference' => 'cs_test_verify',
            'amount' => 500,
            'gross_amount' => 500,
            'platform_fee_amount' => 0,
            'tenant_net_amount' => 500,
            'currency' => 'NGN',
            'status' => 'pending',
            'payload' => [
                'mac' => 'AA:BB:CC:DD:EE:FF',
                'nasid' => $router->nas_identifier,
                'link_login' => 'http://10.5.50.1/login',
                'link_orig' => 'http://example.com',
            ],
        ]);

        Http::fake([
            'api.stripe.com/v1/checkout/sessions/cs_test_verify' => Http::response([
                'id' => 'cs_test_verify',
                'object' => 'checkout.session',
                'payment_status' => 'paid',
                'client_reference_id' => $payment->tx_ref,
                'amount_total' => 50000,
                'currency' => 'ngn',
                'metadata' => [
                    'payment_reference' => $payment->tx_ref,
                ],
            ]),
        ]);

        $this->post(route('hotspot.payment.verify'), [
            'tx_ref' => $payment->tx_ref,
        ])
            ->assertOk()
            ->assertSee('Access provisioned')
            ->assertSee('Connecting this device...');

        $this->assertDatabaseHas('payments', [
            'id' => $payment->id,
            'status' => 'successful',
            'provider_reference' => 'cs_test_verify',
        ]);
        $this->assertDatabaseHas('subscriptions', [
            'payment_id' => $payment->id,
            'mac_address' => 'AA:BB:CC:DD:EE:FF',
        ]);
    }

    public function test_stripe_callback_uses_session_id_and_provisions_access(): void
    {
        config(['services.stripe.base_url' => 'https://api.stripe.com/v1']);
        [$router, $package] = $this->routerWithPackage([
            'payment_gateway_settings' => [
                'stripe' => [
                    'publishable_key' => 'pk_test_demo',
                    'secret_key' => 'sk_test_demo',
                ],
            ],
        ]);

        $payment = Payment::create([
            'shop_id' => $router->shop_id,
            'package_id' => $package->id,
            'provider' => 'stripe',
            'tx_ref' => 'HSF-STRIPE-CALLBACK',
            'provider_reference' => 'cs_test_callback',
            'amount' => 500,
            'gross_amount' => 500,
            'platform_fee_amount' => 0,
            'tenant_net_amount' => 500,
            'currency' => 'NGN',
            'status' => 'pending',
            'payload' => [
                'mac' => 'AA:BB:CC:DD:EE:FF',
                'nasid' => $router->nas_identifier,
            ],
        ]);

        Http::fake([
            'api.stripe.com/v1/checkout/sessions/cs_test_callback' => Http::response([
                'id' => 'cs_test_callback',
                'object' => 'checkout.session',
                'payment_status' => 'paid',
                'client_reference_id' => $payment->tx_ref,
                'amount_total' => 50000,
                'currency' => 'ngn',
            ]),
        ]);

        $this->get(route('hotspot.payment.callback', [
            'tx_ref' => $payment->tx_ref,
            'session_id' => 'cs_test_callback',
        ]))
            ->assertOk()
            ->assertSee('Access provisioned');

        $this->assertDatabaseHas('payments', [
            'id' => $payment->id,
            'status' => 'successful',
        ]);
    }

    public function test_stripe_webhook_validates_signature_and_dispatches_verification(): void
    {
        Queue::fake();
        [$router, $package] = $this->routerWithPackage([
            'payment_gateway_settings' => [
                'stripe' => [
                    'publishable_key' => 'pk_test_demo',
                    'secret_key' => 'sk_test_demo',
                    'webhook_secret' => 'whsec_demo',
                ],
            ],
        ]);

        Payment::create([
            'shop_id' => $router->shop_id,
            'package_id' => $package->id,
            'provider' => 'stripe',
            'tx_ref' => 'HSF-STRIPE-WEBHOOK',
            'provider_reference' => 'cs_test_webhook',
            'amount' => 500,
            'gross_amount' => 500,
            'platform_fee_amount' => 0,
            'tenant_net_amount' => 500,
            'currency' => 'NGN',
            'status' => 'pending',
            'payload' => [
                'mac' => 'AA:BB:CC:DD:EE:FF',
                'nasid' => $router->nas_identifier,
            ],
        ]);
        $payload = [
            'id' => 'evt_test_webhook',
            'type' => 'checkout.session.completed',
            'data' => [
                'object' => [
                    'id' => 'cs_test_webhook',
                    'object' => 'checkout.session',
                    'client_reference_id' => 'HSF-STRIPE-WEBHOOK',
                    'payment_status' => 'paid',
                    'metadata' => [
                        'payment_reference' => 'HSF-STRIPE-WEBHOOK',
                    ],
                ],
            ],
        ];
        $rawPayload = json_encode($payload);
        $timestamp = '1785859200';

        $this->postJson(route('hotspot.payment.webhook'), $payload, [
            'stripe-signature' => 't='.$timestamp.',v1='.hash_hmac('sha256', $timestamp.'.'.$rawPayload, 'whsec_demo'),
        ])
            ->assertOk()
            ->assertSee('ok');

        Queue::assertPushed(VerifyHotspotPaymentWebhook::class);
    }

    public function test_manual_bank_transfer_shows_tenant_bank_details(): void
    {
        [$router, $package] = $this->routerWithPackage([
            'payment_gateway_settings' => [
                'manual_bank' => [
                    'bank_name' => 'MMS Microfinance Bank',
                    'account_name' => 'MMS Shop Collections',
                    'account_number' => '1234567890',
                    'instructions' => 'Send receipt to the hotspot desk after transfer.',
                ],
            ],
        ]);
        $router->shop->update(['payment_gateway' => 'manual_bank']);

        $this->post(route('hotspot.pay'), [
            'mac' => 'AA:BB:CC:DD:EE:FF',
            'nasid' => $router->nas_identifier,
            'package_id' => $package->id,
            'email' => 'customer@example.com',
            'phone' => '08000000000',
            'payment_method' => 'bank_transfer',
        ])
            ->assertOk()
            ->assertSee('Pay by manual bank transfer')
            ->assertSee('MMS Microfinance Bank')
            ->assertSee('MMS Shop Collections')
            ->assertSee('1234567890')
            ->assertSee('Send receipt to the hotspot desk after transfer.');

        $payment = Payment::firstOrFail();

        $this->assertSame('manual_bank', $payment->provider);
        $this->assertSame($payment->tx_ref, $payment->provider_reference);
        $this->assertSame('Manual bank transfer', data_get($payment->payload, 'payment_channel'));

        $router->shop->tenant->update([
            'payment_gateway_settings' => [
                'manual_bank' => [
                    'bank_name' => 'Changed Bank',
                    'account_name' => 'Changed Account',
                    'account_number' => '0000000000',
                ],
            ],
        ]);

        $this->post(route('hotspot.payment.bank-transfer.check'), [
            'tx_ref' => $payment->tx_ref,
        ])
            ->assertOk()
            ->assertSee('MMS Microfinance Bank')
            ->assertSee('MMS Shop Collections')
            ->assertSee('1234567890')
            ->assertDontSee('Changed Bank');
    }

    public function test_manual_bank_transfer_requires_saved_bank_details(): void
    {
        [$router, $package] = $this->routerWithPackage();
        $router->shop->update(['payment_gateway' => 'manual_bank']);

        $this->post(route('hotspot.pay'), [
            'mac' => 'AA:BB:CC:DD:EE:FF',
            'nasid' => $router->nas_identifier,
            'package_id' => $package->id,
            'email' => 'customer@example.com',
            'payment_method' => 'bank_transfer',
        ])
            ->assertOk()
            ->assertSee('Manual bank transfer is selected for this shop, but bank name, account name, or account number is missing');
    }

    /** The pay button only shows once a shop has a gateway it can charge through. */
    private function withConfiguredGateway(Shop $shop): void
    {
        $shop->update(['flutterwave_client_id' => 'client-id', 'flutterwave_client_secret' => 'client-secret']);
    }

    private function routerWithPackage(array $tenantOverrides = []): array
    {
        $tenant = Tenant::create(array_merge([
            'company_name' => 'Demo ISP',
            'owner_email' => 'owner@example.com',
            'brand_color' => '#0f766e',
            'hero_image_path' => 'tenant-brand/demo/fallback-hero.jpg',
            'flyer_image_path' => 'tenant-brand/demo/fallback-flyer.jpg',
        ], $tenantOverrides));

        $shop = Shop::create([
            'tenant_id' => $tenant->id,
            'name' => 'Demo Shop',
        ]);

        $router = Router::create([
            'shop_id' => $shop->id,
            'name' => 'Main Router',
            'nas_identifier' => 'demo-router',
            'wireguard_internal_ip' => '10.8.0.10',
            'shared_secret' => 'radius-secret',
        ]);

        $package = Package::create([
            'shop_id' => $shop->id,
            'name' => 'One Hour Ultra',
            'price' => 500,
            'currency' => 'NGN',
            'limit_uptime_seconds' => 3600,
            'speed_limit_profile' => '5M/5M',
            'is_active' => true,
        ]);

        return [$router, $package];
    }

    /**
     * routerWithPackage()'s own hardcoded owner_email/wireguard_internal_ip
     * collide across repeated calls in the same test -- this variant is
     * for the template-gallery loop tests, which genuinely need a fresh
     * tenant/shop/router/package per catalog key.
     */
    private function routerWithPackageForKey(string $key): array
    {
        $tenant = Tenant::create([
            'company_name' => 'Demo ISP '.$key,
            'owner_email' => "owner-{$key}@example.com",
        ]);
        $shop = Shop::create(['tenant_id' => $tenant->id, 'name' => 'Demo Shop']);
        $router = Router::create([
            'shop_id' => $shop->id,
            'name' => 'Main Router',
            'nas_identifier' => "demo-router-{$key}",
            'wireguard_internal_ip' => '10.9.'.(crc32($key) % 250).'.10',
            'shared_secret' => 'radius-secret',
        ]);
        $package = Package::create([
            'shop_id' => $shop->id,
            'name' => 'One Hour Ultra',
            'price' => 500,
            'currency' => 'NGN',
            'limit_uptime_seconds' => 3600,
            'speed_limit_profile' => '5M/5M',
            'is_active' => true,
        ]);

        return [$router, $package];
    }

    private function configureFlutterwave(): void
    {
        config([
            'services.flutterwave.auth_url' => 'https://idp.flutterwave.com/realms/flutterwave/protocol/openid-connect/token',
            'services.flutterwave.base_url' => 'https://developersandbox-api.flutterwave.com',
            'services.flutterwave.client_id' => 'client-id',
            'services.flutterwave.client_secret' => 'client-secret',
            'services.flutterwave.default_payment_method' => 'opay',
        ]);
    }

    private function createRadiusTables(): void
    {
        if (Schema::hasTable('radcheck')) {
            return;
        }

        Schema::create('radcheck', function (Blueprint $table) {
            $table->id();
            $table->string('username');
            $table->string('attribute');
            $table->string('op', 2);
            $table->string('value');
        });

        Schema::create('radreply', function (Blueprint $table) {
            $table->id();
            $table->string('username');
            $table->string('attribute');
            $table->string('op', 2);
            $table->string('value');
        });

        Schema::create('radusergroup', function (Blueprint $table) {
            $table->string('username');
            $table->string('groupname');
            $table->integer('priority')->default(1);
        });

        Schema::create('radgroupreply', function (Blueprint $table) {
            $table->id();
            $table->string('groupname');
            $table->string('attribute');
            $table->string('op', 2);
            $table->string('value');
        });
    }
}
