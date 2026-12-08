<?php

namespace Tests\Unit;

use App\Models\Router;
use App\Models\Shop;
use App\Models\Tenant;
use App\Services\RemoteSshForwardService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RemoteSshForwardServiceTest extends TestCase
{
    use RefreshDatabase;

    public function test_desired_forwards_excludes_a_router_with_no_port_allocated_yet(): void
    {
        $withPort = $this->makeRouter(['remote_ssh_port' => 22002, 'wireguard_internal_ip' => '10.8.0.92']);

        // Router::creating() auto-allocates remote_ssh_port unconditionally
        // (same as the WireGuard keypair/API credentials), so simulating a
        // router that genuinely has none yet (e.g. one created before this
        // feature existed) needs a force-fill AFTER create, the same way
        // RouterRemoteAccessTest does for ensureViewerCredentials().
        // wireguard_internal_ip itself is a required, NOT NULL column for
        // every router regardless of tunnel_mode -- a ZeroTier-only router
        // still has one on record, tunnel_mode only governs which IP is
        // actually used operationally, so that half of the gate is never
        // reachable in practice but is kept as cheap defensive coverage
        // (mirrors WireGuardPeerSyncService::desiredPeers()'s own
        // whereNotNull() precedent).
        $noPortYet = $this->makeRouter(['wireguard_internal_ip' => '10.8.0.93']);
        $noPortYet->forceFill(['remote_ssh_port' => null])->save();

        $desired = app(RemoteSshForwardService::class)->desiredForwards();

        $this->assertSame([['port' => 22002, 'target_ip' => '10.8.0.92']], $desired);
        $this->assertSame($withPort->remote_ssh_port, $desired[0]['port']);
    }

    public function test_public_address_for_is_null_when_disabled_even_with_a_valid_router(): void
    {
        config(['services.wireguard.manage_ssh_forwards' => false]);
        $router = $this->makeRouter(['remote_ssh_port' => 22005, 'wireguard_internal_ip' => '10.8.0.95']);

        $this->assertNull(app(RemoteSshForwardService::class)->publicAddressFor($router));
    }

    public function test_public_address_for_returns_the_endpoint_host_and_the_routers_own_port(): void
    {
        config([
            'services.wireguard.manage_ssh_forwards' => true,
            'services.wireguard.endpoint_host' => '203.0.113.10',
        ]);
        $router = $this->makeRouter(['remote_ssh_port' => 22006, 'wireguard_internal_ip' => '10.8.0.96']);

        $address = app(RemoteSshForwardService::class)->publicAddressFor($router);

        $this->assertSame(['host' => '203.0.113.10', 'port' => 22006], $address);
    }

    public function test_public_address_for_is_null_when_no_port_has_been_allocated_yet(): void
    {
        config(['services.wireguard.manage_ssh_forwards' => true]);
        $router = $this->makeRouter(['wireguard_internal_ip' => '10.8.0.97']);
        $router->forceFill(['remote_ssh_port' => null])->save();

        $this->assertNull(app(RemoteSshForwardService::class)->publicAddressFor($router));
    }

    public function test_desired_forwards_are_ordered_by_port(): void
    {
        $this->makeRouter(['remote_ssh_port' => 22030, 'wireguard_internal_ip' => '10.8.0.98']);
        $this->makeRouter(['remote_ssh_port' => 22010, 'wireguard_internal_ip' => '10.8.0.99']);

        $ports = array_column(app(RemoteSshForwardService::class)->desiredForwards(), 'port');

        $this->assertSame([22010, 22030], $ports);
    }

    /**
     * Confirmed live (2026-12-08): every real router on production is
     * tunnel_mode=zerotier, with a possibly-stale wireguard_internal_ip
     * left over from before this feature existed -- forwarding to it
     * would be forwarding to an IP with no live WireGuard peer. The
     * target has to be zerotier_ip for this tunnel_mode, the exact same
     * selection RouterOsConnectionService::candidateHosts() already
     * makes for live API connections.
     */
    public function test_desired_forwards_targets_zerotier_ip_for_a_zerotier_only_router(): void
    {
        $router = $this->makeRouter([
            'remote_ssh_port' => 22011,
            'tunnel_mode' => 'zerotier',
            'wireguard_internal_ip' => '10.8.0.11',
            'zerotier_ip' => '10.9.0.11',
        ]);

        $desired = app(RemoteSshForwardService::class)->desiredForwards();

        $this->assertSame([['port' => $router->remote_ssh_port, 'target_ip' => '10.9.0.11']], $desired);
    }

    public function test_desired_forwards_prefers_wireguard_ip_for_a_dual_mode_router(): void
    {
        $router = $this->makeRouter([
            'remote_ssh_port' => 22012,
            'tunnel_mode' => 'wireguard_zerotier',
            'wireguard_internal_ip' => '10.8.0.12',
            'zerotier_ip' => '10.9.0.12',
        ]);

        $desired = app(RemoteSshForwardService::class)->desiredForwards();

        $this->assertSame([['port' => $router->remote_ssh_port, 'target_ip' => '10.8.0.12']], $desired);
    }

    public function test_desired_forwards_excludes_a_zerotier_only_router_with_no_zerotier_ip_yet(): void
    {
        $router = $this->makeRouter([
            'remote_ssh_port' => 22013,
            'tunnel_mode' => 'zerotier',
            'wireguard_internal_ip' => '10.8.0.13',
        ]);
        $router->forceFill(['zerotier_ip' => null])->save();

        $this->assertSame([], app(RemoteSshForwardService::class)->desiredForwards());
    }

    public function test_public_address_for_a_zerotier_only_router_still_resolves_via_the_endpoint_host(): void
    {
        config([
            'services.wireguard.manage_ssh_forwards' => true,
            'services.wireguard.endpoint_host' => '203.0.113.10',
        ]);
        $router = $this->makeRouter([
            'remote_ssh_port' => 22014,
            'tunnel_mode' => 'zerotier',
            'wireguard_internal_ip' => '10.8.0.14',
            'zerotier_ip' => '10.9.0.14',
        ]);

        $address = app(RemoteSshForwardService::class)->publicAddressFor($router);

        $this->assertSame(['host' => '203.0.113.10', 'port' => 22014], $address);
    }

    private function makeRouter(array $overrides = []): Router
    {
        $tenant = Tenant::create(['company_name' => 'Demo ISP', 'owner_email' => fake()->unique()->safeEmail()]);
        $shop = Shop::create(['tenant_id' => $tenant->id, 'name' => 'Demo Shop']);

        return Router::create(array_merge([
            'shop_id' => $shop->id,
            'name' => 'Demo Router '.fake()->unique()->numberBetween(1, 100000),
            'nas_identifier' => 'demo-router-'.fake()->unique()->numberBetween(1, 100000),
            'shared_secret' => 'radius-secret',
        ], $overrides));
    }
}
