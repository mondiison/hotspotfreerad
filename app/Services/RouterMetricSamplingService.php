<?php

namespace App\Services;

use App\Models\Router;
use App\Models\RouterMetricSample;
use App\Models\User;
use App\Notifications\RouterAlertNotification;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Process;

class RouterMetricSamplingService
{
    private const CPU_ALERT_THRESHOLD = 85;

    private const RAM_ALERT_THRESHOLD = 85;

    /** Readings in a row (one a minute) before an alert is sent. */
    private const CONFIRM_SAMPLES = 3;

    /** At most one high CPU/RAM alert per router per this many minutes. */
    private const REPEAT_MINUTES = 60;

    public function __construct(private readonly RouterOsConnectionService $routerOs) {}

    /**
     * Samples one router: latency (ICMP ping from this host to the router,
     * no RouterOS API needed) plus, if API credentials are configured,
     * CPU/RAM/disk/uptime and hardware health. Always stores a row, even if
     * every value comes back null, so gaps are visible in the history
     * rather than silently missing. Fires alerts on state transitions (see
     * evaluateAlerts()) after the sample is saved.
     */
    public function sample(Router $router): RouterMetricSample
    {
        $previous = RouterMetricSample::query()
            ->where('router_id', $router->id)
            ->latest('sampled_at')
            ->first();

        $data = [
            'router_id' => $router->id,
            'latency_ms' => $this->pingReachableHost($router),
            'sampled_at' => now(),
        ];

        if ($this->routerOs->isConfigured($router)) {
            $resource = $this->routerOs->systemResource($router);

            if ($resource['success']) {
                $data['cpu_percent'] = $resource['cpu_percent'];
                $data['ram_used_bytes'] = $resource['ram_used_bytes'];
                $data['ram_total_bytes'] = $resource['ram_total_bytes'];
                $data['disk_used_bytes'] = $resource['disk_used_bytes'];
                $data['disk_total_bytes'] = $resource['disk_total_bytes'];
                $data['uptime_seconds'] = $resource['uptime_seconds'];
            }

            $health = $this->routerOs->systemHealth($router);

            if ($health['success'] && filled($health['fields'])) {
                $data['health'] = $health['fields'];
            }
        }

        $sample = RouterMetricSample::create($data);

        $this->evaluateAlerts($router, $previous, $sample);

        return $sample;
    }

    /**
     * Alerting with confirmation (2026-12-28). The first version alerted on
     * every crossing between two consecutive samples, which became noisy
     * once routers were sampled every minute: one dropped ping sent an
     * "offline" and an "online" email, and a CPU hovering around 85% sent a
     * "high CPU" email every other minute -- each to every super admin and
     * tenant admin, enough to hit the mail provider's sending limit.
     *
     * Now:
     * - Offline only after CONFIRM_SAMPLES unreachable samples in a row,
     *   and only for a router that has been reachable before.
     * - "Back online" only when an offline alert was actually sent.
     * - High CPU/RAM only after CONFIRM_SAMPLES high samples in a row, once
     *   per episode (it must drop below the threshold to reset) and at most
     *   once per REPEAT_MINUTES for the same router.
     * State lives in the cache under router-alert:{id}:*.
     */
    private function evaluateAlerts(Router $router, ?RouterMetricSample $previous, RouterMetricSample $current): void
    {
        $recent = RouterMetricSample::query()
            ->where('router_id', $router->id)
            ->where('sampled_at', '<=', $current->sampled_at)
            ->orderByDesc('sampled_at')
            ->orderByDesc('id')
            ->limit(self::CONFIRM_SAMPLES)
            ->get();
        $confirmed = fn (callable $test): bool => $recent->count() >= self::CONFIRM_SAMPLES && $recent->every($test);

        $offlineKey = "router-alert:{$router->id}:offline";
        if ($current->latency_ms !== null) {
            if (Cache::pull($offlineKey)) {
                $this->notify($router, RouterAlertNotification::TYPE_ONLINE, "{$router->name} is responding to ping again.");
            }
        } elseif (! Cache::has($offlineKey) && $confirmed(fn (RouterMetricSample $s): bool => $s->latency_ms === null)) {
            $wasReachableBefore = RouterMetricSample::query()
                ->where('router_id', $router->id)
                ->whereNotNull('latency_ms')
                ->where('sampled_at', '<', $recent->last()->sampled_at)
                ->exists();

            if ($wasReachableBefore) {
                Cache::forever($offlineKey, now()->toIso8601String());
                $this->notify($router, RouterAlertNotification::TYPE_OFFLINE, "{$router->name} stopped responding to ping.");
            }
        }

        $this->thresholdAlert($router, 'high_cpu', $recent, $current, fn (RouterMetricSample $s) => $s->cpu_percent, self::CPU_ALERT_THRESHOLD, RouterAlertNotification::TYPE_HIGH_CPU, 'CPU');
        $this->thresholdAlert($router, 'high_ram', $recent, $current, fn (RouterMetricSample $s) => $s->ramUsagePercent(), self::RAM_ALERT_THRESHOLD, RouterAlertNotification::TYPE_HIGH_RAM, 'RAM');
    }

    /** @param  Collection<int, RouterMetricSample>  $recent */
    private function thresholdAlert(Router $router, string $name, Collection $recent, RouterMetricSample $current, \Closure $read, int $threshold, string $type, string $label): void
    {
        $value = $read($current);
        if ($value === null) {
            return;
        }

        $episodeKey = "router-alert:{$router->id}:{$name}";
        if ($value < $threshold) {
            Cache::forget($episodeKey);

            return;
        }

        $sustained = $recent->count() >= self::CONFIRM_SAMPLES
            && $recent->every(fn (RouterMetricSample $s): bool => ($v = $read($s)) !== null && $v >= $threshold);

        if (! $sustained || Cache::has($episodeKey)) {
            return;
        }

        Cache::forever($episodeKey, now()->toIso8601String());
        if (! Cache::add("router-alert:{$router->id}:{$name}:cooldown", true, now()->addMinutes(self::REPEAT_MINUTES))) {
            return;
        }

        $this->notify($router, $type, "{$router->name} {$label} usage is {$value}% and has been high for ".self::CONFIRM_SAMPLES.' minutes.');
    }

    private function notify(Router $router, string $type, string $message): void
    {
        $recipients = $this->recipients($router);

        if ($recipients->isEmpty()) {
            return;
        }

        Notification::send($recipients, new RouterAlertNotification($router, $type, $message));
    }

    /**
     * Every super admin, plus the tenant admins for this router's tenant.
     */
    private function recipients(Router $router): Collection
    {
        $router->loadMissing('shop');

        return User::query()
            ->where('is_active', true)
            ->where(function ($query) use ($router): void {
                $query->where('role', 'super_admin')
                    ->orWhere(function ($query) use ($router): void {
                        $query->where('role', 'tenant_admin')->where('tenant_id', $router->shop?->tenant_id);
                    });
            })
            ->get();
    }

    /**
     * Pings every candidate host for this router's tunnel_mode in order
     * (WireGuard IP, then ZeroTier fallback), returning the first
     * successful latency -- mirrors `RouterOsConnectionService::
     * candidateHosts()`'s own "try each host until one works" pattern.
     * Confirmed live 2026-09-27: this used to always ping
     * `wireguard_internal_ip` specifically, so a `tunnel_mode=zerotier`
     * router (whose `wireguard_internal_ip` is a stored-but-unused value)
     * never once produced a real latency reading, permanently reporting it
     * unreachable to `RadiusAccountingStats::refreshRouterHealth()`'s
     * heartbeat check regardless of the router's actual, working ZeroTier
     * connectivity.
     */
    private function pingReachableHost(Router $router): ?int
    {
        foreach (RouterOsConnectionService::candidateHosts($router) as $host) {
            $latency = $this->pingLatencyMs($host);

            if ($latency !== null) {
                return $latency;
            }
        }

        return null;
    }

    /**
     * Shells out to the system `ping` binary (works as an unprivileged user
     * on both Linux and Windows, since raw ICMP normally needs root/admin
     * and the ping binary itself carries that permission) and parses the
     * round-trip time. Returns null on any failure -- an unreachable router
     * is a valid, expected sample, not an error to throw over.
     */
    public function pingLatencyMs(?string $host): ?int
    {
        if (blank($host)) {
            return null;
        }

        $command = PHP_OS_FAMILY === 'Windows'
            ? ['ping', '-n', '1', '-w', '2000', $host]
            : ['ping', '-c', '1', '-W', '2', $host];

        try {
            $result = Process::timeout(5)->run($command);
        } catch (\Throwable) {
            return null;
        }

        if (! $result->successful()) {
            return null;
        }

        if (preg_match('/time[=<]([\d.]+)\s*ms/i', $result->output(), $matches)) {
            return (int) round((float) $matches[1]);
        }

        return null;
    }
}
