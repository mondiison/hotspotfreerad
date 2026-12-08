<?php

namespace Tests\Feature\Api\Client;

use App\Models\BillingPlan;
use App\Models\Client;
use App\Models\ClientBillingPlan;
use App\Models\ClientBillingSubscription;
use App\Models\Package;
use App\Models\Shop;
use App\Models\Tenant;
use App\Models\TenantBillingSubscription;
use App\Models\User;
use App\Models\VoucherBatch;
use Illuminate\Foundation\Testing\RefreshDatabase;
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

    public function test_client_with_a_lapsed_subscription_cannot_reach_the_api_at_all(): void
    {
        [, , $clientUser, , $subscription] = $this->tenantShopAndClientUser();
        $subscription->update(['status' => 'past_due']);
        $token = $this->loginAs($clientUser);

        $this->withToken($token)->getJson('/api/client/packages')->assertForbidden();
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
