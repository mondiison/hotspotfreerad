<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Shop;
use App\Services\PaymentSettingsService;
use App\Support\PaymentGatewayCatalog;
use App\Support\TenantAccess;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class PaymentSettingsController extends Controller
{
    public function index(Request $request): View
    {
        // 2026-12-14: a super admin can turn off online payments for a
        // cash/voucher-only tenant -- NavGroups::linkVisibleFor() already
        // hides the nav link, this is the real backstop if the route is
        // reached directly (a bookmark, a stale tab). A super admin's own
        // `tenant` is always null, so this never blocks them.
        abort_unless($request->user()->tenant?->online_payments_enabled ?? true, 403);

        $shops = TenantAccess::scopeShops(
            Shop::query()->with('tenant')->withCount('payments')->orderBy('name'),
            $request->user()
        )->get();

        return view('admin.payment-settings.index', [
            'shops' => $shops,
            'gateway' => PaymentGatewayCatalog::tenantProvider(),
            'gatewayOptions' => PaymentGatewayCatalog::gatewayOptions(),
            'webhookUrl' => route('hotspot.payment.webhook'),
            'callbackUrl' => route('hotspot.payment.callback'),
            'summary' => [
                'shops' => $shops->count(),
                'configured' => $shops->filter->hasCompleteFlutterwaveCredentials()->count(),
                'card_ready' => $shops->filter->hasFlutterwaveHostedCheckoutKey()->count(),
                'webhook_ready' => $shops->filter->hasFlutterwaveWebhookSecret()->count(),
            ],
        ]);
    }

    public function update(Request $request, Shop $shop, PaymentSettingsService $settings): RedirectResponse
    {
        abort_unless($request->user()->tenant?->online_payments_enabled ?? true, 403);

        $settings->update($shop, $settings->validated($request), $request->user());

        return redirect()->route('admin.payment-settings.index')->with('status', 'Payment settings updated for '.$shop->name.'.');
    }
}
