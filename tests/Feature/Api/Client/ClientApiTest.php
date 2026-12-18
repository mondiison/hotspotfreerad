<?php

namespace Tests\Feature\Api\Client;

use App\Models\BillingPlan;
use App\Models\Client;
use App\Models\ClientBillingPlan;
use App\Models\ClientBillingSubscription;
use App\Models\Package;
use App\Models\Payment;
use App\Models\Router;
use App\Models\Shop;
use App\Models\Tenant;
use App\Models\TenantBillingSubscription;
use App\Models\User;
use App\Models\Voucher;
use App\Models\VoucherBatch;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Part C (2026-12-08): the Client role's own mobile API surface
 * (routes/api_client.php) -- thin JSON mirrors of the already-tested web
 * Client controllers, so these tests focus on the two things genuinely new
 * here: that a Client's bearer token actually works against /api/client/*
 * (and not the operator /api/* surface, which blanket-denies isClient()),
 * and that ClientAccess scoping/the billing-lapse gate both carry over
 * correctly from web to mobile.
 */
class ClientApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_client_can_log_in_and_reach_its_own_api_but_not_the_operator_one(): void
    {
        [, , $clientUser] = $this->tenantShopAndClientUser();

        $token = $this->loginAs($clientUser);

        $this->withToken($token)->getJson('/api/client/me')->assertOk();
        $this->withToken($token)->getJson('/api/shops')->assertForbidden();
    }

    /**
     * Security audit (2026-12-12) -- the Client-role mirror of
     * Api\DeviceController, reached via /api/client/devices rather than
     * /api/devices (which blanket-denies a Client's token regardless of
     * route name). Confirms a Client's own lost-phone revoke story works
     * the exact same way the operator app's does.
     */
    public function test_client_can_list_and_revoke_its_own_devices_via_the_api(): void
    {
        [, , $clientUser] = $this->tenantShopAndClientUser();
        $currentToken = $this->loginAs($clientUser);
        $otherDevice = $clientUser->createToken('Old Tablet');

        // loginAs() authenticates via Auth::once(), which memoizes
        // $clientUser on the 'web' guard for the lifetime of this test's
        // shared container (see MobileApiTest's own logout test for the
        // same gotcha) -- without forgetting it, Sanctum's 'guard' =>
        // ['web'] config resolves auth via that still-memoized session
        // user instead of the bearer token below, wrapping the result in
        // a TransientToken that has no real `id` for this endpoint to
        // read.
        auth()->forgetGuards();

        $this->withToken($currentToken)
            ->getJson('/api/client/devices')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonFragment(['name' => 'Old Tablet', 'is_current' => false]);

        $this->withToken($currentToken)
            ->deleteJson('/api/client/devices/'.$otherDevice->accessToken->id)
            ->assertOk();

        $this->assertDatabaseMissing('personal_access_tokens', ['id' => $otherDevice->accessToken->id]);
    }

    public function test_client_can_list_its_own_shops_with_active_packages_via_the_api(): void
    {
        [$tenant, $shop, $clientUser] = $this->tenantShopAndClientUser(withPackage: true);
        $otherShop = Shop::create(['tenant_id' => $tenant->id, 'name' => 'Not mine']);
        $token = $this->loginAs($clientUser);

        $response = $this->withToken($token)->getJson('/api/client/shops')->assertOk();

        $names = collect($response->json('data'))->pluck('name');
        $this->assertTrue($names->contains($shop->name));
        $this->assertFalse($names->contains($otherShop->name));
    }

    public function test_client_can_create_a_package_for_its_own_shop_via_the_api(): void
    {
        [, $shop, $clientUser] = $this->tenantShopAndClientUser();
        $token = $this->loginAs($clientUser);

        $this->withToken($token)->postJson('/api/client/packages', [
            'shop_id' => $shop->id,
            'name' => 'Daily 5GB',
            'service_type' => 'hotspot',
            'price' => 500,
            'currency' => 'NGN',
            'limit_uptime_seconds' => 86400,
            'speed_limit_profile' => '5M/5M',
        ])->assertCreated();

        $this->assertDatabaseHas('packages', ['shop_id' => $shop->id, 'name' => 'Daily 5GB']);
    }

    public function test_client_cannot_create_a_package_for_a_shop_it_does_not_own_via_the_api(): void
    {
        [$tenant, , $clientUser] = $this->tenantShopAndClientUser();
        $otherShop = Shop::create(['tenant_id' => $tenant->id, 'name' => 'Not mine']);
        $token = $this->loginAs($clientUser);

        $this->withToken($token)->postJson('/api/client/packages', [
            'shop_id' => $otherShop->id,
            'name' => 'Sneaky',
            'service_type' => 'hotspot',
            'price' => 500,
            'currency' => 'NGN',
            'limit_uptime_seconds' => 86400,
            'speed_limit_profile' => '5M/5M',
        ])->assertUnprocessable()->assertJsonValidationErrors('shop_id');
    }

    public function test_client_can_generate_a_voucher_batch_via_the_api(): void
    {
        [, $shop, $clientUser, $package] = $this->tenantShopAndClientUser(withPackage: true);
        $token = $this->loginAs($clientUser);

        $this->withToken($token)->postJson('/api/client/voucher-batches', [
            'shop_id' => $shop->id,
            'package_id' => $package->id,
            'name' => 'Batch One',
            'quantity' => 5,
            'code_length' => 8,
        ])->assertCreated();

        $this->assertSame(1, VoucherBatch::where('shop_id', $shop->id)->count());
    }

    public function test_client_can_view_its_support_contact_details_via_the_api(): void
    {
        [$tenant, , $clientUser] = $this->tenantShopAndClientUser();
        $tenant->update(['contact_phone' => '08011112222', 'contact_email' => 'help@example.com']);
        $token = $this->loginAs($clientUser);

        $response = $this->withToken($token)->getJson('/api/client/support')->assertOk();

        $response->assertJson([
            'tenant_name' => $tenant->company_name,
            'contact_phone' => '08011112222',
            'contact_email' => 'help@example.com',
        ]);
    }

    public function test_client_can_view_and_update_its_own_shops_branding_via_the_api(): void
    {
        [, $shop, $clientUser] = $this->tenantShopAndClientUser();
        $token = $this->loginAs($clientUser);

        $this->withToken($token)->getJson("/api/client/shops/{$shop->id}/branding")
            ->assertOk()
            ->assertJson(['shop_id' => $shop->id, 'portal_welcome_message' => null]);

        $this->withToken($token)->putJson("/api/client/shops/{$shop->id}/branding", [
            'portal_welcome_message' => 'Welcome to Park Area Wi-Fi!',
            'contact_phone' => '08033334444',
        ])->assertOk()->assertJson([
            'portal_welcome_message' => 'Welcome to Park Area Wi-Fi!',
            'contact_phone' => '08033334444',
        ]);

        $this->assertDatabaseHas('shops', [
            'id' => $shop->id,
            'portal_welcome_message' => 'Welcome to Park Area Wi-Fi!',
            'contact_phone' => '08033334444',
        ]);
    }

    public function test_client_cannot_view_another_shops_branding_via_the_api(): void
    {
        [$tenant, , $clientUser] = $this->tenantShopAndClientUser();
        $otherShop = Shop::create(['tenant_id' => $tenant->id, 'name' => 'Not mine']);
        $token = $this->loginAs($clientUser);

        $this->withToken($token)->getJson("/api/client/shops/{$otherShop->id}/branding")->assertForbidden();
    }

    public function test_client_can_view_its_sales_report_via_the_api(): void
    {
        [, $shop, $clientUser] = $this->tenantShopAndClientUser();
        $token = $this->loginAs($clientUser);

        $this->withToken($token)->getJson('/api/client/reports/sales')
            ->assertOk()
            ->assertJsonStructure(['filters', 'presets', 'summary' => ['sales_count', 'revenue', 'average_sale'], 'shopRows', 'packageRows']);
    }

    public function test_client_can_filter_voucher_batches_by_voucher_status_via_the_api(): void
    {
        [, $shop, $clientUser, $package] = $this->tenantShopAndClientUser(withPackage: true);
        $token = $this->loginAs($clientUser);

        $unusedBatch = VoucherBatch::create(['shop_id' => $shop->id, 'package_id' => $package->id, 'name' => 'Unused batch', 'quantity' => 1, 'code_length' => 8, 'status' => 'active']);
        Voucher::create(['voucher_batch_id' => $unusedBatch->id, 'shop_id' => $shop->id, 'package_id' => $package->id, 'code' => 'UNUSED-001', 'status' => 'unused']);

        $usedBatch = VoucherBatch::create(['shop_id' => $shop->id, 'package_id' => $package->id, 'name' => 'Used batch', 'quantity' => 1, 'code_length' => 8, 'status' => 'active']);
        Voucher::create(['voucher_batch_id' => $usedBatch->id, 'shop_id' => $shop->id, 'package_id' => $package->id, 'code' => 'USED-001', 'status' => 'used']);

        $unusedResponse = $this->withToken($token)->getJson('/api/client/voucher-batches?status=unused')->assertOk();
        $this->assertSame([$unusedBatch->name], collect($unusedResponse->json('data'))->pluck('name')->all());

        $usedResponse = $this->withToken($token)->getJson('/api/client/voucher-batches?status=used')->assertOk();
        $this->assertSame([$usedBatch->name], collect($usedResponse->json('data'))->pluck('name')->all());
    }

    public function test_client_can_see_only_vouchers_awaiting_redemption_via_the_api(): void
    {
        [, $shop, $clientUser, $package] = $this->tenantShopAndClientUser(withPackage: true);
        $token = $this->loginAs($clientUser);

        $batch = VoucherBatch::create(['shop_id' => $shop->id, 'package_id' => $package->id, 'name' => 'Online buys', 'quantity' => 3, 'code_length' => 8, 'status' => 'active']);

        $awaitingVoucher = Voucher::create(['voucher_batch_id' => $batch->id, 'shop_id' => $shop->id, 'package_id' => $package->id, 'code' => 'AWAIT-001', 'status' => 'unused']);
        Payment::create([
            'shop_id' => $shop->id, 'package_id' => $package->id, 'voucher_id' => $awaitingVoucher->id,
            'provider' => 'monnify', 'tx_ref' => 'AWAIT-TX-001', 'amount' => 500, 'currency' => 'NGN',
            'status' => 'successful', 'paid_at' => now()->subDays(2),
            'payload' => ['phone' => '08012345678', 'email' => 'buyer@example.com'],
        ]);

        // Already redeemed -- should NOT show up even though it has a linked successful payment.
        $redeemedVoucher = Voucher::create(['voucher_batch_id' => $batch->id, 'shop_id' => $shop->id, 'package_id' => $package->id, 'code' => 'REDEEMED-001', 'status' => 'used']);
        Payment::create([
            'shop_id' => $shop->id, 'package_id' => $package->id, 'voucher_id' => $redeemedVoucher->id,
            'provider' => 'monnify', 'tx_ref' => 'REDEEMED-TX-001', 'amount' => 500, 'currency' => 'NGN',
            'status' => 'successful', 'paid_at' => now(),
        ]);

        // No linked payment at all (an ordinary pre-printed, unsold voucher) -- should NOT show up.
        Voucher::create(['voucher_batch_id' => $batch->id, 'shop_id' => $shop->id, 'package_id' => $package->id, 'code' => 'PLAIN-001', 'status' => 'unused']);

        $response = $this->withToken($token)->getJson('/api/client/vouchers/awaiting-redemption')->assertOk();

        $codes = collect($response->json('data'))->pluck('code');
        $this->assertSame(['AWAIT-001'], $codes->all());
        $this->assertSame('08012345678', $response->json('data.0.phone'));
        $this->assertSame('buyer@example.com', $response->json('data.0.email'));
        $this->assertSame('AWAIT-TX-001', $response->json('data.0.tx_ref'));
        $this->assertSame('monnify', $response->json('data.0.provider'));
        $this->assertSame('Monnify', $response->json('data.0.provider_label'));
    }

    public function test_client_can_list_its_own_payments_via_the_api(): void
    {
        [$tenant, $shop, $clientUser, $package] = $this->tenantShopAndClientUser(withPackage: true);
        $otherShop = Shop::create(['tenant_id' => $tenant->id, 'name' => 'Not mine']);
        $otherPackage = Package::create([
            'shop_id' => $otherShop->id, 'name' => 'Other package', 'service_type' => 'hotspot',
            'price' => 1000, 'currency' => 'NGN', 'limit_uptime_seconds' => 3600,
            'speed_limit_profile' => '2M/2M', 'is_active' => true,
        ]);
        $token = $this->loginAs($clientUser);

        Payment::create([
            'shop_id' => $shop->id, 'package_id' => $package->id,
            'provider' => 'monnify', 'tx_ref' => 'MINE-001', 'amount' => 500, 'currency' => 'NGN',
            'status' => 'successful', 'paid_at' => now(),
        ]);
        Payment::create([
            'shop_id' => $otherShop->id, 'package_id' => $otherPackage->id,
            'provider' => 'manual_bank', 'tx_ref' => 'NOTMINE-001', 'amount' => 9999, 'currency' => 'NGN',
            'status' => 'successful', 'paid_at' => now(),
        ]);

        $response = $this->withToken($token)->getJson('/api/client/payments')->assertOk();

        $refs = collect($response->json('data'))->pluck('provider');
        $this->assertSame(['monnify'], $refs->all());
        $this->assertEquals(500, $response->json('data.0.amount'));
    }

    /**
     * 2026-12-11, direct request ("no router details expose to clients or
     * tenants"): the credentials endpoint was removed outright for Client,
     * not gated -- confirms it's genuinely gone, not just forbidden.
     */
    public function test_client_credentials_endpoint_no_longer_exists(): void
    {
        [, $shop, $clientUser] = $this->tenantShopAndClientUser();
        $token = $this->loginAs($clientUser);
        $router = Router::create([
            'shop_id' => $shop->id, 'name' => 'Demo Router', 'nas_identifier' => 'demo-router',
            'wireguard_internal_ip' => '10.8.0.82', 'shared_secret' => 'radius-secret',
        ]);

        $this->withToken($token)->getJson("/api/client/routers/{$router->id}/credentials")->assertNotFound();
    }

    public function test_client_cannot_change_wifi_name_via_the_api_when_the_router_has_no_builtin_wifi(): void
    {
        [, $shop, $clientUser] = $this->tenantShopAndClientUser();
        $token = $this->loginAs($clientUser);

        $router = Router::create([
            'shop_id' => $shop->id, 'name' => 'No Wifi Router', 'nas_identifier' => 'no-wifi-router',
            'wireguard_internal_ip' => '10.8.0.14', 'shared_secret' => 'radius-secret',
        ]);

        $response = $this->withToken($token)->postJson("/api/client/routers/{$router->id}/ssid", ['ssid' => 'New Name']);

        $response->assertOk()->assertJsonPath('success', false);
        $this->assertNull($router->refresh()->provisioning_settings['hotspot_ssid'] ?? null);
    }

    public function test_client_can_see_online_user_counts_and_router_heartbeat_via_the_api(): void
    {
        [, $shop, $clientUser] = $this->tenantShopAndClientUser();
        $token = $this->loginAs($clientUser);

        $router = Router::create([
            'shop_id' => $shop->id, 'name' => 'Main Router', 'nas_identifier' => 'demo-router',
            'wireguard_internal_ip' => '10.8.0.20', 'shared_secret' => 'radius-secret',
        ]);

        DB::table('radacct')->insert([
            'acctsessionid' => 'session-1', 'acctuniqueid' => 'uniq-1', 'username' => 'AA:BB:CC:DD:EE:FF',
            'nasipaddress' => '10.8.0.20', 'acctstarttime' => now()->subMinutes(2), 'acctupdatetime' => now()->subMinute(),
        ]);

        $routersResponse = $this->withToken($token)->getJson('/api/client/routers')->assertOk();
        $this->assertTrue($routersResponse->json('data.0.is_online'));
        $this->assertSame('Online', $routersResponse->json('data.0.detected_status'));
        $this->assertNotNull($routersResponse->json('data.0.last_seen_at'));

        $sessionsResponse = $this->withToken($token)->getJson('/api/client/online-sessions')->assertOk();
        $this->assertSame(1, $sessionsResponse->json('online_user_count'));
        $this->assertSame($router->name, $sessionsResponse->json('sessions.0.router_name'));
    }

    /**
     * 2026-12-11, direct live report: "on the mobile app, i notice it's
     * missing in the last setup" -- LAN/Staff/POS/PPPoE toggles were never
     * reachable from either the operator or Client zero-touch wizard.
     * BillingPlanLimits::planSupportsFeature() reads straight off the
     * Client's own tenant_id, the same platform plan a tenant_admin at
     * this tenant would resolve -- not the Client's own separate
     * ClientBillingPlan, which governs an entirely different relationship
     * (what the Client pays the tenant, not what the tenant's platform
     * plan allows them to provision).
     */
    public function test_client_can_read_plan_features_and_create_a_router_with_optional_networks_via_the_api(): void
    {
        [$tenant, $shop, $clientUser] = $this->tenantShopAndClientUser();
        $tenant->currentBillingSubscription->billingPlan->update(['supports_pppoe' => false]);
        $token = $this->loginAs($clientUser);

        $this->withToken($token)
            ->getJson('/api/client/router-provisioning/plan-features')
            ->assertOk()
            ->assertExactJson(['lan' => true, 'staff_wifi' => true, 'pos' => true, 'pppoe' => false]);

        $response = $this->withToken($token)->postJson('/api/client/router-provisioning', [
            'shop_id' => $shop->id,
            'name' => 'Client Owned Router',
            'enable_lan' => true,
        ]);

        $response->assertCreated();
        $router = Router::where('shop_id', $shop->id)->firstOrFail();
        $this->assertTrue($router->provisioning_settings['enable_lan']);
    }

    /**
     * "refine the idea of flier at the end to premium marketing tool but
     * optional and can be skipped" (2026-12-13) -- a Client's own
     * zero-touch onboarding reuses the identical plan-gated endpoint the
     * operator flow already has, reading entitlement off the tenant's
     * own platform plan (not any Client-specific billing concept).
     */
    public function test_client_setup_flyer_endpoint_respects_the_tenants_platform_plan(): void
    {
        [$tenant, $shop, $clientUser] = $this->tenantShopAndClientUser();
        $token = $this->loginAs($clientUser);
        $router = Router::create([
            'shop_id' => $shop->id,
            'name' => 'Client Flyer Router',
            'nas_identifier' => 'client-flyer-router',
            'wireguard_internal_ip' => '10.8.0.80',
            'shared_secret' => 'radius-secret',
        ]);
        // supports_setup_flyer defaults on since 2026-12-18; switch it off
        // to exercise the not-allowed path.
        $tenant->currentBillingSubscription->billingPlan->update(['supports_setup_flyer' => false]);

        $this->withToken($token)
            ->getJson("/api/client/router-provisioning/{$router->id}/setup-flyer")
            ->assertOk()
            ->assertExactJson(['allowed' => false]);

        $tenant->currentBillingSubscription->billingPlan->update(['supports_setup_flyer' => true]);

        $this->withToken($token)
            ->getJson("/api/client/router-provisioning/{$router->id}/setup-flyer")
            ->assertOk()
            ->assertJsonPath('allowed', true)
            ->assertJsonPath('data.client_name', 'MMS Tenant')
            ->assertJsonPath('data.router_name', 'Client Flyer Router');
    }

    public function test_client_with_a_lapsed_subscription_cannot_reach_the_api_at_all(): void
    {
        [, , $clientUser, , $subscription] = $this->tenantShopAndClientUser();
        $subscription->update(['status' => 'past_due']);
        $token = $this->loginAs($clientUser);

        $this->withToken($token)->getJson('/api/client/packages')->assertForbidden();
    }

    /**
     * Direct live report, 2026-12-15: "I was able to generate voucher and
     * redeem it while the subscription is expired." Root cause: a lapsed
     * trial's `trial_ends_at` had passed, but `status` was still
     * `trialing` since only the once-daily `hotspot:enforce-client-
     * billing` job flips it -- Client::hasUsableBillingAccess() used to
     * trust that column alone. Fixed to check the real date boundary
     * directly, so this is now denied immediately, with no dependency on
     * that batch job having run first.
     */
    public function test_a_subscription_past_its_trial_end_is_denied_immediately_even_before_the_daily_batch_job_runs(): void
    {
        [, $shop, $clientUser, $package, $subscription] = $this->tenantShopAndClientUser(withPackage: true);
        $subscription->forceFill(['trial_ends_at' => now()->subHour()])->save();
        $token = $this->loginAs($clientUser);

        $this->withToken($token)->postJson('/api/client/voucher-batches', [
            'shop_id' => $shop->id,
            'package_id' => $package->id,
            'name' => 'Batch One',
            'quantity' => 5,
            'code_length' => 8,
        ])->assertForbidden();

        $this->assertSame(0, VoucherBatch::where('shop_id', $shop->id)->count());
    }

    /**
     * The mobile sibling of ClientResellingTest's web-side catch-22 fix,
     * same date (2026-12-15): once a Client's subscription lapses, every
     * api.client.* route used to 403 -- including /me, /logout, and the
     * billing endpoints themselves, so a locked-out Client's app had no
     * way to even find out why, or pay to fix it. These stay reachable
     * now; every genuinely operational route (voucher creation included)
     * keeps the full lapse check.
     */
    public function test_a_lapsed_client_can_still_reach_billing_and_account_routes_but_not_operational_ones(): void
    {
        [, $shop, $clientUser, $package, $subscription] = $this->tenantShopAndClientUser(withPackage: true);
        $subscription->forceFill(['status' => 'past_due'])->save();
        $token = $this->loginAs($clientUser);

        $this->withToken($token)->getJson('/api/client/me')->assertOk();
        $this->withToken($token)->getJson('/api/client/billing/status')
            ->assertOk()
            ->assertJson(['is_locked' => true]);
        $this->withToken($token)->getJson('/api/client/billing/plans')->assertOk();

        $this->withToken($token)->postJson('/api/client/voucher-batches', [
            'shop_id' => $shop->id,
            'package_id' => $package->id,
            'name' => 'Batch One',
            'quantity' => 5,
            'code_length' => 8,
        ])->assertForbidden();
        $this->withToken($token)->getJson('/api/client/shops')->assertForbidden();
    }

    /**
     * "for customers vouchers should not redeem" (2026-12-15) -- a customer
     * redeeming on the public captive portal never touches any Client
     * middleware, so this is enforced inside VoucherManagementService::
     * redeem() itself via BillingPlanLimits::shopHasUsableBillingAccess().
     * The tenant's own platform subscription is active here; only the
     * shop-owning Client's own subscription has lapsed. Reversible, not
     * destructive: the voucher stays unused, redeemable the moment the
     * Client renews.
     */
    public function test_a_customer_cannot_redeem_a_voucher_for_a_lapsed_clients_shop(): void
    {
        [, $shop, , $package, $subscription] = $this->tenantShopAndClientUser(withPackage: true);
        $router = Router::create([
            'shop_id' => $shop->id,
            'name' => 'Client Router',
            'nas_identifier' => 'client-router',
            'wireguard_internal_ip' => '10.8.0.90',
            'shared_secret' => 'radius-secret',
        ]);
        $batch = VoucherBatch::create([
            'shop_id' => $shop->id,
            'package_id' => $package->id,
            'name' => 'Printed Sheet',
            'quantity' => 1,
            'code_length' => 8,
            'status' => 'active',
        ]);
        $voucher = Voucher::create([
            'voucher_batch_id' => $batch->id,
            'shop_id' => $shop->id,
            'package_id' => $package->id,
            'code' => 'MMS-LAPSED1',
            'status' => 'unused',
        ]);

        $subscription->forceFill(['trial_ends_at' => now()->subHour()])->save();

        $this->post(route('hotspot.voucher.redeem'), [
            'mac' => 'AA:BB:CC:DD:EE:01',
            'nasid' => $router->nas_identifier,
            'voucher_code' => 'MMS-LAPSED1',
            'link-login' => 'http://hotspot.local/login',
        ])->assertSessionHasErrors('voucher_code');

        $this->assertSame('unused', $voucher->refresh()->status);

        $subscription->forceFill([
            'status' => 'active',
            'trial_ends_at' => null,
            'current_period_ends_at' => now()->addMonth(),
        ])->save();

        $this->post(route('hotspot.voucher.redeem'), [
            'mac' => 'AA:BB:CC:DD:EE:01',
            'nasid' => $router->nas_identifier,
            'voucher_code' => 'MMS-LAPSED1',
            'link-login' => 'http://hotspot.local/login',
        ])->assertOk();

        $this->assertSame('used', $voucher->refresh()->status);
    }

    private function loginAs(User $user): string
    {
        $user->forceFill(['password' => bcrypt('password')])->save();

        $response = $this->postJson('/api/login', [
            'email' => $user->email,
            'password' => 'password',
            'device_name' => 'Test Device',
        ])->assertOk();

        return $response->json('token');
    }

    private function tenantShopAndClientUser(bool $withPackage = false): array
    {
        $tenant = Tenant::create([
            'company_name' => 'MMS Tenant',
            'owner_email' => 'owner@example.com',
        ]);
        $tenant->update(['client_reselling_enabled' => true, 'default_client_trial_days' => 14]);

        $platformPlan = BillingPlan::create([
            'name' => 'Growth',
            'slug' => 'growth-'.$tenant->id,
            'monthly_price' => 10000,
            'currency' => 'NGN',
            'is_active' => true,
        ]);
        TenantBillingSubscription::create([
            'tenant_id' => $tenant->id,
            'billing_plan_id' => $platformPlan->id,
            'status' => 'active',
            'amount' => $platformPlan->monthly_price,
            'currency' => $platformPlan->currency,
            'current_period_starts_at' => now(),
            'current_period_ends_at' => now()->addMonth(),
        ]);

        $plan = ClientBillingPlan::create(['name' => 'Standard', 'price' => 5000, 'currency' => 'NGN', 'is_active' => true]);
        $client = Client::create(['tenant_id' => $tenant->id, 'name' => 'Downtown Reseller', 'is_active' => true]);
        $subscription = ClientBillingSubscription::create([
            'client_id' => $client->id,
            'client_billing_plan_id' => $plan->id,
            'status' => 'trialing',
            'amount' => $plan->price,
            'currency' => $plan->currency,
            'trial_ends_at' => now()->addDays(14),
        ]);

        $shop = Shop::create(['tenant_id' => $tenant->id, 'name' => 'Park Area', 'client_id' => $client->id]);

        $clientUser = User::factory()->create([
            'tenant_id' => $tenant->id,
            'client_id' => $client->id,
            'role' => 'client',
            'is_active' => true,
        ]);

        $package = null;
        if ($withPackage) {
            $package = Package::create([
                'shop_id' => $shop->id,
                'name' => 'Daily 5GB',
                'service_type' => 'hotspot',
                'price' => 500,
                'currency' => 'NGN',
                'limit_uptime_seconds' => 86400,
                'speed_limit_profile' => '5M/5M',
                'is_active' => true,
            ]);
        }

        return [$tenant, $shop, $clientUser, $package, $subscription];
    }
}
