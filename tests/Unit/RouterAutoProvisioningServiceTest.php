<?php

namespace Tests\Unit;

use App\Models\Router;
use App\Models\Shop;
use App\Models\Tenant;
use App\Services\RouterAutoProvisioningService;
use App\Services\RouterOsConnectionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

class RouterAutoProvisioningServiceTest extends TestCase
{
    use RefreshDatabase;

    private ?Shop $shop = null;

    private function makeRouter(array $overrides = []): Router
    {
        if (! $this->shop) {
            $tenant = Tenant::create(['company_name' => 'Demo ISP', 'owner_email' => 'owner@example.com']);
            $this->shop = Shop::create(['tenant_id' => $tenant->id, 'name' => 'Demo Shop']);
        }

        return Router::create(array_merge([
            'shop_id' => $this->shop->id,
            'name' => 'Auto Provision Router',
            'nas_identifier' => 'auto-provision-router-'.uniqid(),
            'wireguard_internal_ip' => '10.8.0.'.random_int(20, 250),
            'shared_secret' => 'radius-secret',
            // Every test below exercises provisionRouter()'s own five
            // idempotent steps, not the Fresh Infrastructure Script push --
            // that's covered by its own dedicated tests further down.
            // Pre-marking it pushed here keeps every other test's mock setup
            // exactly as narrow as it was before pushFreshInfrastructureScriptIfNeeded()
            // existed, since a non-null value short-circuits it with no
            // RouterOsConnectionService call at all.
            'fresh_infrastructure_pushed_at' => now()->subDay(),
        ], $overrides));
    }

    public function test_reconcile_is_a_no_op_when_disabled(): void
    {
        config(['services.mikrotik.auto_provision_routers' => false]);

        $result = app(RouterAutoProvisioningService::class)->reconcile();

        $this->assertFalse($result['enabled']);
        $this->assertSame([], $result['provisioned']);
        $this->assertSame([], $result['pending']);
        $this->assertSame([], $result['errors']);
    }

    public function test_a_router_without_api_credentials_is_skipped(): void
    {
        config(['services.mikrotik.auto_provision_routers' => true]);

        // api_username/api_password are auto-generated on create() by the model's
        // booted() hook (which only fires on insert, not update), so this scenario
        // can't actually occur for a real router -- this test documents the query's
        // whereNotNull('api_username') guard exists, via a manual clear afterward.
        $router = $this->makeRouter();
        $router->forceFill(['api_username' => null])->save();

        $this->mock(RouterOsConnectionService::class, function ($mock): void {
            $mock->shouldNotReceive('pushFreshInfrastructureScript');
            $mock->shouldNotReceive('provisionHotspot');
            $mock->shouldNotReceive('provisionPppoe');
            $mock->shouldNotReceive('provisionPos');
            $mock->shouldNotReceive('provisionStaffWifi');
            $mock->shouldNotReceive('provisionLan');
        });

        app(RouterAutoProvisioningService::class)->reconcile();
    }

    public function test_a_router_already_auto_provisioned_is_skipped(): void
    {
        config(['services.mikrotik.auto_provision_routers' => true]);
        $this->makeRouter(['auto_provisioned_at' => now()]);

        $this->mock(RouterOsConnectionService::class, function ($mock): void {
            $mock->shouldNotReceive('pushFreshInfrastructureScript');
            $mock->shouldNotReceive('provisionHotspot');
        });

        $result = app(RouterAutoProvisioningService::class)->reconcile();

        $this->assertSame([], $result['provisioned']);
        $this->assertSame([], $result['pending']);
    }

    public function test_an_unreachable_router_stays_pending_without_throwing(): void
    {
        config(['services.mikrotik.auto_provision_routers' => true]);
        $router = $this->makeRouter();

        $this->mock(RouterOsConnectionService::class, function ($mock) use ($router): void {
            $mock->shouldReceive('provisionHotspot')->once()->with(\Mockery::on(fn ($r) => $r->is($router)))->andReturn([
                'success' => false,
                'steps' => [['label' => 'Add RADIUS client', 'success' => false, 'error' => 'Connection timed out']],
            ]);
            $mock->shouldReceive('provisionPos')->once()->andReturn(['success' => true, 'steps' => []]);
            $mock->shouldReceive('provisionStaffWifi')->once()->andReturn(['success' => true, 'steps' => []]);
            $mock->shouldReceive('provisionLan')->once()->andReturn(['success' => true, 'steps' => []]);
        });

        $result = app(RouterAutoProvisioningService::class)->reconcile();

        $this->assertSame([$router->name], $result['pending']);
        $this->assertSame([], $result['provisioned']);
        $this->assertNotEmpty($result['errors']);

        $router->refresh();
        $this->assertNull($router->auto_provisioned_at);
    }

    public function test_a_fully_successful_router_gets_marked_auto_provisioned(): void
    {
        config(['services.mikrotik.auto_provision_routers' => true]);
        $router = $this->makeRouter();

        $this->mock(RouterOsConnectionService::class, function ($mock): void {
            $mock->shouldReceive('provisionHotspot')->once()->andReturn(['success' => true, 'steps' => []]);
            $mock->shouldReceive('provisionPos')->once()->andReturn(['success' => true, 'steps' => []]);
            $mock->shouldReceive('provisionStaffWifi')->once()->andReturn(['success' => true, 'steps' => []]);
            $mock->shouldReceive('provisionLan')->once()->andReturn(['success' => true, 'steps' => []]);
        });

        $result = app(RouterAutoProvisioningService::class)->reconcile();

        $this->assertSame([$router->name], $result['provisioned']);
        $this->assertSame([], $result['pending']);

        $router->refresh();
        $this->assertNotNull($router->auto_provisioned_at);
    }

    public function test_pppoe_is_only_provisioned_when_enabled(): void
    {
        config(['services.mikrotik.auto_provision_routers' => true]);
        $this->makeRouter(['provisioning_settings' => ['enable_pppoe' => true]]);

        $this->mock(RouterOsConnectionService::class, function ($mock): void {
            $mock->shouldReceive('provisionHotspot')->once()->andReturn(['success' => true, 'steps' => []]);
            $mock->shouldReceive('provisionPppoe')->once()->andReturn(['success' => true, 'steps' => []]);
            $mock->shouldReceive('provisionPos')->once()->andReturn(['success' => true, 'steps' => []]);
            $mock->shouldReceive('provisionStaffWifi')->once()->andReturn(['success' => true, 'steps' => []]);
            $mock->shouldReceive('provisionLan')->once()->andReturn(['success' => true, 'steps' => []]);
        });

        app(RouterAutoProvisioningService::class)->reconcile();
    }

    public function test_pppoe_is_never_called_when_disabled(): void
    {
        config(['services.mikrotik.auto_provision_routers' => true]);
        $this->makeRouter(['provisioning_settings' => ['enable_pppoe' => false]]);

        $this->mock(RouterOsConnectionService::class, function ($mock): void {
            $mock->shouldReceive('provisionHotspot')->once()->andReturn(['success' => true, 'steps' => []]);
            $mock->shouldNotReceive('provisionPppoe');
            $mock->shouldReceive('provisionPos')->once()->andReturn(['success' => true, 'steps' => []]);
            $mock->shouldReceive('provisionStaffWifi')->once()->andReturn(['success' => true, 'steps' => []]);
            $mock->shouldReceive('provisionLan')->once()->andReturn(['success' => true, 'steps' => []]);
        });

        app(RouterAutoProvisioningService::class)->reconcile();
    }

    /**
     * Unlike PPPoE, provisionPos()/provisionStaffWifi()/provisionLan() are
     * always called regardless of enable_pos/enable_builtin_wifi/enable_lan
     * -- all three already no-op internally for a disabled router (see
     * RouterOsConnectionService::provisionPos()'s own default-true fallback,
     * provisionStaffWifi()'s enable_builtin_wifi check, and provisionLan()'s
     * own enable_lan check), so this service deliberately doesn't duplicate
     * any of those checks itself.
     */
    public function test_pos_is_always_provisioned_regardless_of_enable_pos(): void
    {
        config(['services.mikrotik.auto_provision_routers' => true]);
        $this->makeRouter(['provisioning_settings' => ['enable_pos' => false]]);

        $this->mock(RouterOsConnectionService::class, function ($mock): void {
            $mock->shouldReceive('provisionHotspot')->once()->andReturn(['success' => true, 'steps' => []]);
            $mock->shouldReceive('provisionPos')->once()->andReturn(['success' => true, 'steps' => []]);
            $mock->shouldReceive('provisionStaffWifi')->once()->andReturn(['success' => true, 'steps' => []]);
            $mock->shouldReceive('provisionLan')->once()->andReturn(['success' => true, 'steps' => []]);
        });

        app(RouterAutoProvisioningService::class)->reconcile();
    }

    public function test_lan_is_always_provisioned_regardless_of_enable_lan(): void
    {
        config(['services.mikrotik.auto_provision_routers' => true]);
        $this->makeRouter(['provisioning_settings' => ['enable_lan' => false]]);

        $this->mock(RouterOsConnectionService::class, function ($mock): void {
            $mock->shouldReceive('provisionHotspot')->once()->andReturn(['success' => true, 'steps' => []]);
            $mock->shouldReceive('provisionPos')->once()->andReturn(['success' => true, 'steps' => []]);
            $mock->shouldReceive('provisionStaffWifi')->once()->andReturn(['success' => true, 'steps' => []]);
            $mock->shouldReceive('provisionLan')->once()->andReturn(['success' => true, 'steps' => []]);
        });

        app(RouterAutoProvisioningService::class)->reconcile();
    }

    /**
     * 2026-12-11: widened from "only when enable_builtin_wifi" -- a wired-
     * only zero-touch router (no built-in Wi-Fi at all) needs the exact same
     * bridge/VLAN/firewall base Fresh Infrastructure Script creates just as
     * much as a wireless one does; the radio activation was never the only
     * thing this unlocks, so it now runs for any router regardless of that
     * setting, as long as it hasn't been pushed yet.
     */
    public function test_a_router_gets_fresh_infrastructure_script_pushed_once_regardless_of_builtin_wifi(): void
    {
        config(['services.mikrotik.auto_provision_routers' => true]);
        $router = $this->makeRouter([
            'provisioning_settings' => ['enable_builtin_wifi' => false],
            'fresh_infrastructure_pushed_at' => null,
        ]);

        $this->mock(RouterOsConnectionService::class, function ($mock) use ($router): void {
            $mock->shouldReceive('pushFreshInfrastructureScript')->once()
                ->with(\Mockery::on(fn ($r) => $r->is($router)), \Mockery::type('string'))
                ->andReturn(['success' => true, 'steps' => []]);
            $mock->shouldReceive('provisionHotspot')->once()->andReturn(['success' => true, 'steps' => []]);
            $mock->shouldReceive('provisionPos')->once()->andReturn(['success' => true, 'steps' => []]);
            $mock->shouldReceive('provisionStaffWifi')->once()->andReturn(['success' => true, 'steps' => []]);
            $mock->shouldReceive('provisionLan')->once()->andReturn(['success' => true, 'steps' => []]);
        });

        $result = app(RouterAutoProvisioningService::class)->reconcile();

        $this->assertSame([$router->name], $result['provisioned']);

        $router->refresh();
        $this->assertNotNull($router->auto_provisioned_at);
        $this->assertNotNull($router->fresh_infrastructure_pushed_at);
    }

    public function test_a_router_already_pushed_fresh_infrastructure_script_is_not_pushed_again(): void
    {
        config(['services.mikrotik.auto_provision_routers' => true]);
        // A router can only reach provisionRouter() again (after already being
        // auto_provisioned_at) via a code path outside pendingRouters()'s own
        // whereNull() guard -- this test exists purely to prove the explicit
        // fresh_infrastructure_pushed_at !== null guard inside
        // pushFreshInfrastructureScriptIfNeeded() itself, independent of
        // that outer query-level protection.
        $this->makeRouter(['fresh_infrastructure_pushed_at' => now()->subDay()]);

        $this->mock(RouterOsConnectionService::class, function ($mock): void {
            $mock->shouldNotReceive('pushFreshInfrastructureScript');
            $mock->shouldReceive('provisionHotspot')->once()->andReturn(['success' => true, 'steps' => []]);
            $mock->shouldReceive('provisionPos')->once()->andReturn(['success' => true, 'steps' => []]);
            $mock->shouldReceive('provisionStaffWifi')->once()->andReturn(['success' => true, 'steps' => []]);
            $mock->shouldReceive('provisionLan')->once()->andReturn(['success' => true, 'steps' => []]);
        });

        app(RouterAutoProvisioningService::class)->reconcile();
    }

    /**
     * 2026-12-11: a failed Fresh Infrastructure Script push (e.g. a transient
     * connectivity blip) must not be marked as pushed -- otherwise it would
     * never get another chance, since fresh_infrastructure_pushed_at being
     * non-null short-circuits every future attempt regardless of whether the
     * one recorded attempt actually succeeded.
     */
    public function test_a_failed_fresh_infrastructure_script_push_is_not_marked_as_pushed(): void
    {
        config(['services.mikrotik.auto_provision_routers' => true]);
        $router = $this->makeRouter([
            'provisioning_settings' => ['enable_builtin_wifi' => true],
            'fresh_infrastructure_pushed_at' => null,
        ]);

        $this->mock(RouterOsConnectionService::class, function ($mock): void {
            $mock->shouldReceive('pushFreshInfrastructureScript')->once()->andReturn([
                'success' => false,
                'steps' => [['label' => 'Upload Fresh Infrastructure Script', 'success' => false, 'error' => 'Connection timed out']],
            ]);
            $mock->shouldReceive('provisionHotspot')->once()->andReturn(['success' => true, 'steps' => []]);
            $mock->shouldReceive('provisionPos')->once()->andReturn(['success' => true, 'steps' => []]);
            $mock->shouldReceive('provisionStaffWifi')->once()->andReturn(['success' => true, 'steps' => []]);
            $mock->shouldReceive('provisionLan')->once()->andReturn(['success' => true, 'steps' => []]);
        });

        $result = app(RouterAutoProvisioningService::class)->reconcile();

        $this->assertNotEmpty($result['errors']);

        $router->refresh();
        $this->assertNull($router->fresh_infrastructure_pushed_at);
    }

    /**
     * 2026-12-13: confirmed live that Schedule::command(...)->withoutOverlapping()
     * only guards the scheduler's own cron-triggered invocations against each
     * other -- it has zero effect on a manually-run `php artisan
     * hotspot:auto-provision-routers` executing concurrently with that tick,
     * which raced on fresh_infrastructure_pushed_at and pushed Fresh
     * Infrastructure Script 8 times onto the same router. This simulates
     * exactly that: another process already holds this router's lock (as if
     * a concurrent invocation got there first), so this invocation must
     * leave it alone entirely -- no RouterOS call of any kind, router left
     * pending, not provisioned.
     */
    public function test_a_router_already_locked_by_another_invocation_is_left_alone(): void
    {
        config(['services.mikrotik.auto_provision_routers' => true]);
        $router = $this->makeRouter(['fresh_infrastructure_pushed_at' => null]);

        $lock = Cache::lock("router-auto-provision:{$router->id}", seconds: 300);
        $this->assertTrue($lock->get());

        try {
            $this->mock(RouterOsConnectionService::class, function ($mock): void {
                $mock->shouldNotReceive('pushFreshInfrastructureScript');
                $mock->shouldNotReceive('provisionHotspot');
                $mock->shouldNotReceive('provisionPos');
                $mock->shouldNotReceive('provisionStaffWifi');
                $mock->shouldNotReceive('provisionLan');
            });

            $result = app(RouterAutoProvisioningService::class)->reconcile();

            $this->assertSame([$router->name], $result['pending']);
            $this->assertSame([], $result['provisioned']);
        } finally {
            $lock->release();
        }

        $router->refresh();
        $this->assertNull($router->auto_provisioned_at);
        $this->assertNull($router->fresh_infrastructure_pushed_at);
    }

    public function test_dry_run_only_tests_connectivity_and_writes_nothing(): void
    {
        config(['services.mikrotik.auto_provision_routers' => true]);
        $router = $this->makeRouter();

        $this->mock(RouterOsConnectionService::class, function ($mock): void {
            $mock->shouldReceive('testConnection')->once()->andReturn(['success' => true, 'identity' => 'test-router']);
            $mock->shouldNotReceive('pushFreshInfrastructureScript');
            $mock->shouldNotReceive('provisionHotspot');
            $mock->shouldNotReceive('provisionPppoe');
            $mock->shouldNotReceive('provisionPos');
            $mock->shouldNotReceive('provisionStaffWifi');
            $mock->shouldNotReceive('provisionLan');
        });

        $result = app(RouterAutoProvisioningService::class)->reconcile(dryRun: true);

        $this->assertSame([$router->name], $result['provisioned']);

        $router->refresh();
        $this->assertNull($router->auto_provisioned_at);
    }
}
