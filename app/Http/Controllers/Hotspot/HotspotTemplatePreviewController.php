<?php

namespace App\Http\Controllers\Hotspot;

use App\Http\Controllers\Controller;
use App\Models\Package;
use App\Models\Router;
use App\Models\Shop;
use App\Support\BillingPlanLimits;
use App\Support\HotspotTemplateCatalog;
use App\Support\PaymentGatewayCatalog;
use App\Support\PortalDesign;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * "can we have preview of the template on mobile" (2026-12-12) -- a
 * read-only, no-side-effects rendering of the exact same hotspot.portal
 * view a real customer would see, so a tenant can compare templates
 * before committing. Reached only via a Laravel signed URL (minted by
 * Api\HotspotTemplateController::previewUrl() after that endpoint's own
 * TenantAccess::assertShop() check), not the normal admin auth guard --
 * the mobile app has no web session cookie to carry, and a signed URL is
 * the standard Laravel mechanism for exactly this "share a temporary link
 * to a protected resource" shape. The signature itself is what prevents
 * viewing another tenant's shop; nothing sensitive beyond what a real
 * customer standing at that hotspot would already see is exposed here.
 *
 * Deliberately renders real shop data (branding, real packages when any
 * exist) for fidelity, but never a real router/customer session -- every
 * submit button is force-disabled by the view's own previewMode flag, so
 * nothing here can ever trigger a real payment/voucher/trial grant.
 */
class HotspotTemplatePreviewController extends Controller
{
    public function show(Request $request, Shop $shop): View
    {
        $shop->loadMissing('tenant');

        $validated = $request->validate([
            'template' => ['nullable', 'string'],
            'hide_powered_by' => ['nullable', 'boolean'],
            'design' => ['nullable', 'string', 'max:2000'],
        ]);

        // Unlike the real portal (which silently falls back for an
        // unentitled tenant), a preview shows exactly what was asked --
        // it's the comparison/upsell tool itself, so a locked template
        // still needs to be visible to look at.
        $requestedTemplate = $validated['template'] ?? $shop->hotspot_template;
        $hotspotTemplate = HotspotTemplateCatalog::isValidKey($requestedTemplate)
            ? $requestedTemplate
            : HotspotTemplateCatalog::DEFAULT_KEY;

        $router = $shop->routers()->first() ?? new Router([
            'shop_id' => $shop->id,
            'nas_identifier' => 'preview',
            'wireguard_internal_ip' => null,
        ]);

        $packages = $shop->packages()->where('is_active', true)->get();
        if ($packages->isEmpty()) {
            $packages = collect([
                new Package([
                    'name' => 'Daily 5GB',
                    'price' => 500,
                    'currency' => $shop->tenant?->currencyCode() ?? 'NGN',
                    'limit_uptime_seconds' => 86400,
                    'data_limit_bytes' => 5368709120,
                    'speed_limit_profile' => '10M/10M',
                ]),
                new Package([
                    'name' => 'Weekly 20GB',
                    'price' => 2000,
                    'currency' => $shop->tenant?->currencyCode() ?? 'NGN',
                    'limit_uptime_seconds' => 604800,
                    'data_limit_bytes' => 21474836480,
                    'speed_limit_profile' => '10M/10M',
                ]),
                new Package([
                    'name' => 'Monthly Unlimited',
                    'price' => 8000,
                    'currency' => $shop->tenant?->currencyCode() ?? 'NGN',
                    'limit_uptime_seconds' => 2592000,
                    'data_limit_bytes' => null,
                    'speed_limit_profile' => '20M/20M',
                ]),
            ]);
        }

        $macAddress = 'PREVIEW-0000';

        return view('hotspot.portal', [
            'router' => $router,
            'shop' => $shop,
            'packages' => $packages,
            'macAddress' => $macAddress,
            'loginUrl' => null,
            'originalUrl' => null,
            'trialUsesRemaining' => $shop->trial_enabled
                ? $shop->trialUsesRemainingToday($macAddress)
                : null,
            'activeTrialSubscription' => null,
            'poweredByText' => config('app.name'),
            'hotspotTemplate' => $hotspotTemplate,
            // Like the locked-template rule above, a preview always shows
            // the saved design so a tenant can see it before upgrading.
            // Unsaved choices from the editor's live preview, layered on top.
            'portalDesign' => PortalDesign::withPreviewOverrides(PortalDesign::resolve($shop, true), $validated['design'] ?? null),
            'hidePoweredBy' => BillingPlanLimits::tenantSupportsFeature($shop->tenant, 'remove_powered_by') && (bool) ($validated['hide_powered_by'] ?? $shop->hide_powered_by),
            'bankTransferFallback' => (array) ($shop->paymentGatewaySettings()[PaymentGatewayCatalog::MANUAL_BANK] ?? []),
            'previewMode' => true,
            // 2026-12-14: the preview is meant to show exactly what a real
            // customer at this shop would see -- unlike the premium-
            // template-locking case above (a deliberate exception so the
            // upsell tool stays visible), online_payments_enabled isn't
            // something to preview around, so this just mirrors the real
            // portal's own value.
            'onlinePaymentsEnabled' => $shop->onlinePaymentsAvailable(),
            'freeAccessAllowed' => $shop->onlinePaymentsSwitchedOn(),
        ]);
    }
}
