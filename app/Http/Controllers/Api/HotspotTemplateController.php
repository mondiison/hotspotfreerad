<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Shop;
use App\Services\HotspotTemplateService;
use App\Support\BillingPlanLimits;
use App\Support\HotspotTemplateCatalog;
use App\Support\TenantAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * "custom hotspot login screen, template builder... web admin AND mobile
 * from day one" (2026-12-12) -- the mobile sibling of
 * Livewire\Admin\HotspotTemplateEditor, same HotspotTemplateService/
 * HotspotTemplateCatalog underneath so the two can't drift apart.
 */
class HotspotTemplateController extends Controller
{
    public function show(Request $request, Shop $shop): JsonResponse
    {
        TenantAccess::assertShop($shop, $request->user());

        return response()->json($this->payload($shop, $request));
    }

    public function update(Request $request, Shop $shop, HotspotTemplateService $templates): JsonResponse
    {
        TenantAccess::assertShop($shop, $request->user());

        $data = $request->validate($templates->rules());

        try {
            $templates->update($shop, $data, $request->user());
        } catch (ValidationException $exception) {
            return response()->json([
                'message' => $exception->errors()['billing'][0] ?? 'Could not save.',
                'errors' => $exception->errors(),
            ], 422);
        }

        return response()->json($this->payload($shop->fresh(), $request));
    }

    private function payload(Shop $shop, Request $request): array
    {
        return [
            'hotspot_template' => $shop->hotspot_template,
            'hide_powered_by' => (bool) $shop->hide_powered_by,
            'premium_unlocked' => BillingPlanLimits::planSupportsFeature($request->user(), 'premium_hotspot_templates'),
            'templates' => collect(HotspotTemplateCatalog::all())->map(fn (array $template, string $key): array => [
                'key' => $key,
                'label' => $template['label'],
                'description' => $template['description'],
                'is_premium' => $template['is_premium'],
            ])->values(),
        ];
    }
}
