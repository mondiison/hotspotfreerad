<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Shop;
use App\Services\HotspotTemplateService;
use App\Support\BillingPlanLimits;
use App\Support\HotspotTemplateCatalog;
use App\Support\PortalDesign;
use App\Support\TenantAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\URL;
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

    /** Phase 3 (2026-12-18): save the structured portal design. */
    public function updateDesign(Request $request, Shop $shop, HotspotTemplateService $templates): JsonResponse
    {
        TenantAccess::assertShop($shop, $request->user());

        $data = $request->validate(PortalDesign::rules());

        try {
            $templates->updateDesign($shop, $data, $request->user());
        } catch (ValidationException $exception) {
            return response()->json([
                'message' => $exception->errors()['billing'][0] ?? 'Could not save.',
                'errors' => $exception->errors(),
            ], 422);
        }

        return response()->json($this->payload($shop->fresh(), $request));
    }

    public function uploadBackground(Request $request, Shop $shop, HotspotTemplateService $templates): JsonResponse
    {
        TenantAccess::assertShop($shop, $request->user());

        $request->validate(['background' => ['required', 'image', 'mimes:jpg,jpeg,png,webp', 'max:8192']]);

        try {
            $templates->updateBackground($shop, $request->file('background'), $request->user());
        } catch (ValidationException $exception) {
            return response()->json([
                'message' => $exception->errors()['billing'][0] ?? 'Could not upload.',
                'errors' => $exception->errors(),
            ], 422);
        }

        return response()->json($this->payload($shop->fresh(), $request));
    }

    public function removeBackground(Request $request, Shop $shop, HotspotTemplateService $templates): JsonResponse
    {
        TenantAccess::assertShop($shop, $request->user());

        $templates->removeBackground($shop);

        return response()->json($this->payload($shop->fresh(), $request));
    }

    /**
     * "can we have preview of the template on mobile" (2026-12-12) --
     * mints a short-lived Laravel signed URL to
     * HotspotTemplatePreviewController rather than handing the mobile app
     * a bearer token it would have to leak into a plain web URL. The
     * signature itself is the access control on that route (it's outside
     * the admin auth guard entirely, since a WebView has no session
     * cookie to carry) -- this is the one place that check actually
     * happens, via the same TenantAccess::assertShop() every other action
     * here already uses.
     */
    public function previewUrl(Request $request, Shop $shop): JsonResponse
    {
        TenantAccess::assertShop($shop, $request->user());

        $validated = $request->validate([
            'template' => ['required', 'string', 'in:'.implode(',', array_keys(HotspotTemplateCatalog::all()))],
            'hide_powered_by' => ['nullable', 'boolean'],
            // Live preview (2026-12-18): not-yet-saved design choices, so the
            // preview shows what the editor shows before Save is tapped.
            'design' => ['nullable', 'array'],
        ]);

        $url = URL::temporarySignedRoute('hotspot-template-preview', now()->addMinutes(15), array_filter([
            'shop' => $shop->id,
            'template' => $validated['template'],
            'hide_powered_by' => (int) ($validated['hide_powered_by'] ?? false),
            'design' => PortalDesign::encodePreviewOverrides((array) ($validated['design'] ?? [])),
        ], fn ($value) => $value !== null));

        return response()->json(['url' => $url]);
    }

    private function payload(Shop $shop, Request $request): array
    {
        return [
            'hotspot_template' => $shop->hotspot_template,
            'hide_powered_by' => (bool) $shop->hide_powered_by,
            'premium_unlocked' => BillingPlanLimits::planSupportsFeature($request->user(), 'premium_hotspot_templates'),
            'powered_by_removable' => BillingPlanLimits::planSupportsFeature($request->user(), 'remove_powered_by'),
            'design_unlocked' => BillingPlanLimits::planSupportsFeature($request->user(), 'portal_customization'),
            'design' => collect(PortalDesign::resolve($shop, true))->except('background_path')->all(),
            'fonts' => PortalDesign::FONTS,
            'templates' => collect(HotspotTemplateCatalog::all())->map(fn (array $template, string $key): array => [
                'key' => $key,
                'label' => $template['label'],
                'description' => $template['description'],
                'is_premium' => $template['is_premium'],
            ])->values(),
        ];
    }
}
