<?php

namespace Tests\Feature;

use App\Models\Router;
use App\Models\Shop;
use App\Models\Tenant;
use App\Models\User;
use App\Services\RouterManagementService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Process;
use Tests\TestCase;

/**
 * 2026-12-11, direct follow-up to a live production outage (see
 * CLAUDE.md's "Production incident" entry): FreeRADIUS's SQL-dynamic
 * client loading only reads the `nas` table once, at its own startup,
 * so a router this app just added or removed there has no effect on
 * an already-running process until it's restarted. These tests cover
 * RadiusProvisioningService::restartServiceAfterRouterChange() and its
 * two call sites in RouterManagementService -- deliberately create()/
 * delete() only, never update(), per the user's own "adding or
 * deleting router" framing.
 */
class RouterAutoRestartTest extends TestCase
{
    use RefreshDatabase;

    private function shop(): Shop
    {
        return Shop::create([
            'tenant_id' => Tenant::create([
                'company_name' => 'Demo Tenant',
                'owner_email' => fake()->unique()->safeEmail(),
            ])->id,
            'name' => 'Demo Shop',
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

    private function routerData(Shop $shop, string $suffix): array
    {
        return [
            'shop_id' => (string) $shop->id,
            'name' => "Auto Restart Router {$suffix}",
            'nas_identifier' => "auto-restart-router-{$suffix}",
            'wireguard_internal_ip' => "10.8.0.{$suffix}",
            'shared_secret' => 'radius-secret',
        ];
    }

    public function test_creating_a_router_restarts_freeradius_when_auto_restart_is_enabled(): void
    {
        config(['services.radius.auto_restart' => true]);
        Process::fake();

        $shop = $this->shop();
        $user = $this->superAdmin();

        app(RouterManagementService::class)->create($this->routerData($shop, '91'), $user);

        Process::assertRan(fn ($process) => $process->command === (array) config('services.radius.auto_restart_command'));
    }

    public function test_creating_a_router_does_not_restart_freeradius_when_auto_restart_is_disabled(): void
    {
        config(['services.radius.auto_restart' => false]);
        Process::fake();

        $shop = $this->shop();
        $user = $this->superAdmin();

        app(RouterManagementService::class)->create($this->routerData($shop, '92'), $user);

        Process::assertDidntRun(fn ($process) => true);
    }

    public function test_deleting_a_router_restarts_freeradius_when_auto_restart_is_enabled(): void
    {
        config(['services.radius.auto_restart' => true]);

        $shop = $this->shop();
        $user = $this->superAdmin();

        // Create with auto_restart off so only the delete's own restart is observed.
        config(['services.radius.auto_restart' => false]);
        $router = app(RouterManagementService::class)->create($this->routerData($shop, '93'), $user);

        config(['services.radius.auto_restart' => true]);
        Process::fake();

        app(RouterManagementService::class)->delete($router, $user);

        Process::assertRan(fn ($process) => $process->command === (array) config('services.radius.auto_restart_command'));
    }

    public function test_updating_a_router_never_restarts_freeradius(): void
    {
        $shop = $this->shop();
        $user = $this->superAdmin();

        config(['services.radius.auto_restart' => false]);
        $router = app(RouterManagementService::class)->create($this->routerData($shop, '94'), $user);

        config(['services.radius.auto_restart' => true]);
        Process::fake();

        app(RouterManagementService::class)->update($router, [
            'shop_id' => (string) $shop->id,
            'name' => 'Renamed Router',
            'nas_identifier' => $router->nas_identifier,
            'wireguard_internal_ip' => $router->wireguard_internal_ip,
        ], $user);

        Process::assertDidntRun(fn ($process) => true);
    }

    public function test_a_failed_restart_command_does_not_throw_or_block_router_creation(): void
    {
        config(['services.radius.auto_restart' => true]);
        Process::fake(fn () => Process::result(exitCode: 1, errorOutput: 'sudo: a password is required'));

        $shop = $this->shop();
        $user = $this->superAdmin();

        $router = app(RouterManagementService::class)->create($this->routerData($shop, '95'), $user);

        $this->assertDatabaseHas('routers', ['id' => $router->id]);
    }
}
