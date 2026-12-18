<?php

namespace App\Support;

use App\Models\Router;
use App\Models\RouterMetricSample;
use Illuminate\Support\Carbon;

class RouterMetricHistory
{
    /**
     * CPU/RAM/disk/latency series for a router between two timestamps.
     * Buckets per minute for windows of 2 hours or less (samples are taken
     * every minute since 2026-12-10), hourly for 2 days or less, daily
     * otherwise. Bucketing
     * happens in PHP rather than SQL date-truncation functions, which
     * differ between SQLite (tests) and MySQL (production) -- the sample
     * volume here (one row per router per 5 minutes) is small enough that
     * this doesn't need to happen in the database.
     *
     * @return list<array{label: string, cpu_percent: ?float, ram_percent: ?float, disk_percent: ?float, latency_ms: ?float}>
     */
    public function series(Router $router, Carbon $from, Carbon $to): array
    {
        $samples = RouterMetricSample::query()
            ->where('router_id', $router->id)
            ->whereBetween('sampled_at', [$from, $to])
            ->orderBy('sampled_at')
            ->get();

        $hours = $from->diffInHours($to);
        $bucketFormat = match (true) {
            $hours <= 2 => 'Y-m-d H:i',
            $hours <= 48 => 'Y-m-d H:00',
            default => 'Y-m-d',
        };

        return $samples
            ->groupBy(fn (RouterMetricSample $sample): string => $sample->sampled_at->format($bucketFormat))
            ->map(function ($bucket, string $label): array {
                $cpuValues = $bucket->pluck('cpu_percent')->filter(fn ($v) => $v !== null);
                $ramValues = $bucket->map->ramUsagePercent()->filter(fn ($v) => $v !== null);
                $diskValues = $bucket->map->diskUsagePercent()->filter(fn ($v) => $v !== null);
                $latencyValues = $bucket->pluck('latency_ms')->filter(fn ($v) => $v !== null);

                return [
                    'label' => $label,
                    'cpu_percent' => $cpuValues->isNotEmpty() ? round($cpuValues->avg(), 1) : null,
                    'ram_percent' => $ramValues->isNotEmpty() ? round($ramValues->avg(), 1) : null,
                    'disk_percent' => $diskValues->isNotEmpty() ? round($diskValues->avg(), 1) : null,
                    'latency_ms' => $latencyValues->isNotEmpty() ? round($latencyValues->avg(), 1) : null,
                ];
            })
            ->values()
            ->all();
    }
}
