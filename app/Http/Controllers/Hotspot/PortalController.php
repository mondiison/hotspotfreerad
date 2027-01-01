<?php

namespace App\Http\Controllers\Hotspot;

use App\Http\Controllers\Controller;
use App\Jobs\RetryMacAuthOnShopRouters;
use App\Jobs\VerifyHotspotPaymentWebhook;
use App\Models\Customer;
use App\Models\Package;
use App\Models\Payment;
use App\Models\PosDevice;
use App\Models\PppoeSubscriber;
use App\Models\Router;
use App\Models\Subscription;
use App\Models\TrialRedemption;
use App\Models\TrustedWifiDevice;
use App\Models\Voucher;
use App\Services\FlutterwaveService;
use App\Services\HotspotPaymentConfirmationService;
use App\Services\ManualBankTransferService;
use App\Services\MikroTikProvisioningService;
use App\Services\Payments\HotspotHostedCheckoutManager;
use App\Services\RadiusProvisioningService;
use App\Services\VoucherManagementService;
use App\Support\BillingPlanLimits;
use App\Support\HotspotTemplateCatalog;
use App\Support\PaymentCommission;
use App\Support\PaymentGatewayCatalog;
use App\Support\PhoneNumbers;
use App\Support\PortalDesign;
use App\Support\QrCodeSvg;
use App\Support\SubscriptionBalance;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Throwable;

class PortalController extends Controller
{
    /**
     * Every RadiusProvisioningService::grantSubscriptionAccess() caller in
     * this codebase (paid subscriptions, voucher redemption, this debug
     * button, and the free trial below) uses this exact same literal value
     * -- confirmed live: show()'s "you already have an active subscription"
     * re-display branch further down hardcodes this same constant as the
     * password it resubmits to MikroTik's login endpoint, regardless of
     * which flow originally granted access. Giving the free trial a
     * genuinely different password here would silently break that re-login
     * for any device revisiting mid-trial (RADIUS would reject the
     * mismatched password), so this stays one shared value on purpose, not
     * split into a per-flow constant.
     */
    private const TEST_ACCESS_PASSWORD = 'authenticated_device_pass';

    /**
     * 2026-10-02: backs the customer self-service "scan this QR"/bookmark
     * link (see connect() below) -- set on every normal captive-portal visit
     * so a device that later revisits via connect() (from its own regular
     * browser, with real internet and no mac/nasid query params to go on)
     * can still be recognized. Laravel encrypts/signs every cookie by
     * default (nothing excludes this name), so its contents can't be
     * tampered with client-side; it's not treated as a secret either way --
     * just a MAC address and a shop id, neither sensitive on their own.
     */
    private const DEVICE_COOKIE = 'hotspot_device';

    /**
     * Fetched directly by a router's own `/tool fetch` command (see
     * RouterOsConnectionService::pushHotspotLoginPage()/pushNetworkLoginPage()),
     * not by a customer's browser -- this replaces the router's local
     * login.html with a stub that redirects into show() above, carrying
     * MikroTik's own login-time variables along.
     *
     * `?network=pos|staff|mgmt` (2026-09-27) selects the POS/Staff/Mgmt
     * stub variant instead of the default customer-hotspot one -- fetched
     * from a different html-directory (flash/pos/staff/mgmt) than the
     * customer hotspot's flash/hotspot, so each network's stub embeds its
     * own network marker into the redirect target. An invalid/missing value
     * falls back to the original, unmarked stub -- unchanged behavior for
     * the customer hotspot and for any router not yet re-provisioned.
     */
    public function loginPage(Request $request, MikroTikProvisioningService $provisioning): Response
    {
        $network = $request->query('network');
        $network = in_array($network, ['pos', 'staff', 'mgmt'], true) ? $network : null;

        return response($provisioning->hotspotLoginPageHtml($network))
            ->header('Content-Type', 'text/html');
    }

    public function show(Request $request, RadiusProvisioningService $radius): View
    {
        $validated = $request->validate([
            'mac' => ['nullable', 'string', 'max:64'],
            'nasid' => ['nullable', 'string', 'max:255'],
            'network' => ['nullable', 'string', 'in:pos,staff,mgmt'],
            'link-login' => ['nullable', 'string', 'max:2048'],
            'link-login-only' => ['nullable', 'string', 'max:2048'],
            'link-orig' => ['nullable', 'string', 'max:2048'],
        ]);

        if (blank($validated['mac'] ?? null) || blank($validated['nasid'] ?? null)) {
            return view('hotspot.missing-parameters', [
                'macAddress' => $validated['mac'] ?? null,
                'nasIdentifier' => $validated['nasid'] ?? null,
            ]);
        }

        $router = Router::query()
            ->with(['shop.tenant', 'shop.packages' => fn ($query) => $query
                ->where('is_active', true)
                ->whereIn('service_type', ['hotspot', 'both'])
                ->orderBy('price')])
            ->where('nas_identifier', $validated['nasid'])
            ->first();

        if (! $router) {
            return view('hotspot.unknown-router', [
                'macAddress' => $validated['mac'],
                'nasIdentifier' => $validated['nasid'],
            ]);
        }

        // 2026-10-09: read BEFORE the cookie is re-queued below, so this
        // still holds whatever MAC this same browser was last recognized
        // under -- the one signal that survives an iOS/Android
        // per-network MAC randomization event, since the cookie lives in
        // browser storage, untouched by the Wi-Fi radio changing its
        // address. renderForMac() uses it to auto-heal a stuck "paid but
        // no active subscription under this MAC" case when the shop has
        // opted into it.
        $previousMac = $this->deviceMacFromCookie($request, $router->shop_id);

        // 2026-10-02: lets a later visit to connect() (the QR/bookmark
        // self-service link) recognize this same device once it has real
        // internet and no mac/nasid query params to go on. Queued here
        // rather than on a specific response, so it rides along with
        // whichever view below actually renders.
        Cookie::queue(
            self::DEVICE_COOKIE,
            json_encode(['shop_id' => $router->shop_id, 'mac' => $validated['mac']]),
            60 * 24 * 90
        );

        return $this->renderForMac(
            $router,
            $validated['mac'],
            $validated['network'] ?? null,
            $this->mikrotikLoginUrl($validated),
            $validated['link-orig'] ?? null,
            $previousMac,
            $radius
        );
    }

    /**
     * 2026-10-02, direct request: a customer on the free trial (or any
     * returning customer) can only reach the captive-portal page while
     * their device is still unauthenticated -- the instant real internet
     * works, both iOS's Captive Network Assistant and Android's equivalent
     * auto-close their own locked-down sign-in browser, no matter what
     * dst/redirect this app sends them to. That's standard OS behavior on
     * every captive portal, not something fixable server-side. This route
     * (surfaced as a QR code/link on the router's own page and on the
     * trial's access-granted screen) gives a way back in from the
     * customer's *normal* browser once they're online: no mac/nasid query
     * params available here, so the device is identified from the cookie
     * show() already sets on every normal captive-portal visit instead.
     */
    public function connect(Request $request, string $token): View
    {
        $router = Router::query()
            ->with(['shop.tenant', 'shop.packages' => fn ($query) => $query
                ->where('is_active', true)
                ->whereIn('service_type', ['hotspot', 'both'])
                ->orderBy('price')])
            ->where('public_token', $token)
            ->first();

        if (! $router) {
            return view('hotspot.unknown-router', [
                'macAddress' => null,
                'nasIdentifier' => null,
            ]);
        }

        $mac = $this->deviceMacFromCookie($request, $router->shop_id);

        if (! $mac) {
            return view('hotspot.connect-first', [
                'router' => $router,
                'shop' => $router->shop,
            ]);
        }

        return $this->renderForMac($router, $mac, null, null, null);
    }

    /**
     * Shared by show() (query-param identified, mid captive-portal redirect)
     * and connect() (cookie identified, a customer's own regular browser) --
     * everything past "which router, which mac" is identical regardless of
     * how the device was identified. $previousMac/$radius are only ever
     * passed by show() -- connect() has no distinct "what the router says
     * right now" signal separate from the cookie's own mac, so there's
     * nothing for it to reconcile.
     */
    /**
     * A registered, active POS/Staff/Mgmt device only reaches this page when
     * the router is still holding an old "no" for its MAC (it joined before
     * it was registered). Tell the router to re-check it, so its next
     * request logs it in. At most once a minute per device.
     */
    private function retryMacAuthIfRegistered(Router $router, PosDevice|TrustedWifiDevice|null $device, string $mac): void
    {
        if (! $device || ! $device->isCurrentlyActive()) {
            return;
        }

        if (Cache::add('mac-auth-retry:'.strtoupper($mac), true, 60)) {
            RetryMacAuthOnShopRouters::dispatchIfEnabled($router->shop_id, $mac);
        }
    }

    private function renderForMac(Router $router, string $mac, ?string $network, ?string $loginUrl, ?string $originalUrl, ?string $previousMac = null, ?RadiusProvisioningService $radius = null): View
    {
        if ($radius && $previousMac && $previousMac !== $mac && $router->shop?->auto_recover_mac_changes) {
            $this->attemptAutomaticMacRecovery($router, $previousMac, $mac, $radius);
        }

        // A request carrying &network=pos|staff|mgmt came through that
        // network's own MAC-auth hotspot login page (2026-09-27), pushed by
        // RouterOsConnectionService::pushNetworkLoginPage() -- unlike the
        // legacy fallback chain below, this is definitive: an unrecognized
        // MAC here is NOT a hotspot customer, so it's shown "not allowed on
        // this network" rather than the package-purchase portal. A router
        // not yet re-provisioned with the new per-network stub (still using
        // the single customer-hotspot stub for every network) never sends
        // this param at all, so it falls through to the unchanged legacy
        // chain below instead.
        if ($network === 'pos') {
            $posDevice = PosDevice::query()
                ->with('package')
                ->where('shop_id', $router->shop_id)
                ->where('mac_address', strtoupper($mac))
                ->first();

            $this->retryMacAuthIfRegistered($router, $posDevice, $mac);

            return view('hotspot.pos-status', [
                'router' => $router,
                'shop' => $router->shop,
                'device' => $posDevice,
                'macAddress' => $mac,
            ]);
        }

        if (in_array($network, ['staff', 'mgmt'], true)) {
            $trustedDevice = TrustedWifiDevice::query()
                ->where('shop_id', $router->shop_id)
                ->where('mac_address', strtoupper($mac))
                ->first();

            $this->retryMacAuthIfRegistered($router, $trustedDevice, $mac);

            return view('hotspot.staff-wifi-status', [
                'router' => $router,
                'shop' => $router->shop,
                'device' => $trustedDevice,
                'networkLabel' => $network === 'mgmt' ? 'Management' : 'Staff',
                'macAddress' => $mac,
            ]);
        }

        $activeSubscription = Subscription::query()
            ->with('package')
            ->where('shop_id', $router->shop_id)
            ->where('mac_address', $mac)
            ->where('expires_at', '>', now())
            ->latest('expires_at')
            ->first();

        // 2026-09-30, direct report: a customer on the free trial was stuck
        // on this access-granted screen for the entire trial window with no
        // way back to the package grid, since this check couldn't tell a
        // real paid subscription apart from the trial's own hidden
        // is_system package. The whole point of the trial is to let someone
        // browse and buy a real package *during* it -- Subscription is keyed
        // on shop_id+mac_address, so a real purchase mid-trial already
        // overwrites this row seamlessly once they can actually reach the
        // portal to make it. A real (non-trial) active subscription still
        // shows access-granted as before -- there's nothing to upsell there.
        $activeTrialSubscription = $activeSubscription && $activeSubscription->package?->is_system
            ? $activeSubscription
            : null;

        if ($activeSubscription && ! $activeTrialSubscription) {
            return view('hotspot.access-granted', [
                'router' => $router,
                'package' => $activeSubscription->package,
                'subscription' => $activeSubscription,
                'macAddress' => $mac,
                'username' => $mac,
                'password' => self::TEST_ACCESS_PASSWORD,
                'loginUrl' => $loginUrl,
                'originalUrl' => $originalUrl,
                // 2026-10-02, direct request: a customer who's already
                // connected (the common case via connect(), where there's
                // no login left to perform at all) should be able to use
                // this same screen to check their remaining time/data, not
                // just see it once right after a fresh grant.
                'balance' => SubscriptionBalance::compute($activeSubscription),
            ]);
        }

        // A POS terminal has no hotspot Subscription at all (it's MAC-auth
        // only, no username/password form) -- confirmed live 2026-09-27 that
        // mms-pos-profile had no html-directory of its own, so a POS device
        // that fails MAC-auth (unregistered, or its package expired) landed
        // on this exact same generic customer portal, which then tried to
        // sell it a hotspot package that has nothing to do with its actual
        // problem. Checking for a registered PosDevice on this MAC/shop
        // before falling through to the generic portal needed no router-side
        // changes at all, since both paths already land here today. Kept as
        // a fallback for a router not yet re-provisioned with mms-pos-profile's
        // own flash/pos directory (see the network==='pos' branch above,
        // which now handles this more precisely once that's live).
        $posDevice = PosDevice::query()
            ->with('package')
            ->where('shop_id', $router->shop_id)
            ->where('mac_address', strtoupper($mac))
            ->first();

        if ($posDevice) {
            return view('hotspot.pos-status', [
                'router' => $router,
                'shop' => $router->shop,
                'device' => $posDevice,
                'macAddress' => $mac,
            ]);
        }

        // Same reasoning as the PosDevice fallback above, for Staff/Management
        // Wi-Fi trusted devices -- kept for a router not yet re-provisioned
        // with mms-staff-profile/mms-mgmt-profile's own flash/staff|mgmt
        // directories.
        $trustedDevice = TrustedWifiDevice::query()
            ->where('shop_id', $router->shop_id)
            ->where('mac_address', strtoupper($mac))
            ->first();

        if ($trustedDevice) {
            return view('hotspot.staff-wifi-status', [
                'router' => $router,
                'shop' => $router->shop,
                'device' => $trustedDevice,
                'networkLabel' => $trustedDevice->network === TrustedWifiDevice::NETWORK_MGMT ? 'Management' : 'Staff',
                'macAddress' => $mac,
            ]);
        }

        // "custom hotspot login screen, template builder... access to
        // templates should also be plan based" (2026-12-12) --
        // resolveForTenant() is what keeps this safe against a tenant
        // picking a premium template and then letting their platform
        // plan lapse/downgrade: the portal still renders, just silently
        // back on the free template, never a broken/blank page for a
        // real customer. hidePoweredBy is likewise only ever honored for
        // a tenant currently entitled to it, regardless of what's stored.
        $isPremiumTenant = BillingPlanLimits::tenantSupportsFeature($router->shop->tenant, 'premium_hotspot_templates');
        $hotspotTemplate = HotspotTemplateCatalog::resolveForTenant($router->shop->hotspot_template, $isPremiumTenant);

        return view('hotspot.portal', [
            'router' => $router,
            'shop' => $router->shop,
            'packages' => $router->shop->packages,
            'macAddress' => $mac,
            'loginUrl' => $loginUrl,
            'originalUrl' => $originalUrl,
            'trialUsesRemaining' => $router->shop->trial_enabled
                ? $router->shop->trialUsesRemainingToday($mac)
                : null,
            'activeTrialSubscription' => $activeTrialSubscription,
            'poweredByText' => config('app.name'),
            'hotspotTemplate' => $hotspotTemplate,
            'portalDesign' => PortalDesign::resolve($router->shop, BillingPlanLimits::tenantSupportsFeature($router->shop->tenant, 'portal_customization')),
            'hidePoweredBy' => BillingPlanLimits::tenantSupportsFeature($router->shop->tenant, 'remove_powered_by') && $router->shop->hide_powered_by,
            'previewMode' => false,
            // 2026-12-14, direct request: a super admin can turn off
            // online payments for a cash/voucher-only tenant -- when off,
            // the portal replaces every online "pay now" mechanism with
            // call/SMS/WhatsApp icons to request a code, keeping the
            // package list (informational) and the voucher-redeem box
            // (explicitly asked to stay).
            // Pay button: switched on (account + shop) AND something to charge
            // through (wallet or the shop's own gateway). Free trial/test
            // access follow only the switches (freeAccessAllowed).
            'onlinePaymentsEnabled' => $router->shop->onlinePaymentsAvailable(),
            'freeAccessAllowed' => $router->shop->onlinePaymentsSwitchedOn(),
            // 2026-11-09, direct request: a display-only fallback shown under
            // "Don't have a code?" -- paymentGatewaySettings() reads straight
            // off the TENANT, independent of this shop's own active gateway
            // column, since the fallback toggle is deliberately decoupled from
            // which gateway real checkout uses.
            'bankTransferFallback' => (array) ($router->shop->paymentGatewaySettings()[PaymentGatewayCatalog::MANUAL_BANK] ?? []),
        ]);
    }

    /**
     * 2026-10-09, direct request: purely a customer-experience
     * improvement -- a customer whose phone presented a new (randomized)
     * MAC no longer needs to contact support at all. Opt-in per shop
     * (shops.auto_recover_mac_changes, off by default -- the same
     * "capability toggle, not forced on" pattern allow_test_access/
     * trial_enabled already use for anything that changes the hotspot's
     * access posture), since this is a real trust-model decision a tenant
     * should consciously make, not a silent global behavior change.
     *
     * Reuses RadiusProvisioningService::changeSubscriptionMacAddress() --
     * the exact same method the admin-facing "Change device" action
     * calls -- so the RADIUS grant/revoke semantics are identical to the
     * manual path, just triggered automatically. Two guards keep this
     * bounded to "the same device, new MAC" rather than letting a stale
     * or shared cookie clobber someone else's access: the OLD mac must
     * still have a currently-active subscription (nothing to move
     * otherwise), and the NEW mac must NOT already have one of its own
     * (a device that already has real paid access under its current MAC
     * is left completely alone). Laravel signs/encrypts every cookie by
     * default, so a client can't forge an arbitrary {shop_id, mac} pair
     * without the app key -- at most, a leaked cookie could move the
     * single active subscription slot to whoever holds it next, the same
     * bounded risk the manual "Change device"/recovery-voucher admin
     * actions already carry, not something this automates into a new
     * class of risk. Not yet confirmed against a real device's MAC
     * rotation in production, matching this codebase's honesty pattern
     * for other freshly-added behavior.
     */
    private function attemptAutomaticMacRecovery(Router $router, string $previousMac, string $currentMac, RadiusProvisioningService $radius): void
    {
        $currentMacAlreadyActive = Subscription::query()
            ->where('shop_id', $router->shop_id)
            ->where('mac_address', $currentMac)
            ->where('expires_at', '>', now())
            ->exists();

        if ($currentMacAlreadyActive) {
            return;
        }

        $previousSubscription = Subscription::query()
            ->where('shop_id', $router->shop_id)
            ->where('mac_address', $previousMac)
            ->where('expires_at', '>', now())
            ->latest('expires_at')
            ->first();

        if (! $previousSubscription) {
            return;
        }

        $radius->changeSubscriptionMacAddress($previousSubscription, $currentMac);

        // 2026-10-09: changeSubscriptionMacAddress() already moved
        // mac_address itself -- this is purely an audit trail, so staff
        // investigating a customer's access (the same "Access Activity"
        // panel the manual "Change device" action lives on) can see that
        // it happened automatically and what MAC it moved from, rather
        // than this only ever being visible in the server's log file.
        $previousSubscription->forceFill([
            'mac_recovered_from' => $previousMac,
            'mac_auto_recovered_at' => now(),
        ])->save();

        Log::info('Automatically recovered hotspot access after a device MAC change', [
            'shop_id' => $router->shop_id,
            'subscription_id' => $previousSubscription->id,
            'previous_mac' => $previousMac,
            'current_mac' => $currentMac,
        ]);
    }

    /**
     * Reads the device-recognition cookie show() queues on every normal
     * captive-portal visit. $shopId must match -- a cookie set for a
     * different shop's hotspot (e.g. the same phone used at a different
     * tenant's location) is treated the same as no cookie at all, rather
     * than showing a MAC that was never actually a customer of *this* shop.
     */
    private function deviceMacFromCookie(Request $request, int $shopId): ?string
    {
        $raw = $request->cookie(self::DEVICE_COOKIE);

        if (blank($raw)) {
            return null;
        }

        $data = json_decode((string) $raw, true);

        if (! is_array($data) || (int) ($data['shop_id'] ?? 0) !== $shopId || blank($data['mac'] ?? null)) {
            return null;
        }

        return (string) $data['mac'];
    }

    public function grant(Request $request, RadiusProvisioningService $radius): RedirectResponse|View
    {
        $validated = $request->validate([
            'mac' => ['required', 'string', 'max:64'],
            'nasid' => ['required', 'string', 'max:255'],
            'package_id' => ['required', 'integer', 'exists:packages,id'],
            'link-login' => ['nullable', 'string', 'max:2048'],
            'link-login-only' => ['nullable', 'string', 'max:2048'],
            'link-orig' => ['nullable', 'string', 'max:2048'],
        ]);

        $router = Router::query()
            ->with('shop.tenant')
            ->where('nas_identifier', $validated['nasid'])
            ->first();

        if (! $router) {
            return view('hotspot.unknown-router', [
                'macAddress' => $validated['mac'],
                'nasIdentifier' => $validated['nasid'],
            ]);
        }

        // 2026-12-14: same reasoning as startTrial()'s own guard -- test
        // access is a free, admin-mediation-free path that would
        // undercut forcing customers through a call/WhatsApp request
        // once online payments are off for the tenant.
        abort_unless((bool) $router->shop?->onlinePaymentsSwitchedOn(), 403);

        // Guards the route itself, not just the portal button -- a shop with test
        // access off must reject a direct POST here too, since the button being
        // hidden alone wouldn't stop anyone who already knows this endpoint.
        abort_unless((bool) $router->shop?->allow_test_access, 403);

        $package = Package::query()
            ->where('shop_id', $router->shop_id)
            ->where('is_active', true)
            ->findOrFail($validated['package_id']);

        $subscription = DB::transaction(function () use ($router, $package, $validated, $radius) {
            Customer::updateOrCreate(
                [
                    'shop_id' => $router->shop_id,
                    'mac_address' => $validated['mac'],
                ],
                []
            );

            $subscription = Subscription::updateOrCreate(
                [
                    'shop_id' => $router->shop_id,
                    'mac_address' => $validated['mac'],
                ],
                [
                    'package_id' => $package->id,
                    'starts_at' => now(),
                    'expires_at' => now()->addSeconds($package->limit_uptime_seconds),
                    'is_throttled' => false,
                ]
            );

            $radius->grantSubscriptionAccess($subscription, self::TEST_ACCESS_PASSWORD);

            return $subscription;
        });

        return view('hotspot.access-granted', [
            'router' => $router,
            'package' => $package,
            'subscription' => $subscription,
            'macAddress' => $validated['mac'],
            'username' => $validated['mac'],
            'password' => self::TEST_ACCESS_PASSWORD,
            'loginUrl' => $this->mikrotikLoginUrl($validated),
            'originalUrl' => $validated['link-orig'] ?? null,
        ]);
    }

    /**
     * The free trial (2026-09-27) -- a separate, admin-configured customer
     * promotion, not the per-package "Start test access" debugging button
     * above (grant()/allow_test_access). No package_id: duration and
     * bandwidth come entirely from the shop's own trial_* settings via
     * Shop::ensureTrialPackage(), and a device is capped at
     * trial_max_uses_per_day uses per calendar day, tracked in the
     * append-only trial_redemptions table (Subscription rows can't serve
     * that purpose -- they're upserted per shop+mac, so a same-day repeat
     * grant would silently overwrite rather than leave a countable history).
     */
    public function startTrial(Request $request, RadiusProvisioningService $radius, MikroTikProvisioningService $provisioning): RedirectResponse|View
    {
        $validated = $request->validate([
            'mac' => ['required', 'string', 'max:64'],
            'nasid' => ['required', 'string', 'max:255'],
            'link-login' => ['nullable', 'string', 'max:2048'],
            'link-login-only' => ['nullable', 'string', 'max:2048'],
            'link-orig' => ['nullable', 'string', 'max:2048'],
        ]);

        $router = Router::query()
            ->with('shop.tenant')
            ->where('nas_identifier', $validated['nasid'])
            ->first();

        if (! $router) {
            return view('hotspot.unknown-router', [
                'macAddress' => $validated['mac'],
                'nasIdentifier' => $validated['nasid'],
            ]);
        }

        $shop = $router->shop;

        // 2026-12-14: the portal hides this whole accordion item when
        // online payments are off for the tenant (trial/test-access are
        // "free access, no admin mediation" paths that would otherwise
        // undercut forcing customers through a call/WhatsApp request) --
        // guards the route itself, not just the button, for the same
        // reason the allow_test_access guard below exists.
        abort_unless((bool) $shop?->onlinePaymentsSwitchedOn(), 403);

        // Guards the route itself, not just the portal button -- a shop with
        // the free trial off must reject a direct POST here too, matching
        // grant()'s own allow_test_access guard above.
        abort_unless((bool) $shop?->trial_enabled, 403);

        if ($shop->trialUsesRemainingToday($validated['mac']) <= 0) {
            throw ValidationException::withMessages([
                'trial' => __('This device has used up its free trial for today. Please try again tomorrow, or choose a package above.'),
            ]);
        }

        $subscription = DB::transaction(function () use ($router, $shop, $validated, $radius) {
            Customer::updateOrCreate(
                [
                    'shop_id' => $router->shop_id,
                    'mac_address' => $validated['mac'],
                ],
                []
            );

            $package = $shop->ensureTrialPackage();

            $subscription = Subscription::updateOrCreate(
                [
                    'shop_id' => $router->shop_id,
                    'mac_address' => $validated['mac'],
                ],
                [
                    'package_id' => $package->id,
                    'starts_at' => now(),
                    'expires_at' => now()->addMinutes($shop->trial_duration_minutes),
                    'is_throttled' => true,
                ]
            );

            TrialRedemption::create([
                'shop_id' => $router->shop_id,
                'mac_address' => $validated['mac'],
            ]);

            $radius->grantSubscriptionAccess($subscription, self::TEST_ACCESS_PASSWORD);

            return $subscription;
        });

        $subscription->loadMissing('package');

        return view('hotspot.access-granted', [
            'router' => $router,
            'package' => $subscription->package,
            'subscription' => $subscription,
            'macAddress' => $validated['mac'],
            'username' => $validated['mac'],
            'password' => self::TEST_ACCESS_PASSWORD,
            'loginUrl' => $this->mikrotikLoginUrl($validated),
            // 2026-09-30, direct follow-up to the trial-browsing fix above: an
            // ordinary grant sends `dst` back to wherever the customer
            // originally wanted to browse, which is right for a real
            // purchase -- but for a trial, that's exactly what made it feel
            // like the page "closed" the moment access was granted, since
            // MikroTik whisked the browser straight off to Google/whatever
            // site they'd been trying to reach before they ever saw a
            // package. Sending them back to our own portal instead lands
            // them on the now-fixed package grid (show()'s active-subscription
            // check already renders it, not access-granted, for a trial
            // package) with real internet access already working underneath.
            'originalUrl' => $provisioning->portalUrl().'?'.http_build_query(array_filter([
                'mac' => $validated['mac'],
                'nasid' => $validated['nasid'],
                'link-login' => $validated['link-login'] ?? null,
                'link-login-only' => $validated['link-login-only'] ?? null,
            ])),
            // 2026-10-02, direct follow-up: the dst redirect above only ever
            // gets one shot, since the OS's own captive-portal browser
            // auto-closes the instant it detects real internet, regardless of
            // what page is showing -- standard iOS/Android behavior, not
            // something a redirect can out-race. connectUrl() is the durable
            // fallback: a bookmarkable/QR-scannable link that works from the
            // customer's *own* browser once they're online, reusing the
            // device-recognition cookie show() already sets.
            'connectUrl' => $connectUrl = $provisioning->connectUrl($router),
            'connectQrSvg' => QrCodeSvg::render($connectUrl, 160),
        ]);
    }

    public function redeemVoucher(Request $request, VoucherManagementService $vouchers): RedirectResponse|View
    {
        $validated = $request->validate([
            'mac' => ['required', 'string', 'max:64'],
            'nasid' => ['required', 'string', 'max:255'],
            'voucher_code' => ['required', 'string', 'max:64'],
            'link-login' => ['nullable', 'string', 'max:2048'],
            'link-login-only' => ['nullable', 'string', 'max:2048'],
            'link-orig' => ['nullable', 'string', 'max:2048'],
        ]);

        $router = Router::query()
            ->with('shop.tenant')
            ->where('nas_identifier', $validated['nasid'])
            ->first();

        if (! $router) {
            return view('hotspot.unknown-router', [
                'macAddress' => $validated['mac'],
                'nasIdentifier' => $validated['nasid'],
            ]);
        }

        $subscription = $vouchers->redeem($router, $validated['mac'], $validated['voucher_code']);
        $subscription->loadMissing('package');

        return view('hotspot.access-granted', [
            'router' => $router,
            'package' => $subscription->package,
            'subscription' => $subscription,
            'macAddress' => $validated['mac'],
            'username' => $validated['mac'],
            'password' => self::TEST_ACCESS_PASSWORD,
            'loginUrl' => $this->mikrotikLoginUrl($validated),
            'originalUrl' => $validated['link-orig'] ?? null,
        ]);
    }

    public function pay(Request $request, FlutterwaveService $flutterwave, HotspotHostedCheckoutManager $hostedGateways, ManualBankTransferService $manualBank): RedirectResponse|View
    {
        $validated = $request->validate([
            'mac' => ['required', 'string', 'max:64'],
            'nasid' => ['required', 'string', 'max:255'],
            'package_id' => ['required', 'integer', 'exists:packages,id'],
            'email' => ['nullable', 'email', 'max:255'],
            'phone' => ['nullable', 'string', 'max:255'],
            'payment_method' => ['nullable', 'string', 'in:opay,bank_transfer,card'],
            // 2026-11-09, direct request: a customer can buy a package as a
            // voucher code instead of granting access to the current device --
            // for use later, or to hand to another device/person. Carried
            // through Payment.payload (the same spot flutterwave_checkout_version
            // etc. already live) so it survives the full gateway redirect +
            // callback/webhook round trip; branched on in
            // HotspotPaymentConfirmationService::markPaidAndGrantAccess().
            'as_voucher' => ['nullable', 'boolean'],
            'link-login' => ['nullable', 'string', 'max:2048'],
            'link-login-only' => ['nullable', 'string', 'max:2048'],
            'link-orig' => ['nullable', 'string', 'max:2048'],
        ]);

        $router = Router::query()
            ->with('shop.tenant')
            ->where('nas_identifier', $validated['nasid'])
            ->first();

        if (! $router) {
            return view('hotspot.unknown-router', [
                'macAddress' => $validated['mac'],
                'nasIdentifier' => $validated['nasid'],
            ]);
        }

        // 2026-12-14: a super admin can turn off online payments for a
        // cash/voucher-only tenant -- the portal hides every "pay now"
        // form when off, this guards the route itself against a direct
        // POST bypassing that, matching grant()/startTrial()'s own
        // identical guard for the same reason.
        abort_unless((bool) $router->shop?->onlinePaymentsSwitchedOn(), 403);

        $package = Package::query()
            ->where('shop_id', $router->shop_id)
            ->where('is_active', true)
            ->findOrFail($validated['package_id']);

        // The phone is checked once the tenant's country is known (2027-01-01):
        // a local number is read as that country's, a "+" number works from
        // anywhere, and it's stored in E.164 so the contacts list and
        // WhatsApp links see one format.
        if (filled($validated['phone'] ?? null)) {
            $region = $router->shop?->tenant?->country;
            if (! PhoneNumbers::isValid($validated['phone'], $region)) {
                throw ValidationException::withMessages(['phone' => __('Enter a valid phone number (e.g. :example).', ['example' => PhoneNumbers::example($region)])]);
            }
            $validated['phone'] = PhoneNumbers::normalize($validated['phone'], $region);
        }

        // require_customer_phone can only be checked once the shop is known --
        // the initial validate() above runs before the router/shop lookup, so
        // this is a second, shop-aware pass rather than a rule in that array.
        // Also gated on collect_customer_phone itself (normally kept in sync by
        // ShopManagementService::normalize(), but checked again here too) so a
        // row where the two have drifted never blocks checkout on a field the
        // customer was never even shown.
        $shop = $router->shop;
        if ((bool) $shop?->collect_customer_phone && (bool) $shop?->require_customer_phone && blank($validated['phone'] ?? null)) {
            throw ValidationException::withMessages([
                'phone' => __('Please enter a phone number to continue.'),
            ]);
        }

        $payment = DB::transaction(function () use ($router, $package, $validated) {
            $customer = Customer::updateOrCreate(
                [
                    'shop_id' => $router->shop_id,
                    'mac_address' => $validated['mac'],
                ],
                [
                    'email' => $validated['email'] ?? null,
                    'phone' => $validated['phone'] ?? null,
                ]
            );

            // A wallet-mode tenant's checkout amount depends on wallet_commission_bearer
            // (does the customer or the tenant absorb the platform's commission?) --
            // forWalletCheckout() returns a "charged_amount" the raw forShop() snapshot
            // has no equivalent of, so "amount" is set from the commission array itself
            // rather than always being the raw package price.
            $commission = $router->shop->tenant?->wallet_enabled
                ? PaymentCommission::forWalletCheckout($router->shop, (float) $package->price)
                : PaymentCommission::forShop($router->shop, (float) $package->price);

            return Payment::create([
                'shop_id' => $router->shop_id,
                'package_id' => $package->id,
                'customer_id' => $customer->id,
                'provider' => $router->shop->paymentGateway(),
                'tx_ref' => 'HSF-'.now()->format('YmdHis').'-'.Str::upper(Str::random(8)),
                'amount' => $commission['charged_amount'] ?? $package->price,
                'gross_amount' => $commission['gross_amount'],
                'platform_fee_amount' => $commission['platform_fee_amount'],
                'tenant_net_amount' => $commission['tenant_net_amount'],
                'commission_rate' => $commission['commission_rate'],
                'billing_model' => $commission['billing_model'],
                'currency' => $package->currency,
                'status' => 'pending',
                'payload' => [
                    'mac' => $validated['mac'],
                    'nasid' => $validated['nasid'],
                    'payment_method' => $validated['payment_method'] ?? null,
                    'payment_gateway' => $router->shop->paymentGateway(),
                    'payment_gateway_name' => $router->shop->paymentGatewayName(),
                    'as_voucher' => (bool) ($validated['as_voucher'] ?? false),
                    'link_login' => $this->mikrotikLoginUrl($validated),
                    'link_login_page' => $validated['link-login'] ?? null,
                    'link_orig' => $validated['link-orig'] ?? null,
                ],
            ]);
        });

        $payment->load(['shop.tenant', 'package', 'customer']);
        $credentialSource = $flutterwave->credentialSource($payment);
        $checkoutUnavailableReason = 'missing_credentials';
        $paymentMethod = $validated['payment_method'] ?? 'opay';

        if (! in_array($payment->provider, PaymentGatewayCatalog::implementedGatewayKeys(), true)) {
            $checkoutUnavailableReason = 'gateway_not_live';
        } elseif (! PaymentGatewayCatalog::supportsCurrency($payment->provider, $payment->currency)) {
            // International step 3: the gateway can't charge in the tenant's currency.
            $checkoutUnavailableReason = 'currency_not_supported';
        } elseif ($payment->provider === PaymentGatewayCatalog::MANUAL_BANK) {
            if (! $manualBank->isConfiguredFor($payment)) {
                $checkoutUnavailableReason = 'missing_manual_bank_details';
            } else {
                $payment->update([
                    'provider_reference' => $payment->tx_ref,
                    'payload' => array_merge($payment->payload ?? [], [
                        'payment_channel' => 'Manual bank transfer',
                        'manual_bank_transfer' => $manualBank->transferDetails($payment),
                    ]),
                ]);

                return view('hotspot.manual-bank-transfer', [
                    'router' => $router,
                    'shop' => $router->shop,
                    'package' => $package,
                    'payment' => $payment->fresh(['shop.tenant', 'package']),
                    'transfer' => $manualBank->transferDetails($payment),
                    'macAddress' => $validated['mac'],
                    'loginUrl' => $this->mikrotikLoginUrl($validated),
                    'originalUrl' => $validated['link-orig'] ?? null,
                ]);
            }
        } elseif ($hostedGateways->supports($payment)) {
            $attempt = $hostedGateways->start($payment, [
                'email' => $validated['email'] ?? null,
                'phone' => $validated['phone'] ?? null,
                'name' => 'Hotspot Customer',
            ]);
            $credentialSource = $attempt['credential_source'];
            $checkoutUnavailableReason = $attempt['unavailable_reason'] ?? $checkoutUnavailableReason;

            if (filled($attempt['checkout_url'] ?? null)) {
                return redirect()->away($attempt['checkout_url']);
            }
        } elseif ($paymentMethod === 'card') {
            $credentialSource = $flutterwave->hostedCheckoutCredentialSource($payment);

            if (! $flutterwave->hasHostedCheckoutFor($payment)) {
                $checkoutUnavailableReason = 'missing_card_secret_key';
            } else {
                try {
                    $checkout = $flutterwave->createStandardHostedCheckout(
                        $payment,
                        [
                            'email' => $validated['email'] ?? null,
                            'phone' => $validated['phone'] ?? null,
                            'name' => 'Hotspot Customer',
                        ],
                        route('hotspot.payment.callback', ['tx_ref' => $payment->tx_ref])
                    );

                    $payment->update([
                        'provider_reference' => $checkout['provider_reference'],
                        'payload' => array_merge($payment->payload ?? [], [
                            'checkout_url' => $checkout['checkout_url'],
                            'flutterwave_account' => $credentialSource,
                            'flutterwave_checkout_version' => 'standard_v3',
                            'flutterwave_standard_response' => $checkout['response'],
                        ]),
                    ]);

                    if (filled($checkout['checkout_url'])) {
                        return redirect()->away($checkout['checkout_url']);
                    }

                    Log::warning('Flutterwave card standard checkout response missing payment link', [
                        'payment_id' => $payment->id,
                        'tx_ref' => $payment->tx_ref,
                        'payment_method' => 'card',
                        'response_body' => $checkout['response'] ?? null,
                    ]);

                    $checkoutUnavailableReason = 'missing_checkout_url';
                } catch (Throwable $exception) {
                    $checkoutUnavailableReason = $this->flutterwaveCheckoutFailureReason($exception);

                    Log::warning('Flutterwave card standard checkout initialization failed', [
                        'payment_id' => $payment->id,
                        'tx_ref' => $payment->tx_ref,
                        'message' => $exception->getMessage(),
                        'response_body' => $exception instanceof RequestException
                            ? $exception->response->json() ?: $exception->response->body()
                            : null,
                    ]);
                }
            }
        } elseif ($paymentMethod === 'opay' && $flutterwave->isConfiguredFor($payment)) {
            // OPay goes through the v4 orchestration direct-charge endpoint,
            // via the shared FlutterwaveGateway (2026-09-26) -- the only one
            // of Flutterwave's three checkout flows migrated onto the same
            // HostedGateway abstraction Monnify/Paystack/Squad use, since it's
            // the only one whose result shape (a checkout URL) fits. Card and
            // bank transfer stay on FlutterwaveService below. Gated on the
            // same isConfiguredFor() check bank_transfer's branch already
            // uses (rather than relying on startFlutterwaveOpay()'s own,
            // narrower client_id/client_secret check) so an incomplete
            // credential set surfaces the generic "missing_credentials"
            // message instead of a sub-flow-specific one -- confirmed live
            // by test_incomplete_tenant_flutterwave_credentials_do_not_use_platform_account_for_customer_payments,
            // which expects exactly that generic message.
            //
            // USSD was removed 2026-09-25 -- Flutterwave's live API rejected
            // every bank code as "Invalid bank code", including their own
            // documented example value, meaning inline USSD via this
            // endpoint isn't actually functional for this account despite
            // matching their published request schema. NQR was removed the
            // same day for a related but distinct reason -- confirmed via
            // Flutterwave's own docs it isn't a valid payment_method.type
            // at all for this endpoint.
            $attempt = $hostedGateways->startFlutterwaveOpay($payment, [
                'email' => $validated['email'] ?? null,
                'phone' => $validated['phone'] ?? null,
                'name' => 'Hotspot Customer',
            ], $credentialSource);
            $credentialSource = $attempt['credential_source'];
            $checkoutUnavailableReason = $attempt['unavailable_reason'] ?? $checkoutUnavailableReason;

            if (filled($attempt['checkout_url'] ?? null)) {
                return redirect()->away($attempt['checkout_url']);
            }
        } elseif ($flutterwave->isConfiguredFor($payment)) {
            try {
                if ($paymentMethod === 'bank_transfer') {
                    $transfer = $flutterwave->createDynamicVirtualAccount(
                        $payment,
                        [
                            'email' => $validated['email'] ?? null,
                            'phone' => $validated['phone'] ?? null,
                            'name' => 'Hotspot Customer',
                        ],
                    );

                    $payment->update([
                        'provider_reference' => $transfer['virtual_account_id'],
                        'payload' => array_merge($payment->payload ?? [], [
                            'flutterwave_account' => $credentialSource,
                            'flutterwave_customer_id' => $transfer['customer_id'],
                            'virtual_account' => $transfer,
                        ]),
                    ]);

                    return view('hotspot.bank-transfer', [
                        'router' => $router,
                        'shop' => $router->shop,
                        'package' => $package,
                        'payment' => $payment->fresh(),
                        'transfer' => $transfer,
                        'macAddress' => $validated['mac'],
                        'loginUrl' => $this->mikrotikLoginUrl($validated),
                        'originalUrl' => $validated['link-orig'] ?? null,
                    ]);
                }
            } catch (Throwable $exception) {
                $checkoutUnavailableReason = 'initialization_failed';

                Log::warning('Flutterwave checkout initialization failed', [
                    'payment_id' => $payment->id,
                    'tx_ref' => $payment->tx_ref,
                    'message' => $exception->getMessage(),
                    'response_body' => $exception instanceof RequestException
                        ? $exception->response->json() ?: $exception->response->body()
                        : null,
                ]);
            }
        }

        return view('hotspot.checkout', [
            'router' => $router,
            'shop' => $router->shop,
            'package' => $package,
            'payment' => $payment,
            'credentialSource' => $credentialSource,
            'checkoutUnavailableReason' => $checkoutUnavailableReason,
            'macAddress' => $validated['mac'],
            'loginUrl' => $this->mikrotikLoginUrl($validated),
            'originalUrl' => $validated['link-orig'] ?? null,
        ]);
    }

    public function checkBankTransfer(Request $request, FlutterwaveService $flutterwave, HotspotPaymentConfirmationService $payments, ManualBankTransferService $manualBank): View
    {
        $validated = $request->validate([
            'tx_ref' => ['required', 'string', 'exists:payments,tx_ref'],
        ]);

        $payment = Payment::with(['shop.tenant', 'package'])
            ->where('tx_ref', $validated['tx_ref'])
            ->firstOrFail();

        if ($payment->provider === PaymentGatewayCatalog::MANUAL_BANK) {
            return view('hotspot.manual-bank-transfer', [
                'router' => Router::with('shop.tenant')->where('shop_id', $payment->shop_id)->first(),
                'shop' => $payment->shop,
                'package' => $payment->package,
                'payment' => $payment,
                'transfer' => $manualBank->transferDetails($payment),
                'macAddress' => $payment->payload['mac'],
                'loginUrl' => $payment->payload['link_login'] ?? null,
                'originalUrl' => $payment->payload['link_orig'] ?? null,
                'statusMessage' => __('We have not confirmed your transfer yet. Keep this reference and wait for the hotspot operator to approve it.'),
            ]);
        }

        $virtualAccountId = (string) data_get($payment->payload, 'virtual_account.virtual_account_id');

        if (blank($virtualAccountId)) {
            return view('hotspot.payment-failed', compact('payment'));
        }

        try {
            $charges = $flutterwave->virtualAccountCharges($payment, $virtualAccountId);
            $charge = collect(data_get($charges, 'data', []))->first(fn ($charge) => $this->statusIsSuccessful(data_get($charge, 'status'))
                && (data_get($charge, 'reference') === $payment->tx_ref || (float) data_get($charge, 'amount') >= (float) $payment->amount));

            if ($charge) {
                $result = $payments->verifyAndGrant($payment, (string) data_get($charge, 'id'), 'charge');

                if ($result) {
                    $payment->refresh();

                    return $this->confirmationView(
                        Router::with('shop.tenant')->where('shop_id', $payment->shop_id)->first(),
                        $payment,
                        $result
                    );
                }
            }
        } catch (Throwable $exception) {
            Log::warning('Flutterwave bank transfer check failed', [
                'payment_id' => $payment->id,
                'tx_ref' => $payment->tx_ref,
                'message' => $exception->getMessage(),
            ]);
        }

        return view('hotspot.bank-transfer', [
            'router' => Router::with('shop.tenant')->where('shop_id', $payment->shop_id)->first(),
            'shop' => $payment->shop,
            'package' => $payment->package,
            'payment' => $payment,
            'transfer' => data_get($payment->payload, 'virtual_account', []),
            'macAddress' => $payment->payload['mac'],
            'loginUrl' => $payment->payload['link_login'] ?? null,
            'originalUrl' => $payment->payload['link_orig'] ?? null,
            'statusMessage' => __('We have not received the transfer yet. Please confirm the amount and try again after a moment.'),
        ]);
    }

    public function verify(Request $request, HotspotPaymentConfirmationService $payments): View
    {
        $validated = $request->validate([
            'tx_ref' => ['required', 'string', 'exists:payments,tx_ref'],
        ]);

        $payment = Payment::with(['shop.tenant', 'package'])
            ->where('tx_ref', $validated['tx_ref'])
            ->firstOrFail();

        $providerReference = $payment->provider_reference;

        if (blank($providerReference)) {
            return view('hotspot.payment-failed', [
                'payment' => $payment,
                'statusMessage' => __(':gateway has not returned a provider reference for this payment yet. Please wait a moment and try again.', ['gateway' => PaymentGatewayCatalog::gatewayName($payment->provider)]),
            ]);
        }

        try {
            $result = $payments->verifyAndGrant(
                $payment,
                (string) $providerReference,
                $this->paymentResourceType((string) $providerReference)
            );
        } catch (Throwable $exception) {
            Log::warning('Manual payment verification failed', [
                'payment_id' => $payment->id,
                'tx_ref' => $payment->tx_ref,
                'provider' => $payment->provider,
                'message' => $exception->getMessage(),
            ]);

            return view('hotspot.payment-failed', [
                'payment' => $payment->fresh(['shop.tenant', 'package']),
                'statusMessage' => __('We checked :gateway again, but this payment is still not confirmed.', ['gateway' => PaymentGatewayCatalog::gatewayName($payment->provider)]),
            ]);
        }

        if (! $result) {
            return view('hotspot.payment-failed', [
                'payment' => $payment->fresh(['shop.tenant', 'package']),
                'statusMessage' => __('We checked :gateway again, but this payment is still not confirmed.', ['gateway' => PaymentGatewayCatalog::gatewayName($payment->provider)]),
            ]);
        }

        $payment->refresh();

        return $this->confirmationView(
            Router::with('shop.tenant')->where('shop_id', $payment->shop_id)->first(),
            $payment,
            $result
        );
    }

    public function callback(Request $request, HotspotPaymentConfirmationService $payments): View
    {
        $txRef = $request->query('tx_ref') ?: $request->query('paymentReference') ?: $request->query('transaction_ref') ?: $request->query('reference');

        $payment = Payment::with(['shop.tenant', 'package'])
            ->where('tx_ref', $txRef)
            ->first();

        if (! $payment) {
            Log::warning('Flutterwave callback payment lookup failed', [
                'tx_ref' => $txRef,
                'query' => $request->query(),
            ]);

            return view('hotspot.payment-lookup-failed', [
                'txRef' => $txRef,
                'providerReference' => $this->providerReferenceFromRequest($request),
            ]);
        }

        if (! in_array($payment->provider, [PaymentGatewayCatalog::PAYSTACK, PaymentGatewayCatalog::MONNIFY, PaymentGatewayCatalog::SQUAD, PaymentGatewayCatalog::STRIPE], true)
            && ! $this->statusIsSuccessful($request->query('status'))) {
            $payment->update(['status' => $request->query('status', 'failed')]);

            return view('hotspot.payment-failed', compact('payment'));
        }

        $providerReference = $this->providerReferenceFromRequest($request) ?: $payment->provider_reference;

        if (blank($providerReference)) {
            $payment->update(['status' => 'verification_failed']);

            return view('hotspot.payment-failed', compact('payment'));
        }

        try {
            $result = $payments->verifyAndGrant(
                $payment,
                (string) $providerReference,
                $this->paymentResourceType((string) $providerReference, $request->query('type'))
            );
        } catch (Throwable $exception) {
            Log::warning('Payment callback verification failed', [
                'payment_id' => $payment->id,
                'tx_ref' => $payment->tx_ref,
                'provider' => $payment->provider,
                'message' => $exception->getMessage(),
            ]);

            return view('hotspot.payment-failed', compact('payment'));
        }

        if (! $result) {
            return view('hotspot.payment-failed', compact('payment'));
        }

        $payment->refresh();

        return $this->confirmationView(
            Router::with('shop.tenant')->where('shop_id', $payment->shop_id)->first(),
            $payment,
            $result
        );
    }

    /**
     * Shared by checkBankTransfer()/verify()/callback() -- each calls
     * HotspotPaymentConfirmationService::verifyAndGrant(), which returns a
     * Voucher instead of a Subscription for a payment flagged as_voucher at
     * checkout (see pay() above and markPaidAndGrantAccess()). Keeps the
     * branching in one place rather than tripling it.
     */
    private function confirmationView(?Router $router, Payment $payment, Subscription|Voucher|PppoeSubscriber $result): View
    {
        if ($result instanceof Voucher) {
            return view('hotspot.voucher-purchased', [
                'router' => $router,
                'package' => $payment->package,
                'voucher' => $result,
                'macAddress' => $payment->payload['mac'] ?? null,
                'originalUrl' => $payment->payload['link_orig'] ?? null,
            ]);
        }

        // 2026-11-10: a "pay to renew" payment (PppoeRenewalController) --
        // reached through the exact same /hotspot/payment/callback|verify
        // routes hotspot checkout uses, since the confirmation plumbing is
        // fully payment-row-generic. No router/mac/login-form context
        // applies here at all, unlike the two branches above.
        if ($result instanceof PppoeSubscriber) {
            return view('pppoe.renewed', [
                'subscriber' => $result,
            ]);
        }

        return view('hotspot.access-granted', [
            'router' => $router,
            'package' => $payment->package,
            'subscription' => $result,
            'macAddress' => $payment->payload['mac'],
            'username' => $payment->payload['mac'],
            'password' => self::TEST_ACCESS_PASSWORD,
            'loginUrl' => $payment->payload['link_login'] ?? null,
            'originalUrl' => $payment->payload['link_orig'] ?? null,
        ]);
    }

    public function webhook(Request $request, FlutterwaveService $flutterwave, HotspotHostedCheckoutManager $hostedGateways): Response
    {
        $payload = $request->all();
        $txRef = data_get($payload, 'data.reference')
            ?: data_get($payload, 'data.tx_ref')
            ?: data_get($payload, 'data.transaction_ref')
            ?: data_get($payload, 'eventData.paymentReference')
            ?: data_get($payload, 'data.object.client_reference_id')
            ?: data_get($payload, 'data.object.metadata.payment_reference');

        if (blank($txRef)) {
            return response('ignored', 200);
        }

        $payment = Payment::with(['shop.tenant', 'package'])->where('tx_ref', $txRef)->first();

        if (! $payment) {
            return response('ignored', 200);
        }

        if ($payment->provider === PaymentGatewayCatalog::PAYSTACK) {
            if (! $hostedGateways->paystackWebhookIsValid($payment, $request->getContent(), $request->header('x-paystack-signature'))) {
                abort(401);
            }
        } elseif ($payment->provider === PaymentGatewayCatalog::MONNIFY) {
            if (! $hostedGateways->monnifyWebhookIsValid($payment, $request->getContent(), $request->header('monnify-signature'))) {
                abort(401);
            }
        } elseif ($payment->provider === PaymentGatewayCatalog::SQUAD) {
            if (! $hostedGateways->squadWebhookIsValid($payment, $request->getContent(), $request->header('x-squad-encrypted-body'))) {
                abort(401);
            }
        } elseif ($payment->provider === PaymentGatewayCatalog::STRIPE) {
            if (! $hostedGateways->stripeWebhookIsValid($payment, $request->getContent(), $request->header('stripe-signature'))) {
                abort(401);
            }
        } elseif (! $flutterwave->webhookIsValid($request->header('verif-hash'), $payment)) {
            abort(401);
        }

        $providerReference = data_get($payload, 'data.id')
            ?: data_get($payload, 'data.order.id')
            ?: data_get($payload, 'data.order_id')
            ?: data_get($payload, 'data.transaction_ref')
            ?: data_get($payload, 'eventData.transactionReference')
            ?: data_get($payload, 'data.object.id')
            ?: $payment->provider_reference
            ?: $txRef;

        if (blank($providerReference)) {
            return response('ignored', 200);
        }

        VerifyHotspotPaymentWebhook::dispatch(
            $payment->id,
            (string) $providerReference,
            $this->paymentResourceType((string) $providerReference, data_get($payload, 'event') ?: data_get($payload, 'eventType'))
        );

        return response('ok', 200);
    }

    private function providerReferenceFromRequest(Request $request): ?string
    {
        foreach (['paymentReference', 'transactionReference', 'transaction_ref', 'reference', 'session_id', 'id', 'order_id', 'charge_id', 'transaction_id'] as $key) {
            if (filled($request->query($key))) {
                return (string) $request->query($key);
            }
        }

        return null;
    }

    /**
     * MikroTik exposes the browser-facing login page and the credential POST
     * endpoint separately. Prefer the POST endpoint to avoid looping back into
     * the external portal after access has already been provisioned.
     */
    private function mikrotikLoginUrl(array $payload): ?string
    {
        return $payload['link-login-only'] ?? $payload['link_login_only'] ?? $payload['link-login'] ?? $payload['link_login'] ?? null;
    }

    private function flutterwaveCheckoutFailureReason(Throwable $exception): string
    {
        if ($exception instanceof RequestException) {
            $status = $exception->response->status();
            $message = strtolower((string) data_get($exception->response->json(), 'message'));

            if ($status === 401 || str_contains($message, 'invalid authorization key')) {
                return 'invalid_card_secret_key';
            }
        }

        return 'initialization_failed';
    }

    private function paymentResourceType(string $providerReference, mixed $hint = null): string
    {
        $hint = strtolower((string) $hint);

        if (str_contains($hint, 'charge') || str_starts_with(strtolower($providerReference), 'chg')) {
            return 'charge';
        }

        return 'order';
    }

    private function statusIsSuccessful(mixed $status): bool
    {
        return in_array(strtolower((string) $status), ['success', 'successful', 'succeeded', 'completed'], true);
    }
}
