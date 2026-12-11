<?php

namespace Tests\Feature;

use App\Livewire\Admin\RouterInsight;
use App\Models\Router;
use App\Models\RouterMetricSample;
use App\Models\Shop;
use App\Models\Tenant;
use App\Models\User;
use App\Services\RouterMetricSamplingService;
use App\Services\RouterOsConnectionService;
use App\Support\RouterMetricHistory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Tests\TestCase;

class RouterMetricSamplingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // RouterInsight is #[Lazy] on the real page (2026-10-15, "this page
        // is heavy") -- the component tests below mount it directly and
        // assert on real mount()-driven content, so lazy loading's
        // placeholder-only mount needs disabling here.
        Livewire::withoutLazyLoading();
    }

    private function makeRouter(string $ip = '192.0.2.20'): Router
    {
        $tenant = Tenant::create(['company_name' => 'Demo ISP', 'owner_email' => 'owner@example.com']);
        $shop = Shop::create(['tenant_id' => $tenant->id, 'name' => 'Demo Shop']);

        return Router::create([
            'shop_id' => $shop->id,
            'name' => 'Metrics Router',
            'nas_identifier' => 'metrics-router',
            'wireguard_internal_ip' => $ip,
            'shared_secret' => 'radius-secret',
        ]);
    }

    public function test_sampling_an_unreachable_router_still_records_a_row(): void
    {
        $router = $this->makeRouter();

        $sample = app(RouterMetricSamplingService::class)->sample($router);

        $this->assertDatabaseHas('router_metric_samples', [
            'id' => $sample->id,
            'router_id' => $router->id,
        ]);
        // The reserved documentation-only test IP never responds.
        $this->assertNull($sample->latency_ms);
        $this->assertNull($sample->cpu_percent);
    }

    public function test_ping_latency_returns_a_value_for_localhost(): void
    {
        $latency = app(RouterMetricSamplingService::class)->pingLatencyMs('127.0.0.1');

        $this->assertIsInt($latency);
        $this->assertGreaterThanOrEqual(0, $latency);
    }

    /**
     * Regression coverage for a live 2026-09-27 report: sample() used to
     * ping wireguard_internal_ip only, so a tunnel_mode=zerotier router
     * (whose wireguard_internal_ip is stored but never actually used) never
     * produced a real latency reading regardless of its actual, working
     * ZeroTier connectivity. A router with only a reachable ZeroTier IP
     * (127.0.0.1, guaranteed to respond) and an unreachable WireGuard IP
     * (the reserved documentation-only test range) must still get a
     * non-null latency from the ZeroTier fallback.
     */
    public function test_sampling_a_zerotier_only_router_pings_the_zerotier_ip(): void
    {
        $tenant = Tenant::create(['company_name' => 'Demo ISP', 'owner_email' => 'owner@example.com']);
        $shop = Shop::create(['tenant_id' => $tenant->id, 'name' => 'Demo Shop']);

        $router = Router::create([
            'shop_id' => $shop->id,
            'name' => 'ZeroTier Metrics Router',
            'nas_identifier' => 'zerotier-metrics-router',
            'wireguard_internal_ip' => '192.0.2.30',
            'shared_secret' => 'radius-secret',
            'tunnel_mode' => 'zerotier',
            'zerotier_ip' => '127.0.0.1',
        ]);

        $sample = app(RouterMetricSamplingService::class)->sample($router);

        $this->assertNotNull($sample->latency_ms);
    }

    public function test_metric_history_buckets_samples_into_a_series(): void
    {
        $router = $this->makeRouter();

        RouterMetricSample::create([
            'router_id' => $router->id,
            'cpu_percent' => 10,
            'ram_used_bytes' => 50 * 1048576,
            'ram_total_bytes' => 100 * 1048576,
            'latency_ms' => 5,
            'sampled_at' => now()->subHours(2),
        ]);
        RouterMetricSample::create([
            'router_id' => $router->id,
            'cpu_percent' => 30,
            'ram_used_bytes' => 70 * 1048576,
            'ram_total_bytes' => 100 * 1048576,
            'latency_ms' => 15,
            'sampled_at' => now()->subHours(1),
        ]);

        $series = app(RouterMetricHistory::class)->series($router, Carbon::now()->subDay(), Carbon::now());

        $this->assertNotEmpty($series);
        $totalCpu = collect($series)->sum('cpu_percent');
        $this->assertEqualsWithDelta(40, $totalCpu, 0.01);
    }

    public function test_router_insight_component_shows_error_for_unreachable_router(): void
    {
        $router = $this->makeRouter();
        $user = User::factory()->create(['role' => 'super_admin', 'is_active' => true]);

        Livewire::actingAs($user)
            ->test(RouterInsight::class, ['router' => $router])
            ->assertSet('liveResource', null)
            ->assertSee('Could not reach this router');
    }

    /**
     * 2026-12-11, direct request ("graphic look alike of router based on
     * the model"): the same opportunistic board-name persistence as
     * RouterHardwareDetectionTest's own equivalent for detectHardware() --
     * this is the OTHER place this app already fetches it, and it should
     * be just as safe to rely on.
     */
    public function test_router_insight_persists_the_detected_board_name_on_a_successful_live_read(): void
    {
        $router = $this->makeRouter();
        $user = User::factory()->create(['role' => 'super_admin', 'is_active' => true]);

        $this->mock(RouterOsConnectionService::class, function ($mock): void {
            $mock->shouldReceive('systemResource')->andReturn([
                'success' => true,
                'cpu_percent' => 12,
                'ram_used_bytes' => 10,
                'ram_total_bytes' => 100,
                'disk_used_bytes' => 10,
                'disk_total_bytes' => 100,
                'uptime_seconds' => 3600,
                'board_name' => 'hAP ax3',
                'version' => '7.18.2 (stable)',
            ]);
            $mock->shouldReceive('systemHealth')->andReturn(['success' => false]);
        });

        Livewire::actingAs($user)->test(RouterInsight::class, ['router' => $router]);

        $this->assertSame('hAP ax3', $router->fresh()->detected_board_name);
    }

    public function test_router_insight_shows_history_once_samples_exist(): void
    {
        $router = $this->makeRouter();
        $user = User::factory()->create(['role' => 'super_admin', 'is_active' => true]);

        RouterMetricSample::create([
            'router_id' => $router->id,
            'cpu_percent' => 10,
            'latency_ms' => 5,
            'sampled_at' => now()->subDays(2),
        ]);
        RouterMetricSample::create([
            'router_id' => $router->id,
            'cpu_percent' => 20,
            'latency_ms' => 8,
            'sampled_at' => now()->subHour(),
        ]);

        Livewire::actingAs($user)
            ->test(RouterInsight::class, ['router' => $router])
            ->call('setRange', '7d')
            ->assertSee('Latency to router');
    }
}
