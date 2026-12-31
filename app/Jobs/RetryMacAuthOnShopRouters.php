<?php

namespace App\Jobs;

use App\Models\Router;
use App\Services\RouterOsConnectionService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Removes a device's unauthorized hotspot host entry on every router of
 * its shop, so the router asks RADIUS about it again on the device's next
 * request -- see RouterOsConnectionService::forgetHotspotHost(). Queued
 * so registering a device never waits on a router round trip; best-effort,
 * an unreachable router is simply skipped.
 */
class RetryMacAuthOnShopRouters implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public function __construct(
        public readonly int $shopId,
        public readonly string $macAddress,
    ) {}

    public static function dispatchIfEnabled(?int $shopId, ?string $macAddress): void
    {
        if (! config('hotspot.retry_mac_auth') || ! $shopId || blank($macAddress)) {
            return;
        }

        self::dispatch($shopId, $macAddress);
    }

    public function handle(RouterOsConnectionService $routerOs): void
    {
        Router::query()
            ->where('shop_id', $this->shopId)
            ->get()
            ->filter(fn (Router $router) => $routerOs->isConfigured($router))
            ->each(fn (Router $router) => $routerOs->forgetHotspotHost($router, $this->macAddress));
    }
}
