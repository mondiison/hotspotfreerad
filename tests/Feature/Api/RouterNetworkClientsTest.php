<?php

namespace Tests\Feature\Api;

use App\Models\BillingPlan;
use App\Models\Package;
use App\Models\PosDevice;
use App\Models\PppoeSubscriber;
use App\Models\Router;
use App\Models\Shop;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Models\TenantBillingSubscription;
use App\Models\TrustedWifiDevice;
use App\Models\User;
use App\Services\RouterOsConnectionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * "Under router We should be able to see no of clients connected to
 * management network and hotspot or pppoe/pos/staff base on the tenant
 * plans. when the stat is clicked it should also pull list/details of the
 * devices" (2026-12-12).
 */
class RouterNetworkClientsTest extends TestCase
{
    use RefreshDatabase;

    private function fixture(): array
    {
        $tenant = Tenant::create(['company_name' => 'Demo ISP', 'owner_email' => fake()->unique()->safeEmail()]);
        $shop = Shop::create(['tenant_id' => $tenant->id, 'name' => 'Demo Shop']);

        $plan = BillingPlan::create([
            'name' => 'Growth',
            'slug' => 'growth-'.$tenant->id,
            'monthly_price' => 10000,
            'currency' => 'NGN',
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

        $router = Router::create([
            'shop_id' => $shop->id,
            'name' => 'Test Router',
            'nas_identifier' => 'test-router',
            'wireguard_internal_ip' => '10.8.0.70',
            'shared_secret' => 'radius-secret',
            'provisioning_settings' => [
                'enable_staff' => true,
                'enable_pos' => true,
                'enable_pppoe' => true,
            ],
        ]);

        $user = User::factory()->create(['tenant_id' => $tenant->id, 'role' => 'tenant_admin', 'is_active' => true]);

        return [$tenant, $shop, $router, $user];
    }

    private function openSession(Router $router, string $username): void
    {
        DB::table('radacct')->insert([
            'acctsessionid' => 'session-'.$username,
            'acctuniqueid' => 'unique-'.$username,
            'username' => $username,
            'nasipaddress' => $router->wireguard_internal_ip,
            'acctstarttime' => now()->subMinutes(5),
            'acctupdatetime' => now()->subMinute(),
            'acctstoptime' => null,
            'acctinputoctets' => 1000,
            'acctoutputoctets' => 2000,
        ]);
    }

    public function test_summary_classifies_each_open_session_by_its_own_network(): void
    {
        [$tenant, $shop, $router, $user] = $this->fixture();

        $hotspotPackage = Package::create([
            'shop_id' => $shop->id, 'name' => 'Daily', 'service_type' => 'hotspot',
            'price' => 500, 'currency' => 'NGN', 'limit_uptime_seconds' => 86400, 'speed_limit_profile' => '2M/2M', 'is_active' => true,
        ]);
        $posPackage = Package::create([
            'shop_id' => $shop->id, 'name' => 'POS', 'service_type' => 'pos',
            'price' => 1000, 'currency' => 'NGN', 'limit_uptime_seconds' => 2592000, 'speed_limit_profile' => '5M/5M', 'is_active' => true,
        ]);
        $pppoePackage = Package::create([
            'shop_id' => $shop->id, 'name' => 'PPPoE', 'service_type' => 'pppoe',
            'price' => 12000, 'currency' => 'NGN', 'limit_uptime_seconds' => 2592000, 'speed_limit_profile' => '10M/10M', 'is_active' => true,
        ]);

        Subscription::create([
            'shop_id' => $shop->id, 'package_id' => $hotspotPackage->id, 'mac_address' => 'AA:AA:AA:AA:AA:01',
            'starts_at' => now(), 'expires_at' => now()->addDay(),
        ]);
        TrustedWifiDevice::create([
            'shop_id' => $shop->id, 'network' => 'staff', 'device_name' => 'Till Laptop', 'mac_address' => 'AA:AA:AA:AA:AA:02',
        ]);
        TrustedWifiDevice::create([
            'shop_id' => $shop->id, 'network' => 'mgmt', 'device_name' => 'Admin Phone', 'mac_address' => 'AA:AA:AA:AA:AA:03',
        ]);
        PosDevice::create([
            'shop_id' => $shop->id, 'package_id' => $posPackage->id, 'device_name' => 'Till 1', 'mac_address' => 'AA:AA:AA:AA:AA:04',
        ]);
        PppoeSubscriber::create([
            'shop_id' => $shop->id, 'package_id' => $pppoePackage->id, 'username' => 'pppoe-user-1', 'password' => 'secret123',
        ]);

        foreach (['AA:AA:AA:AA:AA:01', 'AA:AA:AA:AA:AA:02', 'AA:AA:AA:AA:AA:03', 'AA:AA:AA:AA:AA:04', 'pppoe-user-1'] as $username) {
            $this->openSession($router, $username);
        }

        $token = $user->createToken('Test Device')->plainTextToken;

        $response = $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson("/api/routers/{$router->id}/network-clients")
            ->assertOk();

        $networks = $response->json('networks');
        $this->assertSame(1, $networks['mgmt']['count']);
        $this->assertSame(1, $networks['hotspot']['count']);
        $this->assertSame(1, $networks['staff']['count']);
        $this->assertSame(1, $networks['pos']['count']);
        $this->assertSame(1, $networks['pppoe']['count']);
        $this->assertTrue($networks['mgmt']['enabled']);
        $this->assertTrue($networks['hotspot']['enabled']);
        $this->assertTrue($networks['staff']['enabled']);
        $this->assertTrue($networks['pos']['enabled']);
        $this->assertTrue($networks['pppoe']['enabled']);
    }

    public function test_summary_marks_a_network_disabled_when_the_router_toggle_is_off(): void
    {
        [$tenant, $shop, , $user] = $this->fixture();
        $router = Router::create([
            'shop_id' => $shop->id,
            'name' => 'No PPPoE Router',
            'nas_identifier' => 'no-pppoe-router',
            'wireguard_internal_ip' => '10.8.0.71',
            'shared_secret' => 'radius-secret',
            'provisioning_settings' => ['enable_staff' => false, 'enable_pos' => false, 'enable_pppoe' => false],
        ]);
        $token = $user->createToken('Test Device')->plainTextToken;

        $response = $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson("/api/routers/{$router->id}/network-clients")
            ->assertOk();

        $networks = $response->json('networks');
        $this->assertFalse($networks['staff']['enabled']);
        $this->assertFalse($networks['pos']['enabled']);
        $this->assertFalse($networks['pppoe']['enabled']);
        $this->assertTrue($networks['mgmt']['enabled']);
        $this->assertTrue($networks['hotspot']['enabled']);
    }

    public function test_summary_marks_a_network_disabled_when_the_tenant_plan_does_not_support_it(): void
    {
        [$tenant, $shop, $router, $user] = $this->fixture();
        $tenant->currentBillingSubscription->billingPlan->update(['supports_pos' => false]);

        $posPackage = Package::create([
            'shop_id' => $shop->id, 'name' => 'POS', 'service_type' => 'pos',
            'price' => 1000, 'currency' => 'NGN', 'limit_uptime_seconds' => 2592000, 'speed_limit_profile' => '5M/5M', 'is_active' => true,
        ]);
        PosDevice::create([
            'shop_id' => $shop->id, 'package_id' => $posPackage->id, 'device_name' => 'Till 1', 'mac_address' => 'AA:AA:AA:AA:AA:04',
        ]);
        $this->openSession($router, 'AA:AA:AA:AA:AA:04');

        $token = $user->createToken('Test Device')->plainTextToken;

        $response = $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson("/api/routers/{$router->id}/network-clients")
            ->assertOk();

        $networks = $response->json('networks');
        $this->assertFalse($networks['pos']['enabled']);
        // The device IS still connected, but the tile reports 0, not a
        // misleading real count the tenant's plan doesn't entitle them to
        // see broken down.
        $this->assertSame(0, $networks['pos']['count']);
    }

    public function test_devices_endpoint_returns_connection_details_for_one_network(): void
    {
        [$tenant, $shop, $router, $user] = $this->fixture();
        TrustedWifiDevice::create([
            'shop_id' => $shop->id, 'network' => 'staff', 'device_name' => 'Till Laptop', 'owner_name' => 'Chidi', 'mac_address' => 'AA:AA:AA:AA:AA:02',
        ]);
        $this->openSession($router, 'AA:AA:AA:AA:AA:02');
        $token = $user->createToken('Test Device')->plainTextToken;

        $response = $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson("/api/routers/{$router->id}/network-clients/staff")
            ->assertOk();

        $devices = $response->json('devices');
        $this->assertCount(1, $devices);
        $this->assertSame('AA:AA:AA:AA:AA:02', $devices[0]['identifier']);
        $this->assertSame('Till Laptop', $devices[0]['name']);
        $this->assertSame('Chidi', $devices[0]['owner_name']);
        $this->assertSame(3000, $devices[0]['total_bytes']);
        $this->assertNotNull($devices[0]['connected_since']);
    }

    public function test_devices_endpoint_rejects_an_unknown_network_key(): void
    {
        [, , $router, $user] = $this->fixture();
        $token = $user->createToken('Test Device')->plainTextToken;

        $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson("/api/routers/{$router->id}/network-clients/not-a-real-network")
            ->assertStatus(422);
    }

    public function test_a_tenant_admin_cannot_view_another_tenants_router_network_clients(): void
    {
        [, , $router] = $this->fixture();
        $tenantTwo = Tenant::create(['company_name' => 'Other ISP', 'owner_email' => fake()->unique()->safeEmail()]);
        $otherUser = User::factory()->create(['tenant_id' => $tenantTwo->id, 'role' => 'tenant_admin', 'is_active' => true]);
        $token = $otherUser->createToken('Test Device')->plainTextToken;

        $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson("/api/routers/{$router->id}/network-clients")
            ->assertForbidden();
    }

    public function test_unregistered_devices_lists_pos_leases_not_yet_registered(): void
    {
        [, $shop, $router, $user] = $this->fixture();
        $package = Package::create([
            'shop_id' => $shop->id, 'name' => 'POS', 'service_type' => 'hotspot',
            'price' => 1000, 'currency' => 'NGN', 'limit_uptime_seconds' => 2592000, 'speed_limit_profile' => '5M/5M', 'is_active' => true,
        ]);
        PosDevice::create([
            'shop_id' => $shop->id, 'package_id' => $package->id, 'device_name' => 'Till 1', 'mac_address' => 'AA:AA:AA:AA:AA:04',
        ]);

        $this->mock(RouterOsConnectionService::class, function ($mock): void {
            $mock->shouldReceive('dhcpLeases')->with(\Mockery::any(), 'dhcp-pos')->andReturn([
                'success' => true,
                'leases' => [
                    ['mac_address' => 'aa:aa:aa:aa:aa:04', 'ip_address' => '192.168.40.10', 'hostname' => 'till-1', 'status' => 'bound', 'last_seen' => null, 'server' => 'dhcp-pos'],
                    ['mac_address' => 'BB:BB:BB:BB:BB:05', 'ip_address' => '192.168.40.11', 'hostname' => 'new-pos', 'status' => 'bound', 'last_seen' => null, 'server' => 'dhcp-pos'],
                ],
            ]);
        });

        $token = $user->createToken('Test Device')->plainTextToken;

        $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson("/api/routers/{$router->id}/unregistered-devices/pos")
            ->assertOk()
            ->assertJsonPath('shop_id', $shop->id)
            ->assertJsonCount(1, 'devices')
            ->assertJsonPath('devices.0.mac_address', 'BB:BB:BB:BB:BB:05')
            ->assertJsonPath('devices.0.hostname', 'new-pos')
            ->assertJsonPath('error', null);
    }

    public function test_unregistered_devices_reports_an_unreachable_router_plainly(): void
    {
        [, , $router, $user] = $this->fixture();

        $this->mock(RouterOsConnectionService::class, function ($mock): void {
            $mock->shouldReceive('dhcpLeases')->andReturn(['success' => false, 'error' => 'timeout']);
        });

        $token = $user->createToken('Test Device')->plainTextToken;

        $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson("/api/routers/{$router->id}/unregistered-devices/pos")
            ->assertOk()
            ->assertJsonCount(0, 'devices')
            ->assertJsonPath('error', fn ($error) => str_contains($error, 'Could not read'));

        $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson("/api/routers/{$router->id}/unregistered-devices/hotspot")
            ->assertUnprocessable();
    }
}
