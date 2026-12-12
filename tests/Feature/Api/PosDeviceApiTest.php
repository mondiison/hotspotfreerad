<?php

namespace Tests\Feature\Api;

use App\Models\Package;
use App\Models\PosDevice;
use App\Models\Shop;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * "another gap left... POS devices" (2026-12-12) -- mirrors
 * PppoeSubscriberApiTest's own shape for the POS sibling of its mobile
 * API coverage.
 */
class PosDeviceApiTest extends TestCase
{
    use RefreshDatabase;

    private function fixture(string $tenantName = 'Demo Tenant', string $shopName = 'Demo Shop'): array
    {
        $tenant = Tenant::create(['company_name' => $tenantName, 'owner_email' => fake()->unique()->safeEmail()]);
        $shop = Shop::create(['tenant_id' => $tenant->id, 'name' => $shopName]);
        $package = Package::create([
            'shop_id' => $shop->id, 'name' => 'POS Monthly', 'service_type' => 'hotspot',
            'price' => 1500, 'currency' => 'NGN', 'limit_uptime_seconds' => 2592000, 'speed_limit_profile' => '2M/2M', 'is_active' => true,
        ]);

        return [$tenant, $shop, $package];
    }

    public function test_tenant_admin_can_list_and_create_a_pos_device(): void
    {
        [$tenant, $shop, $package] = $this->fixture();
        $user = User::factory()->create(['tenant_id' => $tenant->id, 'role' => 'tenant_admin', 'is_active' => true]);
        $token = $user->createToken('Test Device')->plainTextToken;

        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson('/api/pos-devices', [
                'shop_id' => $shop->id,
                'package_id' => $package->id,
                'device_name' => 'Till 1',
                'mac_address' => 'AA:BB:CC:DD:EE:01',
                'owner_name' => 'Chidi',
                'is_active' => true,
            ])
            ->assertStatus(201)
            ->assertJsonPath('data.device_name', 'Till 1')
            ->assertJsonPath('data.is_currently_active', true);

        $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson('/api/pos-devices')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.device_name', 'Till 1');

        $this->assertDatabaseHas('radcheck', ['username' => 'AA:BB:CC:DD:EE:01', 'attribute' => 'Cleartext-Password']);
    }

    public function test_pos_devices_can_be_filtered_by_status(): void
    {
        [$tenant, $shop, $package] = $this->fixture();
        $user = User::factory()->create(['tenant_id' => $tenant->id, 'role' => 'tenant_admin', 'is_active' => true]);
        $token = $user->createToken('Test Device')->plainTextToken;

        PosDevice::create([
            'shop_id' => $shop->id, 'package_id' => $package->id, 'device_name' => 'Active Till', 'mac_address' => 'AA:BB:CC:DD:EE:02',
            'starts_at' => now(), 'expires_at' => now()->addMonth(), 'is_active' => true,
        ]);
        PosDevice::create([
            'shop_id' => $shop->id, 'package_id' => $package->id, 'device_name' => 'Expired Till', 'mac_address' => 'AA:BB:CC:DD:EE:03',
            'starts_at' => now()->subMonths(2), 'expires_at' => now()->subMonth(), 'is_active' => true,
        ]);

        $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson('/api/pos-devices?status=expired')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.device_name', 'Expired Till');
    }

    public function test_tenant_admin_can_renew_a_pos_device(): void
    {
        [$tenant, $shop, $package] = $this->fixture();
        $user = User::factory()->create(['tenant_id' => $tenant->id, 'role' => 'tenant_admin', 'is_active' => true]);
        $token = $user->createToken('Test Device')->plainTextToken;

        $device = PosDevice::create([
            'shop_id' => $shop->id, 'package_id' => $package->id, 'device_name' => 'Renew Till', 'mac_address' => 'AA:BB:CC:DD:EE:04',
            'starts_at' => now()->subMonths(2), 'expires_at' => now()->subMonth(), 'is_active' => false,
        ]);

        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson("/api/pos-devices/{$device->id}/renew")
            ->assertOk()
            ->assertJsonPath('data.is_currently_active', true);

        $this->assertDatabaseHas('payments', ['pos_device_id' => $device->id, 'provider' => 'pos_manual']);
    }

    public function test_a_tenant_admin_cannot_renew_another_tenants_pos_device(): void
    {
        [$tenantOne] = $this->fixture('Tenant One', 'Shop One');
        [$tenantTwo, $shopTwo, $packageTwo] = $this->fixture('Tenant Two', 'Shop Two');
        $device = PosDevice::create([
            'shop_id' => $shopTwo->id, 'package_id' => $packageTwo->id, 'device_name' => 'Other Till', 'mac_address' => 'AA:BB:CC:DD:EE:05',
            'starts_at' => now(), 'expires_at' => now()->addMonth(), 'is_active' => true,
        ]);
        $user = User::factory()->create(['tenant_id' => $tenantOne->id, 'role' => 'tenant_admin', 'is_active' => true]);
        $token = $user->createToken('Test Device')->plainTextToken;

        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson("/api/pos-devices/{$device->id}/renew")
            ->assertForbidden();
    }

    public function test_staff_without_pos_permission_cannot_reach_the_api(): void
    {
        [$tenant] = $this->fixture();
        $staff = User::factory()->create([
            'tenant_id' => $tenant->id,
            'role' => 'tenant_staff',
            'is_active' => true,
            'permissions' => ['vouchers'],
        ]);
        $token = $staff->createToken('Test Device')->plainTextToken;

        $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson('/api/pos-devices')
            ->assertForbidden();
    }

    public function test_staff_with_pos_permission_can_list_and_create(): void
    {
        [$tenant, $shop, $package] = $this->fixture();
        $staff = User::factory()->create([
            'tenant_id' => $tenant->id,
            'role' => 'tenant_staff',
            'is_active' => true,
            'permissions' => ['pos'],
        ]);
        $token = $staff->createToken('Test Device')->plainTextToken;

        $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson('/api/pos-devices')
            ->assertOk();

        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson('/api/pos-devices', [
                'shop_id' => $shop->id,
                'package_id' => $package->id,
                'device_name' => 'Staff Till',
                'mac_address' => 'AA:BB:CC:DD:EE:06',
            ])
            ->assertStatus(201);
    }
}
