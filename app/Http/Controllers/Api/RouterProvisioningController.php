<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Router;
use App\Models\Shop;
use App\Models\SupportedRouterModel;
use App\Models\User;
use App\Services\MikroTikProvisioningService;
use App\Services\RouterManagementService;
use App\Services\RouterOsConnectionService;
use App\Services\SecurityActivityService;
use App\Services\ZeroTierControllerService;
use App\Services\ZeroTierMembershipSyncService;
use App\Support\BillingPlanLimits;
use App\Support\RouterPortLayout;
use App\Support\TenantAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Reseller model Phase 3 (2026-11-14): the phone-facing half of zero-touch
 * router provisioning. The Laravel backend can never reach a brand-new
 * router's own factory-default local network at all -- RouterOsConnectionService::
 * candidateHosts() only ever returns wireguard_internal_ip/zerotier_ip, i.e. a
 * router already on the tunnel -- so the one-time bootstrap push has to run
 * on the phone itself, over the router's own local Wi-Fi. This controller's
 * only job is the two things the phone genuinely needs the backend for:
 * create the Router row (so it has a real identity + auto-generated WireGuard/
 * API credentials, exactly like the web wizard already does) and hand back
 * the exact same bootstrap script text super_admin would otherwise view and
 * paste by hand -- the one place in the whole system that returns raw
 * WireGuard/API secrets over the network, hence the audit log below.
 *
 * Deliberately never added to StaffPermissions::ROUTE_PERMISSIONS -- that's
 * what makes these routes tenant_admin-only (and super_admin, redundantly):
 * both bypass that map entirely, tenant_staff is denied by default for any
 * route missing from it, matching the admin.billing/admin.tenants precedent.
 */
class RouterProvisioningController extends Controller
{
    public function store(Request $request, RouterManagementService $routers, MikroTikProvisioningService $provisioning): JsonResponse
    {
        $user = $request->user();

        $validated = $request->validate(self::provisioningRules(TenantAccess::shopExistsRule($user)));
        self::validateWirelessCompatibility($validated);

        $shop = TenantAccess::scopeShops(Shop::query(), $user)->findOrFail($validated['shop_id']);

        $router = $routers->create([
            'shop_id' => $shop->id,
            'name' => $validated['name'],
            'nas_identifier' => $routers->suggestedNasIdentifier($shop),
            'wireguard_internal_ip' => $routers->suggestedWireguardInternalIp(),
            'shared_secret' => $routers->suggestedSharedSecret(),
            'tunnel_mode' => $validated['tunnel_mode'] ?? 'wireguard',
            'provisioning_settings' => self::provisioningSettingsFrom($validated),
        ], $user);

        $script = $provisioning->generateBootstrapScript($router);

        app(SecurityActivityService::class)->log(
            $user,
            'router_bootstrap_script_issued',
            'Zero-touch bootstrap script issued to the mobile app.',
            [
                'router_id' => $router->id,
                'router_name' => $router->name,
                'shop_id' => $shop->id,
                'shop' => $shop->name,
            ],
            $request
        );

        return response()->json([
            'router' => [
                'id' => $router->id,
                'name' => $router->name,
                'nas_identifier' => $router->nas_identifier,
                'public_token' => $router->public_token,
                'tunnel_mode' => $router->tunnel_mode,
            ],
            'bootstrap_script' => $script,
        ], 201);
    }

    public function markBootstrapPushed(Request $request, Router $router): JsonResponse
    {
        TenantAccess::assertRouter($router, $request->user());

        $router->forceFill(['bootstrap_pushed_at' => now()])->save();

        return response()->json(['bootstrap_pushed_at' => $router->bootstrap_pushed_at]);
    }

    /**
     * Closes the gap confirmed live (2026-11-13) testing this feature's
     * first real CGNAT-site router: a router choosing zerotier/wireguard_zerotier
     * generates its own ZeroTier node identity locally the moment the
     * bootstrap script's `/zerotier enable` line runs, and there was
     * previously no way to get that node ID authorized without a human
     * reading it off the router's own console and then SSHing into the Pi
     * to call the controller API directly -- the latter step genuinely
     * cannot be done by a tenant_admin at all (no shell access, and the
     * equivalent web-admin button is super_admin-only per the Phase 1
     * router lockdown).
     *
     * The phone already reads the node ID itself now (same REST connection
     * it just used to push the bootstrap script -- see
     * RouterProvisioningRepository.fetchZeroTierNodeId() on the Dart side)
     * and calls this endpoint instead of asking a human to bridge the gap.
     * Running *as the backend* is what makes this actually work smoothly:
     * ZeroTierControllerService's calls to the self-hosted controller
     * (127.0.0.1:9993) only ever succeed from the Pi itself, which is
     * exactly where this code already runs in production -- no SSH, no
     * sudo, no manual IP picking (RouterManagementService::suggestedZeroTierIp()
     * allocates the next free 10.9.0.x address the same way
     * suggestedWireguardInternalIp() already does for the WireGuard range).
     */
    public function saveZeroTierNodeId(
        Request $request,
        Router $router,
        RouterManagementService $routers,
        ZeroTierMembershipSyncService $zeroTierMembers,
        RouterOsConnectionService $routerOs,
        ZeroTierControllerService $zeroTierController,
    ): JsonResponse {
        TenantAccess::assertRouter($router, $request->user());

        if (! in_array($router->tunnel_mode, ['wireguard_zerotier', 'zerotier'], true)) {
            return response()->json(['message' => 'This router is not configured to use ZeroTier.'], 422);
        }

        $validated = $request->validate([
            'node_id' => ['required', 'string', 'max:16', Rule::unique('routers', 'zerotier_node_id')->ignore($router->id)],
        ]);

        $oldNodeId = $router->zerotier_node_id;
        $changed = $validated['node_id'] !== $oldNodeId;

        // Same confirmed-live 2026-12-09 fix as RouterCredentialsCard::
        // saveZeroTierNodeId()'s identical change -- a factory reset always
        // regenerates a new node identity, and this previously left the
        // old one still claiming this router's zerotier_ip on the
        // controller forever. Best-effort, a controller that's
        // unreachable right now shouldn't block saving the new ID.
        if ($changed && filled($oldNodeId)) {
            $zeroTierController->deauthorizeMember($oldNodeId);
        }

        $router->zerotier_node_id = $validated['node_id'];

        if (blank($router->zerotier_ip)) {
            $router->zerotier_ip = $routers->suggestedZeroTierIp();
        }

        $router->save();

        $authorize = $zeroTierMembers->authorizeRouter($router);

        if (! $authorize['success']) {
            return response()->json([
                'zerotier_ip' => $router->zerotier_ip,
                'authorized' => false,
                'error' => $authorize['error'],
            ]);
        }

        // Best-effort, same as the web admin's own "Authorize & connect now"
        // button -- the router may not have propagated the new authorization
        // yet, in which case hotspot:auto-provision-routers' own 5-minute
        // retry (already running) picks this up without any further action.
        $sync = $routerOs->syncZeroTierNetworkMembership($router);

        return response()->json([
            'zerotier_ip' => $router->zerotier_ip,
            'authorized' => true,
            'network_sync' => $sync['success'],
        ]);
    }

    /**
     * Deliberately DB-only -- no live RouterOS call here. hotspot:auto-provision-routers
     * is already retrying this router every 5 minutes in the background the
     * moment bootstrap_pushed_at is set; this endpoint just reports what that
     * job has already observed, cheap enough for the phone to poll every few
     * seconds without hammering a live connection.
     */
    public function status(Request $request, Router $router): JsonResponse
    {
        TenantAccess::assertRouter($router, $request->user());

        return response()->json([
            'bootstrap_pushed_at' => $router->bootstrap_pushed_at,
            'auto_provisioned_at' => $router->auto_provisioned_at,
            'fresh_infrastructure_pushed_at' => $router->fresh_infrastructure_pushed_at,
            'is_online' => (bool) $router->is_online,
        ]);
    }

    /**
     * "refine the idea of flier at the end to premium marketing tool but
     * optional and can be skipped" (2026-12-13) -- the mobile zero-touch
     * flow's shareable "setup complete" card. Plan-gated via
     * BillingPlanLimits::planSupportsFeature($user, 'setup_flyer'), the
     * same generic supports_{feature} mechanism every other plan toggle
     * in this app already uses -- `supports_setup_flyer` defaults false
     * on `billing_plans` since this is a brand-new premium upsell, not an
     * existing feature being restricted.
     *
     * Deliberately returns data only, never a rendered image -- the
     * actual branded PNG is built client-side in Flutter (a widget tree
     * captured via RenderRepaintBoundary, then shared through the native
     * share sheet), matching this endpoint's one real job: answer "is
     * this tenant entitled" and, if so, hand back the plain content this
     * one specific router's flyer needs. `website_url` always points at
     * the platform's own marketing home page (route('home')) -- the
     * entire point, per the direct request that prompted this feature,
     * is that a shared flyer drives more signups back to the platform
     * itself, not anywhere tenant-specific.
     */
    public function setupFlyer(Request $request, Router $router): JsonResponse
    {
        TenantAccess::assertRouter($router, $request->user());

        return response()->json(self::setupFlyerPayload($request->user(), $router));
    }

    /**
     * Shared with Api\Client\RouterProvisioningController -- same
     * delegation shape as planFeaturesPayload() above, so the two callers
     * can never silently drift on what a flyer actually contains.
     */
    public static function setupFlyerPayload(User $user, Router $router): array
    {
        if (! BillingPlanLimits::planSupportsFeature($user, 'setup_flyer')) {
            return ['allowed' => false];
        }

        $router->loadMissing('shop.tenant');
        $settings = (array) $router->provisioning_settings;

        $features = collect([
            'Hotspot Wi-Fi',
            ($settings['enable_staff'] ?? false) ? 'Staff Wi-Fi' : null,
            ($settings['enable_pos'] ?? false) ? 'POS Network' : null,
            ($settings['enable_pppoe'] ?? false) ? 'PPPoE' : null,
            ($settings['enable_lan'] ?? false) ? 'LAN' : null,
        ])->filter()->values();

        return [
            'allowed' => true,
            'data' => [
                'client_name' => $router->shop->tenant->company_name,
                'shop_name' => $router->shop->name,
                'router_name' => $router->name,
                'features' => $features,
                'website_url' => route('home'),
            ],
        ];
    }

    /**
     * 2026-12-11, direct follow-up once "router provisioning features
     * gated per platform billing plan" landed on the web wizard -- the
     * mobile zero-touch flow had no equivalent toggles for LAN/Staff/POS/
     * PPPoE at all, so a plan-restricted tenant had no way to even know
     * those networks existed, let alone that their plan didn't include
     * them. Mirrors RoutersIndex::render()'s own planFeatures array
     * exactly (same four keys, same BillingPlanLimits::planSupportsFeature()
     * calls), just served over the API for WifiAndPortsScreen to read
     * before deciding which "additional networks" toggles to show.
     * Shared with Api\Client\RouterProvisioningController via the static
     * payload helper below, the same delegation shape store() already uses.
     */
    public function planFeatures(Request $request): JsonResponse
    {
        return response()->json(self::planFeaturesPayload($request->user()));
    }

    /**
     * Zero-touch setup (2026-12-18, Phase 2): look the detected RouterOS
     * board-name up in the super-admin router catalog, so the app can show
     * a photo and model-specific warnings before anything is pushed.
     */
    public function catalogMatch(Request $request): JsonResponse
    {
        return response()->json(self::catalogMatchPayload((string) $request->query('board_name', '')));
    }

    public static function catalogMatchPayload(string $boardName): array
    {
        $model = SupportedRouterModel::matchBoardName($boardName);

        return [
            'match' => $model ? [
                'name' => $model->name,
                'tier' => $model->tier,
                'image_url' => $model->imageUrl(),
                'warnings' => $model->setupWarnings(),
            ] : null,
        ];
    }

    public static function planFeaturesPayload(User $user): array
    {
        return [
            'lan' => BillingPlanLimits::planSupportsFeature($user, 'lan'),
            'staff_wifi' => BillingPlanLimits::planSupportsFeature($user, 'staff_wifi'),
            'pos' => BillingPlanLimits::planSupportsFeature($user, 'pos'),
            'pppoe' => BillingPlanLimits::planSupportsFeature($user, 'pppoe'),
        ];
    }

    /**
     * Shared with Api\Client\RouterProvisioningController -- the identical
     * widened field set (2026-12-08: RouterOS version, built-in Wi-Fi +
     * interface, SSID), since the only thing that actually differs between
     * the two callers is which $shopIdRule scopes shop_id. ros_version is
     * stored for reference/validation only -- the real script generator
     * (MikroTikProvisioningService::generateFreshInfrastructureScript())
     * only ever emits RouterOS 7's /interface wifi syntax, never a legacy
     * RouterOS 6 /interface wireless branch (confirmed by reading it --
     * that branch was only ever built for the unrelated standalone script
     * generator tool). Built-in Wi-Fi is therefore RouterOS-7-only in this
     * real onboarding flow too; validateWirelessCompatibility() below is
     * what stops a RouterOS-6 + built-in-Wi-Fi combination from silently
     * generating a script that can never actually turn a radio on.
     */
    public static function provisioningRules($shopIdRule): array
    {
        return [
            'shop_id' => ['required', $shopIdRule],
            'name' => ['required', 'string', 'max:255'],
            'tunnel_mode' => ['nullable', Rule::in(['wireguard', 'wireguard_zerotier', 'zerotier'])],
            'ros_version' => ['nullable', Rule::in(['6', '7'])],
            'enable_builtin_wifi' => ['nullable', 'boolean'],
            'builtin_wifi_interface' => ['required_if:enable_builtin_wifi,true', 'nullable', 'string', 'max:40'],
            // 2026-12-25: which wireless menu the detected radio lives under
            // (see MikroTikProvisioningService::usesLegacyWireless()).
            'wireless_driver' => ['nullable', 'in:wifi,legacy'],
            'hotspot_ssid' => ['nullable', 'string', 'max:32'],
            // 2026-12-13, direct live report on a dual-band hAP ax²: a
            // second detected wireless interface (e.g. a board's 5GHz
            // radio alongside its 2.4GHz one) was never surfaced to this
            // flow at all, leaving it either disabled outright
            // (disableOtherWirelessInterfaces()) or on factory settings.
            // second_builtin_wifi_interface is the detected interface name
            // for that second radio; hotspot_ssid_2 is blank for "merge"
            // (both radios broadcast the identical SSID, see
            // MikroTikProvisioningService::generateFreshInfrastructureScript()'s
            // own docblock) or set for "separate" (its own distinct name).
            'second_builtin_wifi_interface' => ['nullable', 'string', 'max:40'],
            'hotspot_ssid_2' => ['nullable', 'string', 'max:32'],
            'enable_mgmt_wifi' => ['nullable', 'boolean'],
            'mgmt_wifi_ssid' => ['nullable', 'string', 'max:32'],
            'mgmt_wifi_password' => ['nullable', 'string', 'min:8', 'max:63'],
            // 2026-12-11, mobile wizard intelligence pass: real detected
            // ethernet port names from the phone's own local REST read of
            // the router (see RouterProvisioningRepository.detectFactoryRouter()'s
            // widened return shape), replacing the four hardcoded guesses
            // provisioningSettingsFrom() used to always fall back to. Every
            // field here is optional -- an older mobile build (or a genuine
            // detection failure) omitting all of them still gets the exact
            // same sane defaults as before.
            'wan1_port' => ['nullable', 'string', 'max:40'],
            'trunk_port' => ['nullable', 'string', 'max:40'],
            'pi_port' => ['nullable', 'string', 'max:40'],
            'extra_hotspot_ports' => ['nullable', 'array'],
            'extra_hotspot_ports.*' => ['string', 'max:40'],
            // 2026-12-11, direct live report: "on the mobile app, i notice
            // it's missing in the last setup" -- these four optional
            // networks were never reachable from this flow at all, unlike
            // the web wizard's own Features step. RouterManagementService::
            // create()'s own assertFeaturesAllowedByPlan() already enforces
            // the plan restriction server-side regardless of what's
            // submitted here -- planFeatures() above is what lets the UI
            // avoid even offering a toggle the backend would reject.
            'enable_lan' => ['nullable', 'boolean'],
            'enable_staff' => ['nullable', 'boolean'],
            'enable_pos' => ['nullable', 'boolean'],
            'enable_pppoe' => ['nullable', 'boolean'],
            // 2026-12-13, direct live report ("when a feature is checked
            // it should appear to be mapped to a port before proceeding"):
            // enabling one of the four networks above never actually gave
            // it a physical port on this endpoint -- enable_lan/staff/pos/
            // pppoe reached provisioningSettingsFrom() with no matching
            // extra_{role}_ports field to read at all, so the resulting
            // router's VLAN existed with zero wired access ports attached,
            // completely non-functional until someone later fixed it
            // through the full web wizard. Mirrors extra_hotspot_ports'
            // own shape exactly.
            'extra_lan_ports' => ['nullable', 'array'],
            'extra_lan_ports.*' => ['string', 'max:40'],
            'extra_staff_ports' => ['nullable', 'array'],
            'extra_staff_ports.*' => ['string', 'max:40'],
            'extra_pos_ports' => ['nullable', 'array'],
            'extra_pos_ports.*' => ['string', 'max:40'],
            'extra_pppoe_ports' => ['nullable', 'array'],
            'extra_pppoe_ports.*' => ['string', 'max:40'],
            // 2026-12-31: more than one AP/switch trunk, and the POS Wi-Fi
            // name/password, during phone setup.
            'extra_trunk_ports' => ['nullable', 'array'],
            'extra_trunk_ports.*' => ['string', 'max:40'],
            'pos_ssid' => ['nullable', 'string', 'max:32'],
            'pos_wifi_password' => ['nullable', 'string', 'min:8', 'max:63'],
            // 2026-12-13, direct request: free up ports on a compact
            // router by letting the phone opt into Wi-Fi-only management
            // (skip_wired_mgmt_port, hard server-side safety net below:
            // can't be true without enable_mgmt_wifi also true) and no
            // VLAN trunk uplink (skip_vlan_trunk, safe only once every
            // enabled network has its own dedicated extra-port instead --
            // see assertTrunkSkipHasAlternativePaths() on
            // RouterManagementService, run from create() regardless of
            // which endpoint called it).
            'skip_wired_mgmt_port' => ['nullable', 'boolean'],
            'skip_vlan_trunk' => ['nullable', 'boolean'],
        ];
    }

    public static function validateWirelessCompatibility(array $validated): void
    {
        if (($validated['ros_version'] ?? '7') === '6' && (bool) ($validated['enable_builtin_wifi'] ?? false)) {
            throw ValidationException::withMessages([
                'enable_builtin_wifi' => 'Built-in Wi-Fi automation needs RouterOS 7 -- a RouterOS 6 router needs an external access point instead.',
            ]);
        }
    }

    public static function provisioningSettingsFrom(array $validated): array
    {
        // Port 4 defaults to a wired hotspot access port for every genuinely
        // new router when nothing was actually detected -- see
        // RoutersIndex::NEW_ROUTER_PORT_DEFAULTS for why this is set
        // explicitly here rather than baked into
        // RouterManagementService::defaultProvisioningSettings() itself
        // (that method also backs the merge-with-defaults step on every
        // SAVE of an existing router, which this call site never is -- this
        // method only ever feeds a brand-new Router::create()). Widened
        // 2026-12-11 to prefer the mobile wizard's own real, detected
        // ethernet port names (RouterProvisioningRepository.detectFactoryRouter()'s
        // widened return shape) over this hardcoded guess whenever the
        // phone actually sent one -- an older mobile build, or a genuine
        // detection failure, still gets the exact same fallback as before.
        $extraHotspotPorts = collect($validated['extra_hotspot_ports'] ?? ['ether4'])
            ->filter()
            ->values();

        // 2026-12-13, direct live report ("when a feature is checked it
        // should appear to be mapped to a port before proceeding"): each
        // of these only ever matters -- and is only ever sent by a current
        // mobile build -- while its matching enable_{role} flag is also
        // true, mirroring RouterManagementService::rules()'s own
        // Rule::prohibitedIf(! enable_{role}) constraint on the equivalent
        // web-wizard fields, even though this endpoint's create() call
        // never actually re-runs that validation itself.
        $extraPortsFor = fn (string $key, bool $enabled): Collection => $enabled
            ? collect($validated[$key] ?? [])->filter()->values()
            : collect();
        $extraLanPorts = $extraPortsFor('extra_lan_ports', (bool) ($validated['enable_lan'] ?? false));
        $extraStaffPorts = $extraPortsFor('extra_staff_ports', (bool) ($validated['enable_staff'] ?? false));
        $extraPosPorts = $extraPortsFor('extra_pos_ports', (bool) ($validated['enable_pos'] ?? false));
        $extraPppoePorts = $extraPortsFor('extra_pppoe_ports', (bool) ($validated['enable_pppoe'] ?? false));
        $extraTrunkPorts = $extraPortsFor('extra_trunk_ports', ! (bool) ($validated['skip_vlan_trunk'] ?? false));
        $posEnabled = (bool) ($validated['enable_pos'] ?? false);

        return array_filter([
            'ros_version' => $validated['ros_version'] ?? null,
            'enable_builtin_wifi' => (bool) ($validated['enable_builtin_wifi'] ?? false),
            'builtin_wifi_interface' => $validated['builtin_wifi_interface'] ?? null,
            'wireless_driver' => ($validated['enable_builtin_wifi'] ?? false) ? ($validated['wireless_driver'] ?? null) : null,
            'hotspot_ssid' => $validated['hotspot_ssid'] ?? null,
            // 2026-12-13: only meaningful while built-in Wi-Fi is itself
            // on -- the same "force-blank while the prerequisite is off"
            // self-heal this file already applies to the extra-port
            // fields above, so a stray value can never survive into a
            // router that doesn't even have a radio enabled.
            'builtin_wifi_interface_2' => ($validated['enable_builtin_wifi'] ?? false)
                ? ($validated['second_builtin_wifi_interface'] ?? null)
                : null,
            'hotspot_ssid_2' => ($validated['enable_builtin_wifi'] ?? false)
                ? ($validated['hotspot_ssid_2'] ?? null)
                : null,
            'wan1' => $validated['wan1_port'] ?? null,
            'trunk_port' => $validated['trunk_port'] ?? null,
            'pi_port' => $validated['pi_port'] ?? null,
            'extra_hotspot_port_numbers' => $extraHotspotPorts
                ->map(fn (string $name) => RouterPortLayout::portNumberFromInterfaceName($name))
                ->filter()
                ->implode(','),
            'extra_hotspot_ports' => $extraHotspotPorts->implode(','),
            // 2026-12-11: see provisioningRules() above -- always included
            // as a bool (not filtered out when false) the same way
            // enable_builtin_wifi already is, since RouterManagementService::
            // assertFeaturesAllowedByPlan() only treats a genuine `true`
            // here as "requesting this feature."
            'enable_lan' => (bool) ($validated['enable_lan'] ?? false),
            'enable_staff' => (bool) ($validated['enable_staff'] ?? false),
            'enable_pos' => (bool) ($validated['enable_pos'] ?? false),
            'enable_pppoe' => (bool) ($validated['enable_pppoe'] ?? false),
            'extra_lan_port_numbers' => $extraLanPorts
                ->map(fn (string $name) => RouterPortLayout::portNumberFromInterfaceName($name))
                ->filter()
                ->implode(','),
            'extra_lan_ports' => $extraLanPorts->implode(','),
            'extra_staff_port_numbers' => $extraStaffPorts
                ->map(fn (string $name) => RouterPortLayout::portNumberFromInterfaceName($name))
                ->filter()
                ->implode(','),
            'extra_staff_ports' => $extraStaffPorts->implode(','),
            'extra_pos_port_numbers' => $extraPosPorts
                ->map(fn (string $name) => RouterPortLayout::portNumberFromInterfaceName($name))
                ->filter()
                ->implode(','),
            'extra_pos_ports' => $extraPosPorts->implode(','),
            'extra_pppoe_port_numbers' => $extraPppoePorts
                ->map(fn (string $name) => RouterPortLayout::portNumberFromInterfaceName($name))
                ->filter()
                ->implode(','),
            'extra_pppoe_ports' => $extraPppoePorts->implode(','),
            'extra_trunk_port_numbers' => $extraTrunkPorts
                ->map(fn (string $name) => RouterPortLayout::portNumberFromInterfaceName($name))
                ->filter()
                ->implode(','),
            'extra_trunk_ports' => $extraTrunkPorts->implode(','),
            // Only while POS is on; a new router gets its own random POS
            // password rather than the shared built-in default.
            'pos_ssid' => $posEnabled ? ($validated['pos_ssid'] ?? null) : null,
            'pos_wifi_password' => $posEnabled ? ($validated['pos_wifi_password'] ?? Str::random(12)) : null,
            // enable_mgmt_wifi defaults to true (fresh generated password)
            // for the same reason and via the same "new-router-only, never
            // the shared update-merge defaults" scoping as the port default
            // above -- see RoutersIndex::resetForm()'s own docblock for the
            // full reasoning (a wireless fallback path to the management
            // VLAN, worth having by default). Harmless when the mobile
            // Hardware step's own enable_builtin_wifi toggle ends up off --
            // builtinWifiLines() gates its entire output on that toggle.
            // array_key_exists, not ?? -- an explicit `false` from the
            // mobile wizard (the admin deliberately turning this off) must
            // not be silently overridden back to true by the ?? fallback.
            'enable_mgmt_wifi' => array_key_exists('enable_mgmt_wifi', $validated) ? (bool) $validated['enable_mgmt_wifi'] : true,
            'mgmt_wifi_ssid' => $validated['mgmt_wifi_ssid'] ?? null,
            'mgmt_wifi_password' => $validated['mgmt_wifi_password'] ?? Str::random(16),
            'skip_wired_mgmt_port' => (bool) ($validated['skip_wired_mgmt_port'] ?? false),
            'skip_vlan_trunk' => (bool) ($validated['skip_vlan_trunk'] ?? false),
        ], fn ($value) => $value !== null && $value !== '');
    }
}
