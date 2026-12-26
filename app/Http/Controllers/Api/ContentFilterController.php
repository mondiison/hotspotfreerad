<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Router;
use App\Models\Shop;
use App\Models\User;
use App\Services\ContentFilterService;
use App\Support\BillingPlanLimits;
use App\Support\ContentFilter;
use App\Support\TenantAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** A shop's content filter for the mobile app (2026-12-26). */
class ContentFilterController extends Controller
{
    public function show(Request $request, Shop $shop): JsonResponse
    {
        TenantAccess::assertShop($shop, $request->user());

        return response()->json(['data' => self::payload($shop, $request->user())]);
    }

    public function update(Request $request, Shop $shop, ContentFilterService $filter): JsonResponse
    {
        $data = $request->validate($filter->rules());
        $filter->update($shop, $data, $request->user());

        return response()->json(['data' => self::payload($shop->refresh(), $request->user())]);
    }

    /** @return array<string, mixed> */
    public static function payload(Shop $shop, User $user): array
    {
        return [
            'settings' => ContentFilter::settingsFor($shop),
            'allowed' => BillingPlanLimits::planSupportsFeature($user, 'content_filter'),
            'categories' => collect(ContentFilter::categories())->map(fn (array $category, string $key): array => [
                'key' => $key,
                'label' => $category['label'],
                'description' => $category['description'],
                'site_count' => count($category['domains']),
            ])->values(),
            'routers' => self::routerStatuses($shop),
        ];
    }

    /** @return list<array{id: int, name: string, status: string, error: ?string, synced_at: ?string}> */
    public static function routerStatuses(Shop $shop): array
    {
        return Router::query()->where('shop_id', $shop->id)->orderBy('name')->get()
            ->map(function (Router $router) use ($shop): array {
                $upToDate = $shop->content_filter_updated_at === null
                    || ($router->content_filter_synced_at && $router->content_filter_synced_at->gte($shop->content_filter_updated_at));

                return [
                    'id' => $router->id,
                    'name' => $router->name,
                    'status' => $upToDate ? 'applied' : ($router->content_filter_sync_error ? 'failed' : 'pending'),
                    'error' => $upToDate ? null : $router->content_filter_sync_error,
                    'synced_at' => $router->content_filter_synced_at?->toIso8601String(),
                ];
            })->values()->all();
    }
}
