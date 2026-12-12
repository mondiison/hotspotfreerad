<?php

namespace Tests\Feature\Api;

use App\Models\Package;
use App\Models\PppoeSubscriber;
use App\Models\Shop;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * "For tenant that have pppoe client how do they handle it, is it covered
 * on the mobile app, lets fix the gap" (2026-12-12) -- mirrors
 * MobileApiTest's own shape for the PPPoE sibling of its voucher-batch
 * coverage.
 */
class PppoeSubscriberApiTest extends TestCase
{
    use RefreshDatabase;

    private function fixture(string $tenantName = 'Demo Tenant', string $shopName = 'Demo Shop'): array
    {
        $tenant = Tenant::create(['company_name' => $tenantName, 'owner_email' => fake()->unique()->safeEmail()]);
        $shop = Shop::create(['tenant_id' => $tenant->id, 'name' => $shopName]);
        $package = Package::create([
            'shop_id' => $shop->id, 'name' => 'Home 10M', 'service_type' => 'pppoe', 'price' => 12000,
            'currency' => 'NGN', 'limit_uptime_seconds' => 2592000, 'speed_limit_profile' => '10M/10M', 'is_active' => true,
        ]);

        return [$tenant, $shop, $package];
    }

    public function test_tenant_admin_can_list_and_create_a_pppoe_subscriber(): void
    {
        [$tenant, $shop, $package] = $this->fixture();
        $user = User::factory()->create(['tenant_id' => $tenant->id, 'role' => 'tenant_admin', 'is_active' => true]);
        $token = $user->createToken('Test Device')->plainTextToken;

        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson('/api/pppoe-subscribers', [
                'shop_id' => $shop->id,
                'package_id' => $package->id,
                'username' => 'subscriber-one',
                'password' => 'secret123',
                'full_name' => 'Jane Doe',
                'is_active' => true,
            ])
            ->assertStatus(201)
            ->assertJsonPath('data.username', 'subscriber-one')
            ->assertJsonPath('data.is_currently_active', true);

        $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson('/api/pppoe-subscribers')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.username', 'subscriber-one');

        $this->assertDatabaseHas('radcheck', ['username' => 'subscriber-one', 'attribute' => 'Cleartext-Password']);
    }

    public function test_pppoe_subscribers_can_be_filtered_by_status(): void
    {
        [$tenant, $shop, $package] = $this->fixture();
        $user = User::factory()->create(['tenant_id' => $tenant->id, 'role' => 'tenant_admin', 'is_active' => true]);
        $token = $user->createToken('Test Device')->plainTextToken;

        PppoeSubscriber::create([
            'shop_id' => $shop->id, 'package_id' => $package->id, 'username' => 'active-sub', 'password' => 'secret123',
            'starts_at' => now(), 'expires_at' => now()->addMonth(), 'is_active' => true,
        ]);
        PppoeSubscriber::create([
            'shop_id' => $shop->id, 'package_id' => $package->id, 'username' => 'expired-sub', 'password' => 'secret123',
            'starts_at' => now()->subMonths(2), 'expires_at' => now()->subMonth(), 'is_active' => true,
        ]);

        $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson('/api/pppoe-subscribers?status=expired')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.username', 'expired-sub');
    }

    public function test_tenant_admin_can_renew_a_pppoe_subscriber(): void
    {
        [$tenant, $shop, $package] = $this->fixture();
        $user = User::factory()->create(['tenant_id' => $tenant->id, 'role' => 'tenant_admin', 'is_active' => true]);
        $token = $user->createToken('Test Device')->plainTextToken;

        $subscriber = PppoeSubscriber::create([
            'shop_id' => $shop->id, 'package_id' => $package->id, 'username' => 'renew-me', 'password' => 'secret123',
            'starts_at' => now()->subMonths(2), 'expires_at' => now()->subMonth(), 'is_active' => false,
        ]);

        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson("/api/pppoe-subscribers/{$subscriber->id}/renew")
            ->assertOk()
            ->assertJsonPath('data.is_currently_active', true);

        $this->assertDatabaseHas('payments', ['pppoe_subscriber_id' => $subscriber->id, 'provider' => 'pppoe_manual']);
    }

    public function test_a_tenant_admin_cannot_renew_another_tenants_pppoe_subscriber(): void
    {
        [$tenantOne] = $this->fixture('Tenant One', 'Shop One');
        [$tenantTwo, $shopTwo, $packageTwo] = $this->fixture('Tenant Two', 'Shop Two');
        $subscriber = PppoeSubscriber::create([
            'shop_id' => $shopTwo->id, 'package_id' => $packageTwo->id, 'username' => 'other-tenant-sub', 'password' => 'secret123',
            'starts_at' => now(), 'expires_at' => now()->addMonth(), 'is_active' => true,
        ]);
        $user = User::factory()->create(['tenant_id' => $tenantOne->id, 'role' => 'tenant_admin', 'is_active' => true]);
        $token = $user->createToken('Test Device')->plainTextToken;

        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson("/api/pppoe-subscribers/{$subscriber->id}/renew")
            ->assertForbidden();
    }

    public function test_staff_without_pppoe_permission_cannot_reach_the_api(): void
    {
        [$tenant, $shop] = $this->fixture();
        $staff = User::factory()->create([
            'tenant_id' => $tenant->id,
            'role' => 'tenant_staff',
            'is_active' => true,
            'permissions' => ['vouchers'],
        ]);
        $token = $staff->createToken('Test Device')->plainTextToken;

        $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson('/api/pppoe-subscribers')
            ->assertForbidden();
    }

    public function test_packages_endpoint_only_returns_pppoe_and_both_service_type_packages(): void
    {
        [$tenant, $shop, $pppoePackage] = $this->fixture();
        Package::create([
            'shop_id' => $shop->id, 'name' => 'Hotspot Only', 'service_type' => 'hotspot',
            'price' => 500, 'currency' => 'NGN', 'limit_uptime_seconds' => 3600, 'speed_limit_profile' => '2M/2M', 'is_active' => true,
        ]);
        Package::create([
            'shop_id' => $shop->id, 'name' => 'Both', 'service_type' => 'both',
            'price' => 8000, 'currency' => 'NGN', 'limit_uptime_seconds' => 2592000, 'speed_limit_profile' => '8M/8M', 'is_active' => true,
        ]);
        $user = User::factory()->create(['tenant_id' => $tenant->id, 'role' => 'tenant_admin', 'is_active' => true]);
        $token = $user->createToken('Test Device')->plainTextToken;

        $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson("/api/pppoe-subscribers/packages?shop_id={$shop->id}")
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonFragment(['name' => $pppoePackage->name])
            ->assertJsonFragment(['name' => 'Both'])
            ->assertJsonMissing(['name' => 'Hotspot Only']);
    }

    public function test_packages_endpoint_rejects_another_tenants_shop(): void
    {
        [, $shopOne] = $this->fixture('Tenant One', 'Shop One');
        [$tenantTwo] = $this->fixture('Tenant Two', 'Shop Two');
        $user = User::factory()->create(['tenant_id' => $tenantTwo->id, 'role' => 'tenant_admin', 'is_active' => true]);
        $token = $user->createToken('Test Device')->plainTextToken;

        $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson("/api/pppoe-subscribers/packages?shop_id={$shopOne->id}")
            ->assertForbidden();
    }

    public function test_staff_with_pppoe_permission_can_list_and_create(): void
    {
        [$tenant, $shop, $package] = $this->fixture();
        $staff = User::factory()->create([
            'tenant_id' => $tenant->id,
            'role' => 'tenant_staff',
            'is_active' => true,
            'permissions' => ['pppoe'],
        ]);
        $token = $staff->createToken('Test Device')->plainTextToken;

        $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson('/api/pppoe-subscribers')
            ->assertOk();

        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson('/api/pppoe-subscribers', [
                'shop_id' => $shop->id,
                'package_id' => $package->id,
                'username' => 'staff-created-sub',
                'password' => 'secret123',
            ])
            ->assertStatus(201);
    }
}
