<?php

namespace Tests\Feature\Api;

use App\Models\Package;
use App\Models\Shop;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * "Customer/subscription management" mobile gap (2026-12-12) -- mirrors
 * PppoeSubscriberApiTest/PosDeviceApiTest's own shape for the hotspot
 * "Access" sibling of this app's mobile API coverage.
 */
class SubscriptionApiTest extends TestCase
{
    use RefreshDatabase;

    private function fixture(string $tenantName = 'Demo Tenant', string $shopName = 'Demo Shop'): array
    {
        $tenant = Tenant::create(['company_name' => $tenantName, 'owner_email' => fake()->unique()->safeEmail()]);
        $shop = Shop::create(['tenant_id' => $tenant->id, 'name' => $shopName]);
        $package = Package::create([
            'shop_id' => $shop->id, 'name' => 'Daily 5GB', 'price' => 500, 'currency' => 'NGN',
            'limit_uptime_seconds' => 86400, 'speed_limit_profile' => '5M/5M', 'is_active' => true,
        ]);

        return [$tenant, $shop, $package];
    }

    public function test_tenant_admin_can_list_subscriptions(): void
    {
        [$tenant, $shop, $package] = $this->fixture();
        Subscription::create([
            'shop_id' => $shop->id, 'package_id' => $package->id, 'mac_address' => 'AA:BB:CC:DD:EE:01',
            'starts_at' => now(), 'expires_at' => now()->addDay(),
        ]);
        $user = User::factory()->create(['tenant_id' => $tenant->id, 'role' => 'tenant_admin', 'is_active' => true]);
        $token = $user->createToken('Test Device')->plainTextToken;

        $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson('/api/subscriptions')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.mac_address', 'AA:BB:CC:DD:EE:01')
            ->assertJsonPath('data.0.is_active', true);
    }

    public function test_subscriptions_can_be_filtered_by_status(): void
    {
        [$tenant, $shop, $package] = $this->fixture();
        $active = Subscription::create([
            'shop_id' => $shop->id, 'package_id' => $package->id, 'mac_address' => 'AA:BB:CC:DD:EE:02',
            'starts_at' => now(), 'expires_at' => now()->addDay(),
        ]);
        Subscription::create([
            'shop_id' => $shop->id, 'package_id' => $package->id, 'mac_address' => 'AA:BB:CC:DD:EE:03',
            'starts_at' => now()->subDays(2), 'expires_at' => now()->subDay(),
        ]);
        $user = User::factory()->create(['tenant_id' => $tenant->id, 'role' => 'tenant_admin', 'is_active' => true]);
        $token = $user->createToken('Test Device')->plainTextToken;

        $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson('/api/subscriptions?status=active')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.mac_address', $active->mac_address);
    }

    public function test_tenant_admin_can_change_a_subscriptions_mac_address(): void
    {
        [$tenant, $shop, $package] = $this->fixture();
        $subscription = Subscription::create([
            'shop_id' => $shop->id, 'package_id' => $package->id, 'mac_address' => 'AA:BB:CC:DD:EE:04',
            'starts_at' => now(), 'expires_at' => now()->addDay(),
        ]);
        $user = User::factory()->create(['tenant_id' => $tenant->id, 'role' => 'tenant_admin', 'is_active' => true]);
        $token = $user->createToken('Test Device')->plainTextToken;

        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson("/api/subscriptions/{$subscription->id}/change-mac", ['mac_address' => 'FF:EE:DD:CC:BB:AA'])
            ->assertOk()
            ->assertJsonPath('data.mac_address', 'FF:EE:DD:CC:BB:AA');

        $this->assertDatabaseHas('subscriptions', ['id' => $subscription->id, 'mac_address' => 'FF:EE:DD:CC:BB:AA']);
    }

    public function test_change_mac_address_rejects_an_invalid_mac(): void
    {
        [$tenant, $shop, $package] = $this->fixture();
        $subscription = Subscription::create([
            'shop_id' => $shop->id, 'package_id' => $package->id, 'mac_address' => 'AA:BB:CC:DD:EE:05',
            'starts_at' => now(), 'expires_at' => now()->addDay(),
        ]);
        $user = User::factory()->create(['tenant_id' => $tenant->id, 'role' => 'tenant_admin', 'is_active' => true]);
        $token = $user->createToken('Test Device')->plainTextToken;

        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson("/api/subscriptions/{$subscription->id}/change-mac", ['mac_address' => 'not-a-mac'])
            ->assertStatus(422);
    }

    public function test_change_mac_address_rejects_a_mac_already_active_for_another_subscription(): void
    {
        [$tenant, $shop, $package] = $this->fixture();
        Subscription::create([
            'shop_id' => $shop->id, 'package_id' => $package->id, 'mac_address' => 'AA:BB:CC:DD:EE:06',
            'starts_at' => now(), 'expires_at' => now()->addDay(),
        ]);
        $subscription = Subscription::create([
            'shop_id' => $shop->id, 'package_id' => $package->id, 'mac_address' => 'AA:BB:CC:DD:EE:07',
            'starts_at' => now(), 'expires_at' => now()->addDay(),
        ]);
        $user = User::factory()->create(['tenant_id' => $tenant->id, 'role' => 'tenant_admin', 'is_active' => true]);
        $token = $user->createToken('Test Device')->plainTextToken;

        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson("/api/subscriptions/{$subscription->id}/change-mac", ['mac_address' => 'AA:BB:CC:DD:EE:06'])
            ->assertStatus(422);
    }

    public function test_a_tenant_admin_cannot_change_another_tenants_subscription_mac(): void
    {
        [, $shopOne, $packageOne] = $this->fixture('Tenant One', 'Shop One');
        $subscription = Subscription::create([
            'shop_id' => $shopOne->id, 'package_id' => $packageOne->id, 'mac_address' => 'AA:BB:CC:DD:EE:08',
            'starts_at' => now(), 'expires_at' => now()->addDay(),
        ]);
        $tenantTwo = Tenant::create(['company_name' => 'Tenant Two', 'owner_email' => fake()->unique()->safeEmail()]);
        $user = User::factory()->create(['tenant_id' => $tenantTwo->id, 'role' => 'tenant_admin', 'is_active' => true]);
        $token = $user->createToken('Test Device')->plainTextToken;

        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson("/api/subscriptions/{$subscription->id}/change-mac", ['mac_address' => 'FF:FF:FF:FF:FF:FF'])
            ->assertForbidden();
    }

    public function test_staff_without_customers_permission_cannot_reach_the_api(): void
    {
        [$tenant] = $this->fixture();
        $staff = User::factory()->create([
            'tenant_id' => $tenant->id, 'role' => 'tenant_staff', 'is_active' => true, 'permissions' => ['vouchers'],
        ]);
        $token = $staff->createToken('Test Device')->plainTextToken;

        $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson('/api/subscriptions')
            ->assertForbidden();
    }

    public function test_staff_with_customers_permission_can_list(): void
    {
        [$tenant] = $this->fixture();
        $staff = User::factory()->create([
            'tenant_id' => $tenant->id, 'role' => 'tenant_staff', 'is_active' => true, 'permissions' => ['customers'],
        ]);
        $token = $staff->createToken('Test Device')->plainTextToken;

        $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson('/api/subscriptions')
            ->assertOk();
    }
}
