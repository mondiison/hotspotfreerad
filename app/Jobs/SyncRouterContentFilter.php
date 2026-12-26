<?php

namespace App\Jobs;

use App\Models\Router;
use App\Services\RouterOsConnectionService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Pushes the shop's content filter to one router (2026-12-26). Records
 * the result on the router so the settings screen can show whether each
 * router has it; an offline router is retried by hotspot:sync-content-filters.
 */
class SyncRouterContentFilter implements ShouldQueue
{
    use Queueable;

    public function __construct(public readonly int $routerId) {}

    public function handle(RouterOsConnectionService $routerOs): void
    {
        $router = Router::query()->with('shop.tenant')->find($this->routerId);
        if (! $router || ! $routerOs->isConfigured($router)) {
            return;
        }

        $result = $routerOs->syncContentFilter($router);
        $failed = collect($result['steps'])->first(fn (array $step): bool => ! $step['success']);

        $router->forceFill([
            'content_filter_synced_at' => $result['success'] ? now() : $router->content_filter_synced_at,
            'content_filter_sync_error' => $result['success'] ? null : mb_substr((string) ($failed['error'] ?? 'Router not reachable.'), 0, 500),
        ])->save();
    }
}
