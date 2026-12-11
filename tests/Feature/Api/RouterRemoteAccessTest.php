<?php

namespace Tests\Feature\Api;

use App\Models\Router;
use App\Models\Shop;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Mobile "remote access" feature (2026-11-18): hands tenant_admin the
 * router's tunnel IP plus a dedicated, read-only RouterOS login for their
 * own Winbox/SSH/WebFig client, and a narrow SSID-change action -- the
 * one genuinely safe write this feature offers, pushed server-side over
 * the existing mmsradius-api connection rather than the viewer account.
 */
class RouterRemoteAccessTest extends TestCase
{
    use RefreshDatabase;

    public function test_tenant_admin_can_list_their_own_routers(): void
    {
        $tenant = Tenant::create(['company_name' => 'Demo Tenant', 'owner_email' => fake()->unique()->safeEmail()]);
        $shop = Shop::create(['tenant_id' => $tenant->id, 'name' => 'Demo Shop']);
        $router = Router::create([
            'shop_id' => $shop->id,
            'name' => 'Demo Router',
            'nas_identifier' => 'demo-router',
            'wireguard_internal_ip' => '10.8.0.70',
            'shared_secret' => 'radius-secret',
        ]);
        $otherTenant = Tenant::create(['company_name' => 'Other Tenant', 'owner_email' => fake()->unique()->safeEmail()]);
        $otherShop = Shop::create(['tenant_id' => $otherTenant->id, 'name' => 'Other Shop']);
        Router::create([
            'shop_id' => $otherShop->id,
            'name' => 'Not mine',
            'nas_identifier' => 'other-router',
            'wireguard_internal_ip' => '10.8.0.71',
            'shared_secret' => 'radius-secret',
        ]);

        $user = $this->tenantAdmin($tenant);
        $token = $user->createToken('Test Device')->plainTextToken;

        $response = $this->withHeader('Authorization', "Bearer {$token}")->getJson('/api/routers');

        $response->assertOk()->assertJsonCount(1, 'data');
        $this->assertSame($router->id, $response->json('data.0.id'));
        $this->assertSame('Demo Shop', $response->json('data.0.shop_name'));
        // The listing never exposes any secret field.
        $response->assertJsonMissingPath('data.0.api_password');
        $response->assertJsonMissingPath('data.0.viewer_password');
    }

    /**
     * 2026-12-11, direct request ("no router details expose to clients or
     * tenants"): this endpoint is now super_admin-only -- these three tests
     * switched from tenant_admin to super_admin to keep exercising the
     * happy path, and a new test below confirms tenant_admin is now
     * forbidden outright, regardless of which tenant owns the router.
     */
    public function test_super_admin_can_reveal_remote_access_credentials_generating_them_on_first_use(): void
    {
        $tenant = Tenant::create(['company_name' => 'Demo Tenant', 'owner_email' => fake()->unique()->safeEmail()]);
        $shop = Shop::create(['tenant_id' => $tenant->id, 'name' => 'Demo Shop']);
        $router = Router::create([
            'shop_id' => $shop->id,
            'name' => 'Demo Router',
            'nas_identifier' => 'demo-router',
            'wireguard_internal_ip' => '10.8.0.72',
            'shared_secret' => 'radius-secret',
        ]);
        // Simulates a router created before this feature existed -- the
        // model's creating() hook already backfills this on every new
        // Router::create() call, so this test needs to force the
        // pre-feature state to actually exercise ensureViewerCredentials().
        $router->forceFill(['viewer_username' => null, 'viewer_password' => null])->save();

        $user = $this->superAdmin();
        $token = $user->createToken('Test Device')->plainTextToken;

        $response = $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson("/api/routers/{$router->id}/credentials");

        $response->assertOk()
            ->assertJsonPath('wireguard_ip', '10.8.0.72')
            ->assertJsonPath('winbox_port', Router::VIEWER_WINBOX_PORT)
            ->assertJsonPath('ssh_port', Router::VIEWER_SSH_PORT)
            ->assertJsonPath('username', Router::VIEWER_USERNAME);

        $router->refresh();
        $this->assertNotNull($router->viewer_password);
        $this->assertSame($router->viewer_password, $response->json('password'));

        $this->assertDatabaseHas('security_activities', [
            'user_id' => $user->id,
            'action' => 'router_remote_credentials_viewed',
        ]);
    }

    public function test_credentials_include_a_public_ssh_address_only_when_the_forward_feature_is_enabled(): void
    {
        config(['services.wireguard.manage_ssh_forwards' => false, 'services.wireguard.endpoint_host' => '203.0.113.20']);
        $tenant = Tenant::create(['company_name' => 'Demo Tenant', 'owner_email' => fake()->unique()->safeEmail()]);
        $shop = Shop::create(['tenant_id' => $tenant->id, 'name' => 'Demo Shop']);
        $router = Router::create([
            'shop_id' => $shop->id,
            'name' => 'Demo Router',
            'nas_identifier' => 'demo-router',
            'wireguard_internal_ip' => '10.8.0.81',
            'shared_secret' => 'radius-secret',
        ]);
        $user = $this->superAdmin();
        $token = $user->createToken('Test Device')->plainTextToken;

        $disabled = $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson("/api/routers/{$router->id}/credentials")->assertOk();
        $this->assertNull($disabled->json('public_ssh'));

        config(['services.wireguard.manage_ssh_forwards' => true]);

        $enabled = $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson("/api/routers/{$router->id}/credentials")->assertOk();
        $this->assertSame(['host' => '203.0.113.20', 'port' => $router->refresh()->remote_ssh_port], $enabled->json('public_ssh'));
    }

    public function test_revealing_credentials_twice_does_not_change_an_already_generated_password(): void
    {
        $tenant = Tenant::create(['company_name' => 'Demo Tenant', 'owner_email' => fake()->unique()->safeEmail()]);
        $shop = Shop::create(['tenant_id' => $tenant->id, 'name' => 'Demo Shop']);
        $router = Router::create([
            'shop_id' => $shop->id,
            'name' => 'Demo Router',
            'nas_identifier' => 'demo-router',
            'wireguard_internal_ip' => '10.8.0.73',
            'shared_secret' => 'radius-secret',
        ]);
        $user = $this->superAdmin();
        $token = $user->createToken('Test Device')->plainTextToken;

        $first = $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson("/api/routers/{$router->id}/credentials")->json('password');
        $second = $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson("/api/routers/{$router->id}/credentials")->json('password');

        $this->assertSame($first, $second);
    }

    public function test_tenant_staff_cannot_reveal_credentials_regardless_of_permissions(): void
    {
        $tenant = Tenant::create(['company_name' => 'Demo Tenant', 'owner_email' => fake()->unique()->safeEmail()]);
        $shop = Shop::create(['tenant_id' => $tenant->id, 'name' => 'Demo Shop']);
        $router = Router::create([
            'shop_id' => $shop->id,
            'name' => 'Demo Router',
            'nas_identifier' => 'demo-router',
            'wireguard_internal_ip' => '10.8.0.74',
            'shared_secret' => 'radius-secret',
        ]);
        $router->forceFill(['viewer_username' => null, 'viewer_password' => null])->save();
        $staff = User::factory()->create([
            'tenant_id' => $tenant->id,
            'role' => 'tenant_staff',
            'permissions' => ['routers'],
            'is_active' => true,
        ]);
        $token = $staff->createToken('Test Device')->plainTextToken;

        $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson("/api/routers/{$router->id}/credentials")
            ->assertForbidden();

        $this->assertNull($router->refresh()->viewer_password);
    }

    /**
     * 2026-12-11: tenant_admin is now forbidden from this endpoint
     * outright, regardless of whether the router even belongs to their own
     * tenant -- the old version of this test only proved the narrower,
     * now-superseded cross-tenant case.
     */
    public function test_tenant_admin_cannot_reveal_credentials_at_all(): void
    {
        $tenant = Tenant::create(['company_name' => 'Demo Tenant', 'owner_email' => fake()->unique()->safeEmail()]);
        $shop = Shop::create(['tenant_id' => $tenant->id, 'name' => 'Demo Shop']);
        $router = Router::create([
            'shop_id' => $shop->id,
            'name' => 'Own Router',
            'nas_identifier' => 'own-router',
            'wireguard_internal_ip' => '10.8.0.75',
            'shared_secret' => 'radius-secret',
        ]);
        $user = $this->tenantAdmin($tenant);
        $token = $user->createToken('Test Device')->plainTextToken;

        $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson("/api/routers/{$router->id}/credentials")
            ->assertForbidden();
    }

    public function test_updating_ssid_reports_a_clear_error_when_router_is_unreachable(): void
    {
        $tenant = Tenant::create(['company_name' => 'Demo Tenant', 'owner_email' => fake()->unique()->safeEmail()]);
        $shop = Shop::create(['tenant_id' => $tenant->id, 'name' => 'Demo Shop']);
        $router = Router::create([
            'shop_id' => $shop->id,
            'name' => 'Demo Router',
            'nas_identifier' => 'demo-router',
            'wireguard_internal_ip' => '10.8.0.76',
            'shared_secret' => 'radius-secret',
            // Must actually have built-in Wi-Fi enabled, or the new
            // enable_builtin_wifi gate (see the dedicated test below)
            // short-circuits before ever reaching applySsid() -- this
            // test is specifically about the unreachable-router path.
            'provisioning_settings' => ['enable_builtin_wifi' => true],
        ]);
        $user = $this->tenantAdmin($tenant);
        $token = $user->createToken('Test Device')->plainTextToken;

        $response = $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson("/api/routers/{$router->id}/ssid", ['ssid' => 'New Shop Wi-Fi']);

        $response->assertOk()->assertJsonPath('success', false);
        $this->assertNotNull($response->json('error'));
    }

    public function test_updating_ssid_is_rejected_with_a_clear_message_when_the_router_has_no_builtin_wifi(): void
    {
        $tenant = Tenant::create(['company_name' => 'Demo Tenant', 'owner_email' => fake()->unique()->safeEmail()]);
        $shop = Shop::create(['tenant_id' => $tenant->id, 'name' => 'Demo Shop']);
        $router = Router::create([
            'shop_id' => $shop->id,
            'name' => 'Demo Router',
            'nas_identifier' => 'demo-router',
            'wireguard_internal_ip' => '10.8.0.78',
            'shared_secret' => 'radius-secret',
        ]);
        $user = $this->tenantAdmin($tenant);
        $token = $user->createToken('Test Device')->plainTextToken;

        $response = $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson("/api/routers/{$router->id}/ssid", ['ssid' => 'New Shop Wi-Fi']);

        $response->assertOk()
            ->assertJsonPath('success', false)
            ->assertJsonPath('error', 'This router has no built-in Wi-Fi enabled, so there is no SSID to change.');
    }

    public function test_router_listing_reports_whether_builtin_wifi_is_enabled(): void
    {
        $tenant = Tenant::create(['company_name' => 'Demo Tenant', 'owner_email' => fake()->unique()->safeEmail()]);
        $shop = Shop::create(['tenant_id' => $tenant->id, 'name' => 'Demo Shop']);
        Router::create([
            'shop_id' => $shop->id,
            'name' => 'Wifi Router',
            'nas_identifier' => 'wifi-router',
            'wireguard_internal_ip' => '10.8.0.79',
            'shared_secret' => 'radius-secret',
            'provisioning_settings' => ['enable_builtin_wifi' => true],
        ]);
        Router::create([
            'shop_id' => $shop->id,
            'name' => 'No Wifi Router',
            'nas_identifier' => 'no-wifi-router',
            'wireguard_internal_ip' => '10.8.0.80',
            'shared_secret' => 'radius-secret',
        ]);
        $user = $this->tenantAdmin($tenant);
        $token = $user->createToken('Test Device')->plainTextToken;

        $response = $this->withHeader('Authorization', "Bearer {$token}")->getJson('/api/routers')->assertOk();

        $byName = collect($response->json('data'))->keyBy('name');
        $this->assertTrue($byName['Wifi Router']['has_builtin_wifi']);
        $this->assertFalse($byName['No Wifi Router']['has_builtin_wifi']);
    }

    public function test_updating_ssid_requires_a_value(): void
    {
        $tenant = Tenant::create(['company_name' => 'Demo Tenant', 'owner_email' => fake()->unique()->safeEmail()]);
        $shop = Shop::create(['tenant_id' => $tenant->id, 'name' => 'Demo Shop']);
        $router = Router::create([
            'shop_id' => $shop->id,
            'name' => 'Demo Router',
            'nas_identifier' => 'demo-router',
            'wireguard_internal_ip' => '10.8.0.77',
            'shared_secret' => 'radius-secret',
        ]);
        $user = $this->tenantAdmin($tenant);
        $token = $user->createToken('Test Device')->plainTextToken;

        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson("/api/routers/{$router->id}/ssid", ['ssid' => ''])
            ->assertStatus(422);
    }

    private function tenantAdmin(Tenant $tenant): User
    {
        return User::factory()->create([
            'tenant_id' => $tenant->id,
            'role' => 'tenant_admin',
            'is_active' => true,
        ]);
    }

    private function superAdmin(): User
    {
        return User::factory()->create([
            'role' => 'super_admin',
            'is_active' => true,
        ]);
    }
}
