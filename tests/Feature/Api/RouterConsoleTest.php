<?php

namespace Tests\Feature\Api;

use App\Models\Router;
use App\Models\RouterMetricSample;
use App\Models\Shop;
use App\Models\Tenant;
use App\Models\User;
use App\Services\RouterOsConnectionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * 2026-12-11, mobile wizard fine-tuning pass: management Wi-Fi SSID/password
 * editing from the phone, the direct sibling of the hotspot SSID endpoint
 * that already shipped 2026-11-18 (that one has no dedicated test file
 * either -- there is no mocking infrastructure anywhere in this codebase
 * for a RouterOS API *success* response, matching every other freshly-added
 * live-API method's honest test-coverage limitation documented elsewhere).
 * This covers the one thing that IS fully testable without a live router:
 * the "management Wi-Fi isn't even enabled" guard short-circuiting before
 * any RouterOS call is attempted at all.
 */
class RouterConsoleTest extends TestCase
{
    use RefreshDatabase;

    private function fixture(): array
    {
        $tenant = Tenant::create(['company_name' => 'Demo ISP', 'owner_email' => fake()->unique()->safeEmail()]);
        $shop = Shop::create(['tenant_id' => $tenant->id, 'name' => 'Demo Shop']);

        return [$tenant, $shop];
    }

    private function tenantAdmin(Tenant $tenant): User
    {
        return User::factory()->create([
            'tenant_id' => $tenant->id,
            'role' => 'tenant_admin',
            'is_active' => true,
        ]);
    }

    public function test_mgmt_ssid_update_is_rejected_when_management_wifi_is_disabled(): void
    {
        [$tenant, $shop] = $this->fixture();
        $user = $this->tenantAdmin($tenant);
        $router = Router::create([
            'shop_id' => $shop->id,
            'name' => 'Test Router',
            'nas_identifier' => 'test-router',
            'wireguard_internal_ip' => '10.8.0.50',
            'shared_secret' => 'radius-secret',
            'provisioning_settings' => ['enable_builtin_wifi' => true, 'enable_mgmt_wifi' => false],
        ]);
        $token = $user->createToken('Test Device')->plainTextToken;

        $this->mock(RouterOsConnectionService::class, function ($mock): void {
            $mock->shouldNotReceive('applyMgmtSsid');
        });

        $response = $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson("/api/routers/{$router->id}/mgmt-ssid", ['ssid' => 'New Mgmt SSID']);

        $response->assertOk()->assertJsonPath('success', false);
    }

    public function test_mgmt_wifi_password_update_is_rejected_when_builtin_wifi_is_disabled(): void
    {
        [$tenant, $shop] = $this->fixture();
        $user = $this->tenantAdmin($tenant);
        $router = Router::create([
            'shop_id' => $shop->id,
            'name' => 'Test Router',
            'nas_identifier' => 'test-router-2',
            'wireguard_internal_ip' => '10.8.0.51',
            'shared_secret' => 'radius-secret',
            'provisioning_settings' => ['enable_builtin_wifi' => false, 'enable_mgmt_wifi' => true],
        ]);
        $token = $user->createToken('Test Device')->plainTextToken;

        $this->mock(RouterOsConnectionService::class, function ($mock): void {
            $mock->shouldNotReceive('applyMgmtWifiPassword');
        });

        $response = $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson("/api/routers/{$router->id}/mgmt-wifi-password", ['password' => 'BrandNewPass1']);

        $response->assertOk()->assertJsonPath('success', false);
    }

    public function test_mgmt_ssid_update_is_attempted_when_management_wifi_is_enabled(): void
    {
        [$tenant, $shop] = $this->fixture();
        $user = $this->tenantAdmin($tenant);
        $router = Router::create([
            'shop_id' => $shop->id,
            'name' => 'Test Router',
            'nas_identifier' => 'test-router-3',
            'wireguard_internal_ip' => '10.8.0.52',
            'shared_secret' => 'radius-secret',
            'provisioning_settings' => ['enable_builtin_wifi' => true, 'enable_mgmt_wifi' => true],
        ]);
        $token = $user->createToken('Test Device')->plainTextToken;

        $this->mock(RouterOsConnectionService::class, function ($mock) use ($router): void {
            $mock->shouldReceive('applyMgmtSsid')->once()
                ->with(\Mockery::on(fn ($r) => $r->is($router)), 'New Mgmt SSID')
                ->andReturn(['success' => true, 'error' => null]);
        });

        $response = $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson("/api/routers/{$router->id}/mgmt-ssid", ['ssid' => 'New Mgmt SSID']);

        $response->assertOk()->assertJsonPath('success', true);
    }

    /**
     * 2026-12-11: RouterResource has carried last_seen_at/detected_status
     * since it was first written, but index() never actually populated
     * them -- the mobile router list's status line/icon were silently
     * rendering nulls the whole time, despite the UI already being built
     * to show real heartbeat data.
     */
    public function test_router_list_includes_populated_heartbeat_fields(): void
    {
        [$tenant, $shop] = $this->fixture();
        $user = $this->tenantAdmin($tenant);
        $router = Router::create([
            'shop_id' => $shop->id,
            'name' => 'Heartbeat Router',
            'nas_identifier' => 'heartbeat-router',
            'wireguard_internal_ip' => '10.8.0.54',
            'shared_secret' => 'radius-secret',
        ]);
        RouterMetricSample::create([
            'router_id' => $router->id,
            'sampled_at' => now()->subMinute(),
            'latency_ms' => 12,
        ]);
        $token = $user->createToken('Test Device')->plainTextToken;

        $response = $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson('/api/routers');

        $response->assertOk();
        $data = collect($response->json('data'))->firstWhere('id', $router->id);
        $this->assertNotNull($data['last_seen_at']);
        $this->assertNotNull($data['detected_status']);
    }

    /**
     * "the text field should display the current name of the wireless
     * interface, currently is blank" (2026-12-11) -- RouterResource's own
     * hotspot_ssid/mgmt_wifi_ssid/detected_board_name are plain DB reads,
     * fully testable without a live router.
     */
    public function test_router_list_includes_ssid_and_model_fields(): void
    {
        [$tenant, $shop] = $this->fixture();
        $user = $this->tenantAdmin($tenant);
        $router = Router::create([
            'shop_id' => $shop->id,
            'name' => 'SSID Router',
            'nas_identifier' => 'ssid-router',
            'wireguard_internal_ip' => '10.8.0.55',
            'shared_secret' => 'radius-secret',
            'detected_board_name' => 'hAP ax3',
            'provisioning_settings' => [
                'hotspot_ssid' => 'My Hotspot',
                'mgmt_wifi_ssid' => 'My Mgmt Wifi',
            ],
        ]);
        $token = $user->createToken('Test Device')->plainTextToken;

        $response = $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson('/api/routers');

        $response->assertOk();
        $data = collect($response->json('data'))->firstWhere('id', $router->id);
        $this->assertSame('My Hotspot', $data['hotspot_ssid']);
        $this->assertSame('My Mgmt Wifi', $data['mgmt_wifi_ssid']);
        $this->assertSame('hAP ax3', $data['detected_board_name']);
    }

    /**
     * "the first tab should [be] details of the router, resources, uptime
     * ... heart beat graphics, model, version" (2026-12-11) -- the Overview
     * tab's one data source. Only the unreachable-router path is testable
     * without a live router (matching this file's own stated limitation
     * for every other live-API method), but that's exactly the path that
     * must degrade gracefully rather than 500 or leave the screen blank.
     */
    public function test_overview_endpoint_reports_a_clear_error_for_an_unreachable_router(): void
    {
        [$tenant, $shop] = $this->fixture();
        $user = $this->tenantAdmin($tenant);
        $router = Router::create([
            'shop_id' => $shop->id,
            'name' => 'Overview Router',
            'nas_identifier' => 'overview-router',
            // Reserved documentation-only address, guaranteed unreachable.
            'wireguard_internal_ip' => '192.0.2.40',
            'shared_secret' => 'radius-secret',
            'detected_board_name' => 'hAP ax3',
        ]);
        $token = $user->createToken('Test Device')->plainTextToken;

        $response = $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson("/api/routers/{$router->id}/overview");

        $response->assertOk()
            ->assertJsonPath('board_name', 'hAP ax3')
            ->assertJsonPath('shop_name', $shop->name)
            ->assertJsonPath('resource', null);
        $this->assertNotNull($response->json('resource_error'));
    }

    /**
     * Confirmed live 2026-12-12, a real "Overview tab just spins forever"
     * report: this is the one path the unreachable-router test above never
     * exercises, and it's exactly where the real bug lived --
     * refreshRouterHealth() sets detected_status/heartbeat_latency_ms via
     * setAttribute() on $router (deliberately transient, no matching
     * column), and calling forceFill(['detected_board_name' => ...])
     * ->save() on that SAME instance afterward flushed those transient
     * attributes too, throwing a genuine "Unknown column 'detected_status'"
     * SQL error the mobile app correctly surfaced as a failed request.
     * Mocking a successful systemResource() (the same $this->mock()
     * technique RouterMetricSamplingTest's own equivalent test already
     * uses) is what actually reaches the forceFill()->save() line at all.
     */
    public function test_overview_endpoint_persists_the_detected_board_name_without_a_column_error(): void
    {
        [$tenant, $shop] = $this->fixture();
        $user = $this->tenantAdmin($tenant);
        $router = Router::create([
            'shop_id' => $shop->id,
            'name' => 'Live Overview Router',
            'nas_identifier' => 'live-overview-router',
            'wireguard_internal_ip' => '10.8.0.56',
            'shared_secret' => 'radius-secret',
        ]);

        $this->mock(RouterOsConnectionService::class, function ($mock): void {
            $mock->shouldReceive('systemResource')->andReturn([
                'success' => true,
                'cpu_percent' => 5,
                'ram_used_bytes' => 10,
                'ram_total_bytes' => 100,
                'disk_used_bytes' => 10,
                'disk_total_bytes' => 100,
                'uptime_seconds' => 3600,
                'board_name' => 'hAP ax3',
                'version' => '7.18.2 (stable)',
            ]);
        });

        $token = $user->createToken('Test Device')->plainTextToken;

        $response = $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson("/api/routers/{$router->id}/overview");

        $response->assertOk()
            ->assertJsonPath('board_name', 'hAP ax3')
            ->assertJsonPath('resource.cpu_percent', 5)
            ->assertJsonPath('resource.version', '7.18.2 (stable)');
        $this->assertSame('hAP ax3', $router->fresh()->detected_board_name);
    }

    public function test_a_tenant_admin_cannot_view_another_tenants_router_overview(): void
    {
        [$tenantOne] = $this->fixture();
        [$tenantTwo, $shopTwo] = $this->fixture();
        $otherRouter = Router::create([
            'shop_id' => $shopTwo->id,
            'name' => 'Not mine',
            'nas_identifier' => 'other-overview-router',
            'wireguard_internal_ip' => '192.0.2.41',
            'shared_secret' => 'radius-secret',
        ]);
        $user = $this->tenantAdmin($tenantOne);
        $token = $user->createToken('Test Device')->plainTextToken;

        $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson("/api/routers/{$otherRouter->id}/overview")
            ->assertForbidden();
    }

    /**
     * "where would be the best to add timeline outage graph" (2026-12-12) --
     * mirrors RouterAvailability on web, reusing the already-tested
     * RouterAvailabilityHistory::summary() directly, so this only needs to
     * prove the endpoint's own wiring (range param, scoping, JSON shape),
     * not re-derive the segment-stitching logic a second time.
     */
    public function test_availability_endpoint_reports_online_and_offline_segments(): void
    {
        [$tenant, $shop] = $this->fixture();
        $user = $this->tenantAdmin($tenant);
        $router = Router::create([
            'shop_id' => $shop->id,
            'name' => 'Availability Router',
            'nas_identifier' => 'availability-router',
            'wireguard_internal_ip' => '10.8.0.58',
            'shared_secret' => 'radius-secret',
        ]);
        // Samples within the 15-minute gap threshold so the real
        // up->down->up transitions stitch together instead of each one
        // being treated as its own isolated "no_data" gap (see
        // RouterAvailabilityHistory's own GAP_THRESHOLD_MINUTES docblock).
        RouterMetricSample::create([
            'router_id' => $router->id,
            'sampled_at' => now()->subMinutes(20),
            'latency_ms' => 10,
        ]);
        RouterMetricSample::create([
            'router_id' => $router->id,
            'sampled_at' => now()->subMinutes(15),
            'latency_ms' => null,
        ]);
        RouterMetricSample::create([
            'router_id' => $router->id,
            'sampled_at' => now()->subMinutes(10),
            'latency_ms' => null,
        ]);
        RouterMetricSample::create([
            'router_id' => $router->id,
            'sampled_at' => now()->subMinutes(5),
            'latency_ms' => 8,
        ]);
        $token = $user->createToken('Test Device')->plainTextToken;

        $response = $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson("/api/routers/{$router->id}/availability?range=today");

        $response->assertOk()
            ->assertJsonPath('range', 'today')
            ->assertJsonPath('has_samples', true);
        $statuses = collect($response->json('segments'))->pluck('status')->all();
        $this->assertContains('up', $statuses);
        $this->assertContains('down', $statuses);
        $this->assertCount(1, $response->json('downtime_incidents'));
    }

    public function test_metrics_endpoint_returns_per_minute_cpu_ram_and_disk_for_the_last_hour(): void
    {
        [$tenant, $shop] = $this->fixture();
        $user = $this->tenantAdmin($tenant);
        $router = Router::create([
            'shop_id' => $shop->id, 'name' => 'Metrics Router', 'nas_identifier' => 'metrics-router',
            'wireguard_internal_ip' => '10.8.0.59', 'shared_secret' => 'radius-secret',
        ]);
        foreach ([30, 20, 10] as $minutesAgo) {
            RouterMetricSample::create([
                'router_id' => $router->id, 'sampled_at' => now()->subMinutes($minutesAgo),
                'cpu_percent' => 40, 'ram_used_bytes' => 50, 'ram_total_bytes' => 100,
                'disk_used_bytes' => 25, 'disk_total_bytes' => 100, 'latency_ms' => 9,
            ]);
        }
        // Outside the hour -- must not appear.
        RouterMetricSample::create(['router_id' => $router->id, 'sampled_at' => now()->subHours(3), 'cpu_percent' => 99]);
        $token = $user->createToken('Test Device')->plainTextToken;

        $response = $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson("/api/routers/{$router->id}/metrics?range=1h");

        $response->assertOk()
            ->assertJsonPath('range', '1h')
            ->assertJsonCount(3, 'series')
            ->assertJsonPath('series.0.cpu_percent', 40)
            ->assertJsonPath('series.0.ram_percent', 50)
            ->assertJsonPath('series.0.disk_percent', 25);

        // An unknown range falls back to 1h.
        $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson("/api/routers/{$router->id}/metrics?range=bogus")
            ->assertOk()
            ->assertJsonPath('range', '1h');
    }

    public function test_availability_endpoint_defaults_to_7d_for_an_invalid_range(): void
    {
        [$tenant, $shop] = $this->fixture();
        $user = $this->tenantAdmin($tenant);
        $router = Router::create([
            'shop_id' => $shop->id,
            'name' => 'Availability Router Two',
            'nas_identifier' => 'availability-router-2',
            'wireguard_internal_ip' => '10.8.0.59',
            'shared_secret' => 'radius-secret',
        ]);
        $token = $user->createToken('Test Device')->plainTextToken;

        $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson("/api/routers/{$router->id}/availability?range=bogus")
            ->assertOk()
            ->assertJsonPath('range', '7d')
            ->assertJsonPath('has_samples', false);
    }

    public function test_a_tenant_admin_cannot_view_another_tenants_router_availability(): void
    {
        [$tenantOne] = $this->fixture();
        [$tenantTwo, $shopTwo] = $this->fixture();
        $otherRouter = Router::create([
            'shop_id' => $shopTwo->id,
            'name' => 'Not mine',
            'nas_identifier' => 'other-availability-router',
            'wireguard_internal_ip' => '192.0.2.42',
            'shared_secret' => 'radius-secret',
        ]);
        $user = $this->tenantAdmin($tenantOne);
        $token = $user->createToken('Test Device')->plainTextToken;

        $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson("/api/routers/{$otherRouter->id}/availability")
            ->assertForbidden();
    }

    public function test_online_sessions_endpoint_returns_summary_shape(): void
    {
        [$tenant, $shop] = $this->fixture();
        $user = $this->tenantAdmin($tenant);
        Router::create([
            'shop_id' => $shop->id,
            'name' => 'Online Sessions Router',
            'nas_identifier' => 'online-sessions-router',
            'wireguard_internal_ip' => '10.8.0.57',
            'shared_secret' => 'radius-secret',
        ]);
        $token = $user->createToken('Test Device')->plainTextToken;

        $response = $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson('/api/online-sessions');

        $response->assertOk()->assertJsonStructure([
            'online_user_count',
            'active_session_count',
            'sessions',
        ]);
    }

    /**
     * 2026-12-11, direct request: "connected now" as a tab on a single
     * router's own detail screen -- this is the scoping that tab's data
     * depends on.
     */
    public function test_online_sessions_endpoint_scopes_to_one_router_when_router_id_given(): void
    {
        [$tenant, $shop] = $this->fixture();
        $user = $this->tenantAdmin($tenant);
        $routerOne = Router::create([
            'shop_id' => $shop->id,
            'name' => 'Router One',
            'nas_identifier' => 'router-one',
            'wireguard_internal_ip' => '10.8.0.60',
            'shared_secret' => 'radius-secret',
        ]);
        $routerTwo = Router::create([
            'shop_id' => $shop->id,
            'name' => 'Router Two',
            'nas_identifier' => 'router-two',
            'wireguard_internal_ip' => '10.8.0.61',
            'shared_secret' => 'radius-secret',
        ]);
        DB::table('radacct')->insert([
            'acctsessionid' => 'session-one',
            'acctuniqueid' => 'unique-one',
            'username' => 'AA:BB:CC:DD:EE:01',
            'nasipaddress' => '10.8.0.60',
            'acctstarttime' => now()->subMinutes(2),
            'acctupdatetime' => now()->subMinute(),
            'acctstoptime' => null,
        ]);
        DB::table('radacct')->insert([
            'acctsessionid' => 'session-two',
            'acctuniqueid' => 'unique-two',
            'username' => 'AA:BB:CC:DD:EE:02',
            'nasipaddress' => '10.8.0.61',
            'acctstarttime' => now()->subMinutes(2),
            'acctupdatetime' => now()->subMinute(),
            'acctstoptime' => null,
        ]);
        $token = $user->createToken('Test Device')->plainTextToken;

        $response = $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson("/api/online-sessions?router_id={$routerOne->id}")
            ->assertOk();

        $usernames = collect($response->json('sessions'))->pluck('username')->all();
        $this->assertSame(['AA:BB:CC:DD:EE:01'], $usernames);
        $this->assertSame(1, $response->json('online_user_count'));

        // unused once the scoped assertion above passes -- keeps the
        // "two distinct routers" setup self-explanatory without a
        // separate assertion needing it.
        $this->assertNotSame($routerOne->id, $routerTwo->id);
    }

    public function test_router_list_reports_has_mgmt_wifi_only_when_both_flags_are_on(): void
    {
        [$tenant, $shop] = $this->fixture();
        $user = $this->tenantAdmin($tenant);
        $withMgmtWifi = Router::create([
            'shop_id' => $shop->id,
            'name' => 'With Mgmt Wifi',
            'nas_identifier' => 'with-mgmt-wifi',
            'wireguard_internal_ip' => '10.8.0.55',
            'shared_secret' => 'radius-secret',
            'provisioning_settings' => ['enable_builtin_wifi' => true, 'enable_mgmt_wifi' => true],
        ]);
        $withoutMgmtWifi = Router::create([
            'shop_id' => $shop->id,
            'name' => 'Without Mgmt Wifi',
            'nas_identifier' => 'without-mgmt-wifi',
            'wireguard_internal_ip' => '10.8.0.56',
            'shared_secret' => 'radius-secret',
            'provisioning_settings' => ['enable_builtin_wifi' => true, 'enable_mgmt_wifi' => false],
        ]);
        $token = $user->createToken('Test Device')->plainTextToken;

        $response = $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson('/api/routers');

        $response->assertOk();
        $rows = collect($response->json('data'));
        $this->assertTrue($rows->firstWhere('id', $withMgmtWifi->id)['has_mgmt_wifi']);
        $this->assertFalse($rows->firstWhere('id', $withoutMgmtWifi->id)['has_mgmt_wifi']);
    }

    public function test_a_tenant_admin_cannot_change_another_tenants_router_mgmt_ssid(): void
    {
        [, $shop] = $this->fixture();
        [$otherTenant] = $this->fixture();
        $user = $this->tenantAdmin($otherTenant);
        $router = Router::create([
            'shop_id' => $shop->id,
            'name' => 'Test Router',
            'nas_identifier' => 'test-router-4',
            'wireguard_internal_ip' => '10.8.0.53',
            'shared_secret' => 'radius-secret',
            'provisioning_settings' => ['enable_builtin_wifi' => true, 'enable_mgmt_wifi' => true],
        ]);
        $token = $user->createToken('Test Device')->plainTextToken;

        $this->mock(RouterOsConnectionService::class, function ($mock): void {
            $mock->shouldNotReceive('applyMgmtSsid');
        });

        $response = $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson("/api/routers/{$router->id}/mgmt-ssid", ['ssid' => 'New Mgmt SSID']);

        $response->assertForbidden();
    }

    public function test_pos_ssid_update_is_attempted_only_when_pos_wifi_is_enabled(): void
    {
        [$tenant, $shop] = $this->fixture();
        $user = $this->tenantAdmin($tenant);
        $router = Router::create([
            'shop_id' => $shop->id,
            'name' => 'Test Router',
            'nas_identifier' => 'test-router-pos',
            'wireguard_internal_ip' => '10.8.0.58',
            'shared_secret' => 'radius-secret',
            'provisioning_settings' => ['enable_builtin_wifi' => true, 'enable_pos' => true, 'pos_ssid' => 'Shop POS'],
        ]);
        $off = Router::create([
            'shop_id' => $shop->id,
            'name' => 'No POS Router',
            'nas_identifier' => 'test-router-nopos',
            'wireguard_internal_ip' => '10.8.0.59',
            'shared_secret' => 'radius-secret',
            'provisioning_settings' => ['enable_builtin_wifi' => true, 'enable_pos' => false],
        ]);
        $token = $user->createToken('Test Device')->plainTextToken;

        $this->mock(RouterOsConnectionService::class, function ($mock) use ($router): void {
            $mock->shouldReceive('applyPosSsid')->once()
                ->with(\Mockery::on(fn ($r) => $r->is($router)), 'New POS')
                ->andReturn(['success' => true, 'error' => null]);
            $mock->shouldReceive('applyPosWifiPassword')->once()
                ->with(\Mockery::on(fn ($r) => $r->is($router)), 'PosPass123')
                ->andReturn(['success' => true, 'error' => null]);
        });

        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson("/api/routers/{$router->id}/pos-ssid", ['ssid' => 'New POS'])
            ->assertOk()->assertJsonPath('success', true);
        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson("/api/routers/{$router->id}/pos-wifi-password", ['password' => 'PosPass123'])
            ->assertOk()->assertJsonPath('success', true);
        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson("/api/routers/{$off->id}/pos-ssid", ['ssid' => 'New POS'])
            ->assertOk()->assertJsonPath('success', false);
        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson("/api/routers/{$router->id}/pos-wifi-password", ['password' => 'short'])
            ->assertUnprocessable();
    }
}
