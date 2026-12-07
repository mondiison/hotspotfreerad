<?php

namespace Tests\Feature;

use App\Models\Router;
use App\Models\Shop;
use App\Models\Tenant;
use App\Services\RouterOsConnectionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * 2026-12-07, VPS migration (Part A): RouterOsConnectionService::applyWireguardEndpoint()
 * and the hotspot:migrate-wireguard-endpoint Artisan command built on top of it -- see
 * that method's own docblock for why this is deliberately scoped to just the one
 * endpoint-address/endpoint-port property, leaving RADIUS client address and WireGuard
 * server public-key trust untouched.
 */
class RouterWireguardEndpointMigrationTest extends TestCase
{
    use RefreshDatabase;

    private function makeRouter(string $nasIdentifier, string $ip): Router
    {
        $tenant = Tenant::create(['company_name' => 'Demo ISP', 'owner_email' => 'owner@example.com']);
        $shop = Shop::create(['tenant_id' => $tenant->id, 'name' => 'Demo Shop']);

        return Router::create([
            'shop_id' => $shop->id,
            'name' => 'Migration Router',
            'nas_identifier' => $nasIdentifier,
            // Reserved documentation-only address, guaranteed to never respond.
            'wireguard_internal_ip' => $ip,
            'shared_secret' => 'radius-secret',
        ]);
    }

    public function test_apply_wireguard_endpoint_reports_a_clear_error_when_router_is_unreachable(): void
    {
        $router = $this->makeRouter('unreachable-wg-router', '192.0.2.20');

        $result = app(RouterOsConnectionService::class)->applyWireguardEndpoint($router, 'vps.example.com', 13231);

        $this->assertFalse($result['success']);
        $this->assertNotEmpty($result['error']);
    }

    public function test_apply_wireguard_endpoint_reports_a_clear_error_when_api_credentials_are_not_configured(): void
    {
        $router = $this->makeRouter('no-api-creds-wg-router', '192.0.2.21');
        $router->forceFill(['api_username' => null, 'api_password' => null])->save();

        $result = app(RouterOsConnectionService::class)->applyWireguardEndpoint($router, 'vps.example.com', 13231);

        $this->assertSame(
            ['success' => false, 'error' => 'RouterOS API credentials not generated yet.'],
            $result
        );
    }

    public function test_migrate_command_requires_a_router_id_or_all_flag(): void
    {
        $this->artisan('hotspot:migrate-wireguard-endpoint')
            ->expectsOutput('Pass a router ID or --all.')
            ->assertExitCode(1);
    }

    public function test_migrate_command_fails_when_no_host_is_configured_and_none_given(): void
    {
        config(['services.wireguard.endpoint_host' => '']);

        $this->artisan('hotspot:migrate-wireguard-endpoint --all')
            ->expectsOutput('No endpoint host given and services.wireguard.endpoint_host is blank -- pass --host explicitly.')
            ->assertExitCode(1);
    }

    public function test_migrate_command_reports_success_when_no_matching_routers_found(): void
    {
        config(['services.wireguard.endpoint_host' => 'vps.example.com', 'services.wireguard.endpoint_port' => 13231]);

        $this->artisan('hotspot:migrate-wireguard-endpoint --all')
            ->expectsOutput('No matching router(s) found.')
            ->assertExitCode(0);
    }

    public function test_migrate_command_skips_a_router_with_no_api_credentials_configured(): void
    {
        $router = $this->makeRouter('skip-wg-router', '192.0.2.22');
        $router->forceFill(['api_username' => null, 'api_password' => null])->save();

        $this->artisan("hotspot:migrate-wireguard-endpoint {$router->id} --host=vps.example.com --port=13231")
            ->expectsOutput("Router {$router->id} (Migration Router): no RouterOS API credentials configured yet, skipped.")
            ->assertExitCode(0);
    }

    public function test_migrate_command_reports_failure_for_an_unreachable_router(): void
    {
        $router = $this->makeRouter('fail-wg-router', '192.0.2.23');

        $this->artisan("hotspot:migrate-wireguard-endpoint {$router->id} --host=vps.example.com --port=13231")
            ->assertExitCode(1);
    }

    public function test_migrate_command_defaults_host_and_port_from_config_when_flags_are_omitted(): void
    {
        $router = $this->makeRouter('default-config-wg-router', '192.0.2.24');
        $router->forceFill(['api_username' => null, 'api_password' => null])->save();

        config(['services.wireguard.endpoint_host' => 'vps.example.com', 'services.wireguard.endpoint_port' => 13231]);

        $this->artisan("hotspot:migrate-wireguard-endpoint {$router->id}")
            ->expectsOutput("Migrating router(s) to endpoint vps.example.com:13231 -- each router's existing WireGuard peer trust (public key, RADIUS client address) is left untouched, only endpoint-address/endpoint-port change.")
            ->assertExitCode(0);
    }
}
