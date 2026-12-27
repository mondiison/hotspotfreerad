<?php

namespace Tests\Unit;

use App\Models\Router;
use App\Models\RouterMetricSample;
use App\Models\Shop;
use App\Models\Tenant;
use App\Support\RadiusAccountingStats;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Regression coverage for a live 2026-09-23 report: a ZeroTier-only
 * router's radacct rows are keyed to its zerotier_ip, not
 * wireguard_internal_ip -- RadiusAccountingStats used to only ever match
 * against wireguard_internal_ip, so such a router showed "No accounting
 * yet"/"Last seen never" permanently regardless of real traffic.
 */
class RadiusAccountingStatsTest extends TestCase
{
    use RefreshDatabase;

    private function shop(): Shop
    {
        $tenant = Tenant::create(['company_name' => 'Demo ISP', 'owner_email' => 'owner@example.com']);

        return Shop::create(['tenant_id' => $tenant->id, 'name' => 'Demo Shop']);
    }

    private function insertSession(string $nasIp, string $acctUniqueId, ?string $stopTime = null): void
    {
        DB::table('radacct')->insert([
            'acctsessionid' => 'session-'.$acctUniqueId,
            'acctuniqueid' => $acctUniqueId,
            'username' => 'AA:BB:CC:DD:EE:FF',
            'nasipaddress' => $nasIp,
            'acctstarttime' => now()->subMinutes(2),
            'acctupdatetime' => now()->subMinute(),
            'acctstoptime' => $stopTime,
        ]);
    }

    public function test_it_detects_recent_activity_over_the_wireguard_ip(): void
    {
        $router = Router::create([
            'shop_id' => $this->shop()->id,
            'name' => 'WireGuard Router',
            'nas_identifier' => 'wg-router',
            'wireguard_internal_ip' => '10.8.0.20',
            'shared_secret' => 'radius-secret',
        ]);

        $this->insertSession('10.8.0.20', 'wg-session-1');

        $refreshed = app(RadiusAccountingStats::class)->refreshRouterHealth(
            Router::query()->whereKey($router->id)->get()
        )->first();

        $this->assertTrue($refreshed->is_online);
        $this->assertNotNull($refreshed->last_seen_at);
    }

    public function test_it_detects_recent_activity_over_the_zerotier_ip_for_a_zerotier_only_router(): void
    {
        $router = Router::create([
            'shop_id' => $this->shop()->id,
            'name' => 'ZeroTier Router',
            'nas_identifier' => 'zt-router',
            'wireguard_internal_ip' => '10.8.0.21',
            'shared_secret' => 'radius-secret',
            'tunnel_mode' => 'zerotier',
            'zerotier_ip' => '10.9.0.21',
        ]);

        // Traffic only ever arrives from the ZeroTier IP -- wireguard_internal_ip
        // is a stored-but-unused value for a zerotier-only router.
        $this->insertSession('10.9.0.21', 'zt-session-1');

        $refreshed = app(RadiusAccountingStats::class)->refreshRouterHealth(
            Router::query()->whereKey($router->id)->get()
        )->first();

        $this->assertTrue($refreshed->is_online);
        $this->assertNotNull($refreshed->last_seen_at);
    }

    public function test_summary_and_online_sessions_also_match_the_zerotier_ip(): void
    {
        $router = Router::create([
            'shop_id' => $this->shop()->id,
            'name' => 'ZeroTier Router',
            'nas_identifier' => 'zt-router-2',
            'wireguard_internal_ip' => '10.8.0.22',
            'shared_secret' => 'radius-secret',
            'tunnel_mode' => 'zerotier',
            'zerotier_ip' => '10.9.0.22',
        ]);

        $this->insertSession('10.9.0.22', 'zt-session-2');

        $stats = app(RadiusAccountingStats::class);
        $routers = Router::query()->whereKey($router->id)->get();

        $summary = $stats->summary($routers);
        $this->assertSame(1, $summary['active_session_count']);

        $sessions = $stats->onlineSessions($routers);
        $this->assertCount(1, $sessions);
        $this->assertSame('ZeroTier Router', $sessions->first()->router_name);
    }

    public function test_a_router_with_no_matching_accounting_rows_reports_no_data_yet(): void
    {
        $router = Router::create([
            'shop_id' => $this->shop()->id,
            'name' => 'Idle Router',
            'nas_identifier' => 'idle-router',
            'wireguard_internal_ip' => '10.8.0.23',
            'shared_secret' => 'radius-secret',
        ]);

        $refreshed = app(RadiusAccountingStats::class)->refreshRouterHealth(
            Router::query()->whereKey($router->id)->get()
        )->first();

        $this->assertFalse($refreshed->is_online);
        $this->assertSame('No data yet', $refreshed->detected_status);
    }

    /**
     * Regression coverage for a live 2026-09-27 report: a router with zero
     * customers currently connected (no active accounting session at all)
     * is not the same thing as a router that's actually down, but the old
     * "online = has an active accounting session" check couldn't tell them
     * apart. A fresh, reachable heartbeat sample (hotspot:sample-router-metrics)
     * now counts as online on its own, independent of accounting activity.
     */
    /**
     * 2026-12-27, live report: a router that went down kept showing Online.
     * Three missed one-minute heartbeats must turn it Offline, and its
     * never-closed customer session must not keep it online.
     */
    public function test_three_missed_heartbeats_mark_a_router_offline_despite_an_open_session(): void
    {
        $router = Router::create([
            'shop_id' => $this->shop()->id,
            'name' => 'Down Router',
            'nas_identifier' => 'down-router',
            'wireguard_internal_ip' => '10.8.0.30',
            'shared_secret' => 'radius-secret',
        ]);

        // Last good ping 5 minutes ago, then failed checks every minute since.
        RouterMetricSample::create(['router_id' => $router->id, 'latency_ms' => 9, 'sampled_at' => now()->subMinutes(5)]);
        foreach ([4, 3, 2, 1] as $minutesAgo) {
            RouterMetricSample::create(['router_id' => $router->id, 'latency_ms' => null, 'sampled_at' => now()->subMinutes($minutesAgo)]);
        }
        // A customer session left open when the power went, last heard from an hour ago.
        DB::table('radacct')->insert([
            'acctsessionid' => 'stale', 'acctuniqueid' => 'stale-1', 'username' => 'AA:BB:CC:DD:EE:01',
            'nasipaddress' => '10.8.0.30', 'acctstarttime' => now()->subHours(2), 'acctupdatetime' => now()->subHour(), 'acctstoptime' => null,
        ]);

        $refreshed = app(RadiusAccountingStats::class)->refreshRouterHealth(Router::query()->whereKey($router->id)->get())->first();

        $this->assertFalse($refreshed->is_online);
        $this->assertSame('Offline', $refreshed->detected_status);
        $this->assertTrue($refreshed->last_seen_at->between(now()->subMinutes(6), now()->subMinutes(4)));
    }

    public function test_a_ping_within_the_last_three_minutes_keeps_it_online(): void
    {
        $router = Router::create([
            'shop_id' => $this->shop()->id,
            'name' => 'Blip Router',
            'nas_identifier' => 'blip-router',
            'wireguard_internal_ip' => '10.8.0.31',
            'shared_secret' => 'radius-secret',
        ]);

        // Two missed beats is not enough to call it down.
        RouterMetricSample::create(['router_id' => $router->id, 'latency_ms' => 9, 'sampled_at' => now()->subMinutes(3)]);
        RouterMetricSample::create(['router_id' => $router->id, 'latency_ms' => null, 'sampled_at' => now()->subMinutes(2)]);
        RouterMetricSample::create(['router_id' => $router->id, 'latency_ms' => null, 'sampled_at' => now()->subMinute()]);

        $refreshed = app(RadiusAccountingStats::class)->refreshRouterHealth(Router::query()->whereKey($router->id)->get())->first();

        $this->assertSame('Online', $refreshed->detected_status);
    }

    public function test_fresh_radius_activity_keeps_a_router_online_when_pings_are_blocked(): void
    {
        $router = Router::create([
            'shop_id' => $this->shop()->id,
            'name' => 'No Ping Router',
            'nas_identifier' => 'noping-router',
            'wireguard_internal_ip' => '10.8.0.32',
            'shared_secret' => 'radius-secret',
        ]);

        RouterMetricSample::create(['router_id' => $router->id, 'latency_ms' => null, 'sampled_at' => now()->subMinute()]);
        $this->insertSession('10.8.0.32', 'live-1');

        $refreshed = app(RadiusAccountingStats::class)->refreshRouterHealth(Router::query()->whereKey($router->id)->get())->first();

        $this->assertSame('Online', $refreshed->detected_status);
    }
    public function test_a_fresh_reachable_heartbeat_counts_as_online_with_no_accounting_activity(): void
    {
        $router = Router::create([
            'shop_id' => $this->shop()->id,
            'name' => 'Heartbeat Only Router',
            'nas_identifier' => 'heartbeat-router',
            'wireguard_internal_ip' => '10.8.0.24',
            'shared_secret' => 'radius-secret',
        ]);

        RouterMetricSample::create([
            'router_id' => $router->id,
            'latency_ms' => 12,
            'sampled_at' => now()->subMinutes(2),
        ]);

        $refreshed = app(RadiusAccountingStats::class)->refreshRouterHealth(
            Router::query()->whereKey($router->id)->get()
        )->first();

        $this->assertTrue($refreshed->is_online);
        $this->assertSame('Online', $refreshed->detected_status);
        $this->assertNotNull($refreshed->last_seen_at);
    }

    /**
     * A heartbeat sample that exists but is stale (older than the 15-minute
     * freshness window) or came back unreachable (null latency) must not
     * count as currently online -- only a recent, successful ping should.
     */
    public function test_a_stale_or_unreachable_heartbeat_does_not_count_as_online(): void
    {
        $router = Router::create([
            'shop_id' => $this->shop()->id,
            'name' => 'Stale Heartbeat Router',
            'nas_identifier' => 'stale-heartbeat-router',
            'wireguard_internal_ip' => '10.8.0.25',
            'shared_secret' => 'radius-secret',
        ]);

        RouterMetricSample::create([
            'router_id' => $router->id,
            'latency_ms' => 9,
            'sampled_at' => now()->subMinutes(30),
        ]);

        $refreshed = app(RadiusAccountingStats::class)->refreshRouterHealth(
            Router::query()->whereKey($router->id)->get()
        )->first();

        $this->assertFalse($refreshed->is_online);
        $this->assertNotSame('Online', $refreshed->detected_status);
    }

    /**
     * Regression coverage for a live 2026-10-05 report: a router offline
     * for two full days still showed "Recently seen ... 3 minutes ago".
     * sample() writes a row every 5 minutes regardless of whether the ping
     * actually succeeded -- a dead router being faithfully re-checked (and
     * failing) on schedule produced a steady stream of recent, but
     * unreachable (latency_ms=null), samples. sampled_at on those rows
     * means "last time we checked," not "last time it actually
     * responded," and must not be used as a last-seen signal on its own.
     */
    public function test_a_steady_stream_of_unreachable_samples_does_not_look_recently_seen(): void
    {
        $router = Router::create([
            'shop_id' => $this->shop()->id,
            'name' => 'Dead For Days Router',
            'nas_identifier' => 'dead-router',
            'wireguard_internal_ip' => '10.8.0.26',
            'shared_secret' => 'radius-secret',
        ]);

        // The router actually went dark two days ago, right after this last
        // genuinely successful ping.
        RouterMetricSample::create([
            'router_id' => $router->id,
            'latency_ms' => 15,
            'sampled_at' => now()->subDays(2),
        ]);

        // The scheduler has kept trying every 5 minutes since, each attempt
        // correctly recording "unreachable" -- but still a fresh row.
        RouterMetricSample::create([
            'router_id' => $router->id,
            'latency_ms' => null,
            'sampled_at' => now()->subMinutes(8),
        ]);
        RouterMetricSample::create([
            'router_id' => $router->id,
            'latency_ms' => null,
            'sampled_at' => now()->subMinutes(3),
        ]);

        $refreshed = app(RadiusAccountingStats::class)->refreshRouterHealth(
            Router::query()->whereKey($router->id)->get()
        )->first();

        $this->assertFalse($refreshed->is_online);
        $this->assertNotSame('Recently seen', $refreshed->detected_status);
        // 2026-12-27: monitoring is running and it isn't answering -- Offline.
        $this->assertSame('Offline', $refreshed->detected_status);
        // last_seen_at must reflect the last genuinely reachable sample
        // (two days ago), not the latest unreachable check-in attempt.
        $this->assertTrue($refreshed->last_seen_at->diffInHours(now()) >= 47);
    }

    /**
     * No reachable sample has ever existed at all (and no accounting
     * activity either) -- last_seen_at must stay null/unset, not pick up
     * an unreachable sample's own check-in timestamp.
     */
    public function test_only_unreachable_samples_never_sets_a_last_seen_timestamp(): void
    {
        $router = Router::create([
            'shop_id' => $this->shop()->id,
            'name' => 'Never Reachable Router',
            'nas_identifier' => 'never-reachable-router',
            'wireguard_internal_ip' => '10.8.0.27',
            'shared_secret' => 'radius-secret',
        ]);

        RouterMetricSample::create([
            'router_id' => $router->id,
            'latency_ms' => null,
            'sampled_at' => now()->subMinutes(3),
        ]);

        $refreshed = app(RadiusAccountingStats::class)->refreshRouterHealth(
            Router::query()->whereKey($router->id)->get()
        )->first();

        $this->assertFalse($refreshed->is_online);
        $this->assertNotSame('Recently seen', $refreshed->detected_status);
        $this->assertNull($refreshed->last_seen_at);
    }
}
