<?php

namespace Tests\Unit;

use App\Models\Router;
use App\Models\Shop;
use App\Models\Tenant;
use App\Services\FreeRadiusClientSyncService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class FreeRadiusClientSyncServiceTest extends TestCase
{
    use RefreshDatabase;

    public function test_managed_content_contains_router_clients(): void
    {
        $shop = $this->shop();

        Router::create([
            'shop_id' => $shop->id,
            'name' => 'Bebeji Router',
            'nas_identifier' => 'bebeji-router01',
            'wireguard_internal_ip' => '10.8.0.11',
            'shared_secret' => 'bOkHIAsjGfLyVK9NSHBRJsqog09',
        ]);

        $content = app(FreeRadiusClientSyncService::class)->managedContent();

        $this->assertStringContainsString('client bebeji-router01 {', $content);
        $this->assertStringContainsString('ipaddr = 10.8.0.11', $content);
        $this->assertStringContainsString('secret = "bOkHIAsjGfLyVK9NSHBRJsqog09"', $content);
        $this->assertStringContainsString('shortname = "bebeji-router01"', $content);
        $this->assertStringContainsString('nastype = mikrotik', $content);
    }

    public function test_sync_writes_configured_clients_file_when_enabled(): void
    {
        $path = storage_path('framework/testing/hotspotfreerad-radius-clients.conf');
        @unlink($path);
        config([
            'services.radius.manage_clients' => true,
            'services.radius.clients_file' => $path,
        ]);
        $shop = $this->shop();

        Router::create([
            'shop_id' => $shop->id,
            'name' => 'Main Router',
            'nas_identifier' => 'main-router',
            'wireguard_internal_ip' => '10.8.0.10',
            'shared_secret' => 'radius-secret',
        ]);

        $result = app(FreeRadiusClientSyncService::class)->sync();

        $this->assertTrue($result['enabled']);
        $this->assertTrue($result['written']);
        $this->assertSame([], $result['errors']);
        $this->assertFileExists($path);
        $this->assertStringContainsString('client main-router {', file_get_contents($path));
        $this->assertStringContainsString('nastype = mikrotik', file_get_contents($path));
    }

    public function test_sync_does_not_write_when_disabled(): void
    {
        $path = storage_path('framework/testing/disabled-radius-clients.conf');
        @unlink($path);
        config([
            'services.radius.manage_clients' => false,
            'services.radius.clients_file' => $path,
        ]);

        $result = app(FreeRadiusClientSyncService::class)->sync();

        $this->assertFalse($result['enabled']);
        $this->assertFalse($result['written']);
        $this->assertFalse($result['cleared_stale_file']);
        $this->assertFileDoesNotExist($path);
    }

    /**
     * 2026-12-14, live incident: RADIUS_MANAGE_CLIENTS=false correctly
     * stops NEW writes, but a file already on disk from an earlier era of
     * being enabled (or a manual edit) used to just sit there forever,
     * silently shadowing the correct `nas`-table registration FreeRADIUS
     * actually reads from. sync() must now proactively empty it the next
     * time it's called while disabled, rather than leaving stale client{}
     * blocks (with a stale secret) in place indefinitely.
     */
    public function test_sync_clears_an_existing_stale_file_when_disabled(): void
    {
        $path = storage_path('framework/testing/stale-radius-clients.conf');
        file_put_contents($path, "client stale-router {\n    ipaddr = 10.8.0.99\n    secret = \"old-secret\"\n}\n");
        config([
            'services.radius.manage_clients' => false,
            'services.radius.clients_file' => $path,
        ]);

        $result = app(FreeRadiusClientSyncService::class)->sync();

        $this->assertFalse($result['enabled']);
        $this->assertFalse($result['written']);
        $this->assertTrue($result['cleared_stale_file']);
        $this->assertFileExists($path);
        $this->assertStringNotContainsString('stale-router', file_get_contents($path));
        $this->assertStringNotContainsString('old-secret', file_get_contents($path));

        @unlink($path);
    }

    public function test_sync_is_idempotent_once_the_stale_file_is_already_cleared(): void
    {
        $path = storage_path('framework/testing/already-cleared-radius-clients.conf');
        file_put_contents($path, "client stale-router {\n    ipaddr = 10.8.0.99\n}\n");
        config([
            'services.radius.manage_clients' => false,
            'services.radius.clients_file' => $path,
        ]);
        app(FreeRadiusClientSyncService::class)->sync();

        $result = app(FreeRadiusClientSyncService::class)->sync();

        $this->assertFalse($result['cleared_stale_file']);

        @unlink($path);
    }

    public function test_dry_run_never_clears_a_stale_file_even_when_disabled(): void
    {
        $path = storage_path('framework/testing/dry-run-radius-clients.conf');
        file_put_contents($path, "client stale-router {\n    ipaddr = 10.8.0.99\n}\n");
        config([
            'services.radius.manage_clients' => false,
            'services.radius.clients_file' => $path,
        ]);

        $result = app(FreeRadiusClientSyncService::class)->sync(dryRun: true);

        $this->assertFalse($result['cleared_stale_file']);
        $this->assertStringContainsString('stale-router', file_get_contents($path));

        @unlink($path);
    }

    private function shop(): Shop
    {
        $tenant = Tenant::create([
            'company_name' => 'Demo ISP',
            'owner_email' => 'owner@example.com',
        ]);

        return Shop::create([
            'tenant_id' => $tenant->id,
            'name' => 'Demo Shop',
        ]);
    }
}
