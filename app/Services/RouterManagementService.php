<?php

namespace App\Services;

use App\Models\Router;
use App\Models\Shop;
use App\Models\User;
use App\Support\BillingPlanLimits;
use App\Support\CidrOverlap;
use App\Support\RouterPortLayout;
use App\Support\TenantAccess;
use App\Support\WireGuardKeyPair;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class RouterManagementService
{
    public function __construct(
        private readonly RadiusProvisioningService $radius,
        private readonly WireGuardPeerSyncService $wireGuard,
        private readonly WireGuardRouteSyncService $wireGuardRoutes,
        private readonly ZeroTierMembershipSyncService $zeroTier,
        private readonly ZeroTierControllerService $zeroTierController,
    ) {}

    /**
     * @param  array<string, mixed>|null  $provisioningSettings  the live/submitted provisioning_settings
     *                                                           array, used to cross-check port role numbers against each other and against port_count.
     *                                                           Both call sites (RoutersIndex::save() and validated()) already have this available at the
     *                                                           point they call rules(), since it's either bound Livewire component state or raw request input.
     */
    public function rules(User $user, ?Router $router = null, ?array $provisioningSettings = null): array
    {
        return [
            'shop_id' => ['required', TenantAccess::shopExistsRule($user)],
            'name' => ['required', 'string', 'max:255'],
            'nas_identifier' => ['required', 'string', 'max:255', Rule::unique('routers')->ignore($router)],
            'wireguard_internal_ip' => ['required', 'ip', Rule::unique('routers')->ignore($router)],
            'shared_secret' => [$router ? 'nullable' : 'required', 'string', 'max:255'],
            'wireguard_endpoint_override_host' => ['nullable', 'string', 'max:255'],
            'wireguard_endpoint_override_port' => ['nullable', 'integer', 'min:1', 'max:65535'],
            'tunnel_mode' => ['nullable', Rule::in(['wireguard', 'wireguard_zerotier', 'zerotier'])],
            'zerotier_node_id' => [
                'required_if:tunnel_mode,wireguard_zerotier,zerotier',
                'nullable', 'string', 'max:16', Rule::unique('routers')->ignore($router),
            ],
            'zerotier_ip' => ['nullable', 'ip', Rule::unique('routers')->ignore($router)],
            'provisioning_settings' => ['nullable', 'array'],
            'provisioning_settings.profile' => ['nullable', Rule::in(['starlink_plaza', 'small_hotspot', 'pppoe_isp'])],
            'provisioning_settings.port_count' => [
                'nullable', 'integer', 'min:2', 'max:64',
                $this->portConflictRule($provisioningSettings ?? []),
            ],
            'provisioning_settings.ports_advanced_mode' => ['nullable', 'boolean'],
            'provisioning_settings.wan1_port_number' => ['nullable', 'integer', 'min:1'],
            'provisioning_settings.wan2_port_number' => ['nullable', 'integer', 'min:1'],
            'provisioning_settings.trunk_port_number' => ['nullable', 'integer', 'min:1'],
            'provisioning_settings.pi_port_number' => ['nullable', 'integer', 'min:1'],
            'provisioning_settings.wan1' => ['nullable', 'string', 'max:40'],
            'provisioning_settings.wan2' => ['nullable', 'string', 'max:40'],
            'provisioning_settings.trunk_port' => ['nullable', 'string', 'max:40'],
            'provisioning_settings.pi_port' => ['nullable', 'string', 'max:40'],
            'provisioning_settings.extra_mgmt_port_numbers' => ['nullable', 'string', 'max:120', 'regex:/^\d+(,\s*\d+)*$/'],
            'provisioning_settings.extra_trunk_port_numbers' => ['nullable', 'string', 'max:120', 'regex:/^\d+(,\s*\d+)*$/'],
            'provisioning_settings.extra_hotspot_port_numbers' => ['nullable', 'string', 'max:120', 'regex:/^\d+(,\s*\d+)*$/'],
            'provisioning_settings.extra_staff_port_numbers' => [
                'nullable', 'string', 'max:120', 'regex:/^\d+(,\s*\d+)*$/',
                Rule::prohibitedIf(fn () => ! (bool) data_get($provisioningSettings, 'enable_staff')),
            ],
            'provisioning_settings.extra_pos_port_numbers' => [
                'nullable', 'string', 'max:120', 'regex:/^\d+(,\s*\d+)*$/',
                Rule::prohibitedIf(fn () => ! (bool) data_get($provisioningSettings, 'enable_pos')),
            ],
            'provisioning_settings.extra_pppoe_port_numbers' => [
                'nullable', 'string', 'max:120', 'regex:/^\d+(,\s*\d+)*$/',
                Rule::prohibitedIf(fn () => ! (bool) data_get($provisioningSettings, 'enable_pppoe')),
            ],
            'provisioning_settings.extra_lan_port_numbers' => [
                'nullable', 'string', 'max:120', 'regex:/^\d+(,\s*\d+)*$/',
                Rule::prohibitedIf(fn () => ! (bool) data_get($provisioningSettings, 'enable_lan')),
            ],
            'provisioning_settings.extra_mgmt_ports' => ['nullable', 'string', 'max:200'],
            'provisioning_settings.extra_trunk_ports' => ['nullable', 'string', 'max:200'],
            'provisioning_settings.extra_hotspot_ports' => ['nullable', 'string', 'max:200'],
            'provisioning_settings.extra_staff_ports' => ['nullable', 'string', 'max:200'],
            'provisioning_settings.extra_pos_ports' => ['nullable', 'string', 'max:200'],
            'provisioning_settings.extra_pppoe_ports' => ['nullable', 'string', 'max:200'],
            'provisioning_settings.extra_lan_ports' => ['nullable', 'string', 'max:200'],
            'provisioning_settings.builtin_wifi_interface' => ['required_if:provisioning_settings.enable_builtin_wifi,true', 'nullable', 'string', 'max:40'],
            // 2026-12-13: no web-wizard UI exists for a dual-band router's
            // second radio (that's mobile zero-touch-only, see
            // MikroTikProvisioningService::provisioningSettings()'s own
            // docblock for the merge/separate feature) -- these two rules
            // exist purely so a web-wizard edit on a router that DOES have
            // one set doesn't silently wipe it. routerProvisioningSettings()
            // already merges the router's full existing saved settings into
            // this Livewire component's own state on edit-open, but
            // Livewire's validate() only ever returns keys a rule actually
            // covers -- without these, an uncovered key gets dropped from
            // the validated data entirely, and normalizeProvisioningSettings()'s
            // own array_replace(defaults, settings) would then fall back
            // to the blank default on the very next save.
            'provisioning_settings.builtin_wifi_interface_2' => ['nullable', 'string', 'max:40'],
            'provisioning_settings.wireless_driver' => ['nullable', 'in:wifi,legacy'],
            'provisioning_settings.hotspot_ssid_2' => ['nullable', 'string', 'max:32'],
            'provisioning_settings.hotspot_ssid' => ['nullable', 'string', 'max:32'],
            'provisioning_settings.pos_ssid' => ['nullable', 'string', 'max:32'],
            'provisioning_settings.mgmt_wifi_ssid' => ['nullable', 'string', 'max:32'],
            'provisioning_settings.staff_wifi_password' => [
                Rule::requiredIf(fn () => (bool) data_get($provisioningSettings, 'enable_builtin_wifi') && (bool) data_get($provisioningSettings, 'enable_staff')),
                'nullable', 'string', 'min:8', 'max:63',
            ],
            'provisioning_settings.pos_wifi_password' => [
                Rule::requiredIf(fn () => (bool) data_get($provisioningSettings, 'enable_builtin_wifi') && (bool) data_get($provisioningSettings, 'enable_pos')),
                'nullable', 'string', 'min:8', 'max:63',
            ],
            'provisioning_settings.mgmt_wifi_password' => [
                Rule::requiredIf(fn () => (bool) data_get($provisioningSettings, 'enable_builtin_wifi') && (bool) data_get($provisioningSettings, 'enable_mgmt_wifi')),
                'nullable', 'string', 'min:8', 'max:63',
            ],
            'provisioning_settings.download_limit' => ['nullable', 'string', 'max:20'],
            'provisioning_settings.upload_limit' => ['nullable', 'string', 'max:20'],
            'provisioning_settings.mgmt_vlan' => ['nullable', 'integer', 'min:1', 'max:4094'],
            'provisioning_settings.hotspot_vlan' => ['nullable', 'integer', 'min:1', 'max:4094'],
            'provisioning_settings.staff_vlan' => ['nullable', 'integer', 'min:1', 'max:4094'],
            'provisioning_settings.pppoe_vlan' => ['nullable', 'integer', 'min:1', 'max:4094'],
            'provisioning_settings.pos_vlan' => ['nullable', 'integer', 'min:1', 'max:4094'],
            'provisioning_settings.mgmt_gateway' => ['nullable', 'string', 'max:32'],
            'provisioning_settings.mgmt_network' => ['nullable', 'string', 'max:32'],
            'provisioning_settings.mgmt_pool' => ['nullable', 'string', 'max:64'],
            'provisioning_settings.hotspot_gateway' => ['nullable', 'string', 'max:32'],
            'provisioning_settings.hotspot_network' => ['nullable', 'string', 'max:32'],
            'provisioning_settings.hotspot_pool' => ['nullable', 'string', 'max:64'],
            'provisioning_settings.staff_gateway' => ['nullable', 'string', 'max:32'],
            'provisioning_settings.staff_network' => ['nullable', 'string', 'max:32'],
            'provisioning_settings.staff_pool' => ['nullable', 'string', 'max:64'],
            'provisioning_settings.pos_gateway' => ['nullable', 'string', 'max:32'],
            'provisioning_settings.pos_network' => ['nullable', 'string', 'max:32'],
            'provisioning_settings.pos_pool' => ['nullable', 'string', 'max:64'],
            'provisioning_settings.pppoe_gateway' => ['nullable', 'string', 'max:32'],
            'provisioning_settings.pppoe_network' => ['nullable', 'string', 'max:32'],
            'provisioning_settings.pppoe_pool' => ['nullable', 'string', 'max:64'],
            'provisioning_settings.lan_vlan' => ['nullable', 'integer', 'min:1', 'max:4094'],
            'provisioning_settings.lan_gateway' => ['nullable', 'string', 'max:32'],
            'provisioning_settings.lan_network' => ['nullable', 'string', 'max:32'],
            'provisioning_settings.lan_pool' => ['nullable', 'string', 'max:64'],
            'provisioning_settings.lan_download_limit' => ['nullable', 'string', 'max:20'],
            'provisioning_settings.lan_upload_limit' => ['nullable', 'string', 'max:20'],
            'provisioning_settings.enable_builtin_wifi' => ['nullable', 'boolean'],
            'provisioning_settings.enable_staff' => ['nullable', 'boolean'],
            'provisioning_settings.enable_mgmt_wifi' => ['nullable', 'boolean'],
            'provisioning_settings.enable_mgmt_mac_auth' => ['nullable', 'boolean'],
            'provisioning_settings.enable_pos' => ['nullable', 'boolean'],
            'provisioning_settings.enable_pppoe' => ['nullable', 'boolean'],
            'provisioning_settings.enable_lan' => ['nullable', 'boolean'],
            'provisioning_settings.enable_realtime_qos' => ['nullable', 'boolean'],
            'provisioning_settings.prevent_tethering' => ['nullable', 'boolean'],
            'provisioning_settings.enable_second_wan' => ['nullable', 'boolean'],
            // 2026-12-13, direct request: free up ports on a compact/small
            // router (e.g. RB951Ui) by making the two "always-present"
            // physical port roles -- the wired management port and the
            // VLAN trunk port -- genuinely optional. skip_wired_mgmt_port
            // can only ever be true alongside enable_mgmt_wifi -- both off
            // at once would be a total admin lockout with no remote way
            // back in, so this is a hard server-side rule, not just UI
            // copy. skip_vlan_trunk's own safety net (every currently-
            // enabled network must have an alternative physical/Wi-Fi path
            // before it can be turned on) needs several sibling settings
            // inspected together, so it's enforced in
            // assertTrunkSkipHasAlternativePaths() below instead of a
            // single Rule closure.
            'provisioning_settings.skip_wired_mgmt_port' => [
                'nullable', 'boolean',
                // Rule::prohibitedIf() doesn't work here the way it does for
                // the string extra-port fields above -- their "off" value is
                // a blank string, which Laravel's own emptiness check
                // recognizes; a boolean's "off" value is a real `false`,
                // which that same check does NOT treat as empty, so
                // prohibitedIf would wrongly flag every plain `false`
                // submission (i.e. every router that's never touched this
                // toggle at all) as a violation. A direct closure rule
                // checking the actual submitted value sidesteps that
                // mismatch entirely.
                function (string $attribute, mixed $value, Closure $fail) use ($provisioningSettings): void {
                    if ((bool) $value && ! (bool) data_get($provisioningSettings, 'enable_mgmt_wifi')) {
                        $fail('Wi-Fi-only management needs Management Wi-Fi turned on first.');
                    }
                },
            ],
            'provisioning_settings.skip_vlan_trunk' => ['nullable', 'boolean'],
            'provisioning_settings.route_lan_through_tunnel' => [
                'nullable', 'boolean',
                $this->lanRoutingOverlapRule($router, $provisioningSettings ?? []),
            ],
            'is_online' => ['nullable', 'boolean'],
        ];
    }

    public function validated(Request $request, ?Router $router = null): array
    {
        // Blank optional inputs submit as "" from HTML forms, not absent -- normalize
        // to null first so `nullable` short-circuits `integer`/etc. instead of failing
        // validation on an intentionally-empty field.
        $request->merge([
            'wireguard_endpoint_override_host' => $request->filled('wireguard_endpoint_override_host') ? $request->input('wireguard_endpoint_override_host') : null,
            'wireguard_endpoint_override_port' => $request->filled('wireguard_endpoint_override_port') ? $request->input('wireguard_endpoint_override_port') : null,
        ]);

        $data = $request->validate($this->rules($request->user(), $router, (array) $request->input('provisioning_settings', [])));

        if (! $router) {
            $data += ['is_online' => false];
        }

        // Not normalized here -- create()/update() already normalize whatever they're
        // given (they're also called directly with raw validated data from the Livewire
        // wizard, which doesn't route through this method at all). Normalizing here too
        // would run it twice for the HTTP path, and derivePortInterfaceNames() isn't
        // idempotent against its own already-defaulted output.
        return $data;
    }

    public function create(array $data, User $user): Router
    {
        BillingPlanLimits::assertCanCreateRouter($user);
        $this->assertFeaturesAllowedByPlan($data, $user);
        $this->assertMgmtWifiFallbackExistsBeforeSkippingWiredPort($data);
        $this->assertTrunkSkipHasAlternativePaths($data);

        $router = Router::create($this->normalize($data));

        // 2026-12-11: a genuinely NEW router's hotspot html-directory now
        // defaults to RouterOS's own factory "hotspot" folder instead of
        // the implicit DEFAULT_HOTSPOT_DIRECTORY ("flash/hotspot") every
        // prior router silently relied on -- confirmed live, a freshly
        // created "flash/hotspot" directory only ever gets the bare
        // login.html stub pushHotspotLoginPage() pushes, never the
        // alogin.html/rlogin.html/xml/* auxiliary files RouterOS's hotspot
        // engine apparently needs to actually serve anything (every request
        // 404s regardless of how it arrives -- direct IP, /login path, or a
        // real captive-portal redirect -- until those files exist
        // alongside it). "hotspot" already ships with the complete set on
        // every router out of the box, so just pointing a brand-new router
        // there from the start sidesteps the gap entirely, with zero new
        // file-pushing mechanism needed. Set only here, in create() -- never
        // update() -- so an already-existing router (including one already
        // relying on "flash/hotspot" and already working, e.g. because an
        // admin copied the auxiliary files there by hand at some point) is
        // completely unaffected; this follows the exact same "new-router-
        // only default, existing routers untouched" pattern already
        // established for the port-4/mgmt-wifi defaults in RoutersIndex.
        $router->forceFill(['hotspot_login_directory' => 'hotspot'])->save();

        $this->radius->syncRouter($router);
        $this->syncWireGuardPeers();
        $this->syncWireGuardRoutes();
        $this->syncZeroTierMembership();
        // "Hoping adding or deleting router would not break it again"
        // (2026-12-11) -- see RadiusProvisioningService::
        // restartServiceAfterRouterChange()'s own docblock. Deliberately
        // not called from update() below -- most edits don't change
        // whether FreeRADIUS recognizes this router's IP at all.
        $this->radius->restartServiceAfterRouterChange();

        return $router;
    }

    public function update(Router $router, array $data, User $user): Router
    {
        TenantAccess::assertRouter($router, $user);
        $this->assertFeaturesAllowedByPlan($data, $user, $router);
        $this->assertMgmtWifiFallbackExistsBeforeSkippingWiredPort($data);
        $this->assertTrunkSkipHasAlternativePaths($data);

        $router->update($this->normalize($data, $router));
        $this->radius->syncRouter($router);
        $this->syncWireGuardPeers();
        $this->syncWireGuardRoutes();
        $this->syncZeroTierMembership();

        return $router;
    }

    /**
     * 2026-12-11, direct request: "the feature hotspot, lan, staff, pos,
     * pppoe, can be based on plan, so not every tenant could be able to
     * check the options when provisioning a router." The wizard itself
     * already hides a disallowed toggle (RoutersIndex reads
     * BillingPlanLimits::planSupportsFeature() to decide what to render),
     * but that alone doesn't stop a direct form POST -- this is the
     * server-side enforcement sibling, checked on every create()/update()
     * regardless of which path submitted the data.
     *
     * Only the off-to-on transition is blocked, not every re-save of an
     * already-enabled feature -- a tenant whose plan is downgraded after
     * they'd already turned POS/Staff/LAN/PPPoE on must still be able to
     * save unrelated changes to that same router (a new IP, a renamed
     * identity, etc.) without being locked out by a toggle they never
     * touched this time. $router is null on create(), where there's no
     * "already on" state to compare against -- any true value there is
     * always a genuine new enable.
     */
    private function assertFeaturesAllowedByPlan(array $data, User $user, ?Router $router = null): void
    {
        $toggles = [
            'enable_lan' => ['lan', 'the LAN network'],
            'enable_staff' => ['staff_wifi', 'the Staff/Management Wi-Fi network'],
            'enable_pos' => ['pos', 'the POS network'],
            'enable_pppoe' => ['pppoe', 'PPPoE'],
            'prevent_tethering' => ['anti_tethering', 'hotspot sharing prevention'],
        ];

        foreach ($toggles as $settingKey => [$feature, $label]) {
            $requestedOn = (bool) data_get($data, "provisioning_settings.{$settingKey}", false);
            $alreadyOn = $router && (bool) data_get($router->provisioning_settings, $settingKey, false);

            if ($requestedOn && ! $alreadyOn) {
                BillingPlanLimits::assertCanEnableFeature($user, $feature, $label);
            }
        }
    }

    /**
     * 2026-12-13, direct request: skipping the VLAN trunk port only makes
     * sense once every currently-enabled network has a real alternative
     * way to physically reach this router -- its own dedicated untagged
     * access port, or (where a Wi-Fi equivalent genuinely exists) the
     * built-in radio. Confirmed via code reading before building this:
     * PPPoE and "pure LAN" are both architecturally wired-only with no
     * Wi-Fi equivalent at all, so those two are the hard failure cases --
     * skipping the trunk with either enabled and no matching extra-port
     * list configured would leave that whole VLAN with zero physical
     * ingress, not just a degraded one.
     *
     * Checked against the SUBMITTED data, not the normalized/merged
     * settings -- this has to run before normalizeProvisioningSettings()
     * blanks extra_trunk_ports (irrelevant here) and reads the same raw
     * provisioning_settings shape assertFeaturesAllowedByPlan() already
     * does.
     */
    /**
     * The hard "can't skip the wired path without the wireless one" check
     * also lives as a closure in rules() (for the web wizard's own
     * field-level error display), but that closure is only ever reached
     * through THIS service's own rules()/validated() -- the mobile
     * zero-touch endpoint (Api\RouterProvisioningController::store()) has
     * its own, separate provisioningRules() and never calls rules() at
     * all. Checking it again here, unconditionally inside create()/
     * update(), is what makes it a real invariant regardless of which
     * entry point submitted the data -- the same "enforce it at the
     * service layer, not just one caller's form" reasoning
     * assertFeaturesAllowedByPlan() already follows for plan gating.
     */
    private function assertMgmtWifiFallbackExistsBeforeSkippingWiredPort(array $data): void
    {
        $settings = (array) data_get($data, 'provisioning_settings', []);

        if ((bool) data_get($settings, 'skip_wired_mgmt_port', false) && ! (bool) data_get($settings, 'enable_mgmt_wifi', false)) {
            throw ValidationException::withMessages([
                'provisioning_settings.skip_wired_mgmt_port' => 'Wi-Fi-only management needs Management Wi-Fi turned on first.',
            ]);
        }
    }

    private function assertTrunkSkipHasAlternativePaths(array $data): void
    {
        $settings = (array) data_get($data, 'provisioning_settings', []);

        if (! (bool) data_get($settings, 'skip_vlan_trunk', false)) {
            return;
        }

        $enableBuiltinWifi = (bool) data_get($settings, 'enable_builtin_wifi', false);

        $checks = [
            'the customer hotspot network' => [true, 'extra_hotspot_ports', true],
            'PPPoE' => [(bool) data_get($settings, 'enable_pppoe', false), 'extra_pppoe_ports', false],
            'the LAN network' => [(bool) data_get($settings, 'enable_lan', false), 'extra_lan_ports', false],
            'the Staff Wi-Fi network' => [(bool) data_get($settings, 'enable_staff', false), 'extra_staff_ports', true],
            'the POS network' => [(bool) data_get($settings, 'enable_pos', false), 'extra_pos_ports', true],
        ];

        foreach ($checks as $label => [$networkEnabled, $extraPortsKey, $wifiCanCover]) {
            if (! $networkEnabled) {
                continue;
            }

            $hasExtraPort = filled(data_get($settings, $extraPortsKey));
            $hasWifiPath = $wifiCanCover && $enableBuiltinWifi;

            if (! $hasExtraPort && ! $hasWifiPath) {
                throw ValidationException::withMessages([
                    'provisioning_settings.skip_vlan_trunk' => "Can't skip the VLAN trunk port while {$label} has no other way to reach this router -- add a dedicated access port for it".($wifiCanCover ? ', or turn on the built-in Wi-Fi radio' : '').' first.',
                ]);
            }
        }
    }

    public function delete(Router $router, User $user): void
    {
        TenantAccess::assertRouter($router, $user);

        if (filled($router->zerotier_node_id)) {
            // Best-effort, same as the RADIUS cleanup below -- a controller that's
            // unreachable right now shouldn't block deleting the router record itself.
            $this->zeroTierController->deauthorizeMember($router->zerotier_node_id);
        }

        $router->delete();
        $this->radius->deleteRouter($router);
        // desiredRoutes() is computed fresh from the DB each run, so a router deleted
        // above (whether or not it had route_lan_through_tunnel enabled) is already
        // excluded by the time this runs -- this is what actually removes its subnet
        // from the Pi's routing table, not a special-cased delete branch.
        $this->syncWireGuardRoutes();
        // "Hoping adding or deleting router would not break it again"
        // (2026-12-11) -- see RadiusProvisioningService::
        // restartServiceAfterRouterChange()'s own docblock.
        $this->radius->restartServiceAfterRouterChange();
    }

    /**
     * Undoes delete(): the router keeps its keys, secret and API password,
     * so the physical router (which still has them) reconnects with no
     * re-paste. Counts against the plan's router limit like a new router.
     */
    public function restore(Router $router, User $user): Router
    {
        TenantAccess::assertRouter($router, $user);

        if (! $router->trashed()) {
            return $router;
        }

        BillingPlanLimits::assertCanCreateRouter($user);

        $router->restore();

        $this->radius->syncRouter($router);
        $this->syncWireGuardPeers();
        $this->syncWireGuardRoutes();

        if (filled($router->zerotier_node_id)) {
            // delete() de-authorized the node; authorize it again directly,
            // since the scheduled ZeroTier sync may be switched off.
            $result = $this->zeroTier->authorizeRouter($router);

            if (! $result['success']) {
                Log::warning('ZeroTier re-authorize after router restore failed', [
                    'router_id' => $router->id,
                    'error' => $result['error'],
                ]);
            }
        }

        $this->radius->restartServiceAfterRouterChange();

        return $router;
    }

    /**
     * Permanently removes routers archived longer than the retention
     * window. Their RADIUS/ZeroTier cleanup already happened in delete().
     */
    public function purgeArchived(int $days, bool $dryRun = false): int
    {
        $query = Router::onlyTrashed()->where('deleted_at', '<', now()->subDays($days));

        if ($dryRun) {
            return $query->count();
        }

        $count = 0;

        foreach ($query->get() as $router) {
            $router->forceDelete();
            $count++;
        }

        return $count;
    }

    public function regenerateWireguardKey(Router $router, User $user): Router
    {
        TenantAccess::assertRouter($router, $user);

        $keyPair = WireGuardKeyPair::generate();

        $router->update([
            'wireguard_private_key' => $keyPair['private'],
            'wireguard_public_key' => $keyPair['public'],
        ]);

        $this->syncWireGuardPeers();

        return $router;
    }

    public function regenerateApiCredentials(Router $router, User $user): Router
    {
        TenantAccess::assertRouter($router, $user);

        $router->update([
            'api_username' => Router::API_USERNAME,
            'api_password' => Str::random(32),
            'api_port' => Router::API_PORT,
        ]);

        return $router;
    }

    public function normalize(array $data, ?Router $router = null): array
    {
        if (array_key_exists('is_online', $data)) {
            $data['is_online'] = (bool) $data['is_online'];
        } elseif (! $router) {
            $data['is_online'] = false;
        }

        // Not required -- callers that don't know about tunnel_mode yet (the legacy
        // non-Livewire admin.routers.store/update form kept for regression coverage,
        // any future API consumer) get the same 'wireguard' default the DB column and
        // Router model attribute already fall back to, rather than a hard validation
        // error for a field that's purely additive to the existing router flow. Only
        // applied on create -- on update, omitting it must leave an existing router's
        // saved tunnel_mode untouched rather than silently resetting it to 'wireguard'
        // (the same reasoning as the is_online handling just above).
        if (blank($data['tunnel_mode'] ?? null)) {
            if (! $router) {
                $data['tunnel_mode'] = 'wireguard';
            } else {
                unset($data['tunnel_mode']);
            }
        }

        $data['provisioning_settings'] = $this->normalizeProvisioningSettings($data['provisioning_settings'] ?? []);

        if ($router && blank($data['shared_secret'] ?? null)) {
            unset($data['shared_secret']);
        }

        return $data;
    }

    public function suggestedWireguardInternalIp(): string
    {
        $lastOctet = Router::withTrashed()
            ->where('wireguard_internal_ip', 'like', '10.8.0.%')
            ->pluck('wireguard_internal_ip')
            ->map(fn (string $ip): int => (int) str($ip)->afterLast('.')->toString())
            ->max();

        return '10.8.0.'.max(10, ($lastOctet ?? 9) + 1);
    }

    public function suggestedZeroTierIp(): string
    {
        $prefix = (string) config('services.zerotier.ip_prefix', '10.9.0');

        $lastOctet = Router::withTrashed()
            ->where('zerotier_ip', 'like', $prefix.'.%')
            ->pluck('zerotier_ip')
            ->map(fn (string $ip): int => (int) str($ip)->afterLast('.')->toString())
            ->max();

        return $prefix.'.'.max(10, ($lastOctet ?? 9) + 1);
    }

    public function suggestedNasIdentifier(Shop $shop): string
    {
        $base = Str::slug($shop->name) ?: 'router';
        $suffix = 1;

        do {
            $candidate = "{$base}-{$suffix}";
            $suffix++;
        } while (Router::withTrashed()->where('nas_identifier', $candidate)->exists());

        return $candidate;
    }

    public function suggestedSharedSecret(): string
    {
        return Str::random(32);
    }

    private function syncWireGuardPeers(): void
    {
        $result = $this->wireGuard->reconcile();

        if (($result['errors'] ?? []) !== []) {
            Log::warning('WireGuard peer sync after router save reported errors', [
                'interface' => $result['interface'] ?? null,
                'errors' => $result['errors'],
            ]);
        }
    }

    private function syncWireGuardRoutes(): void
    {
        $result = $this->wireGuardRoutes->reconcile();

        if (($result['errors'] ?? []) !== []) {
            Log::warning('WireGuard route sync after router save reported errors', [
                'interface' => $result['interface'] ?? null,
                'errors' => $result['errors'],
            ]);
        }
    }

    private function syncZeroTierMembership(): void
    {
        $result = $this->zeroTier->reconcile();

        if (($result['errors'] ?? []) !== []) {
            Log::warning('ZeroTier membership sync after router save reported errors', [
                'errors' => $result['errors'],
            ]);
        }
    }

    public function defaultProvisioningSettings(?string $profile = null): array
    {
        $profile = in_array($profile, ['starlink_plaza', 'small_hotspot', 'pppoe_isp'], true)
            ? $profile
            : 'starlink_plaza';

        return [
            'profile' => $profile,
            'port_count' => 8,
            'ports_advanced_mode' => false,
            'wan1_port_number' => 1,
            'wan2_port_number' => 8,
            'trunk_port_number' => 2,
            'pi_port_number' => 3,
            'wan1' => 'ether1',
            'wan2' => 'ether8',
            'trunk_port' => 'ether2',
            'pi_port' => 'ether3',
            'extra_mgmt_port_numbers' => '',
            'extra_trunk_port_numbers' => '',
            'extra_hotspot_port_numbers' => '',
            'extra_staff_port_numbers' => '',
            'extra_pos_port_numbers' => '',
            'extra_pppoe_port_numbers' => '',
            'extra_lan_port_numbers' => '',
            'extra_mgmt_ports' => '',
            'extra_trunk_ports' => '',
            'extra_hotspot_ports' => '',
            'extra_staff_ports' => '',
            'extra_pos_ports' => '',
            'extra_pppoe_ports' => '',
            'extra_lan_ports' => '',
            'builtin_wifi_interface' => 'wifi1',
            'wireless_driver' => 'wifi',
            // 2026-12-13, direct request on a dual-band hAP ax²: a second
            // physical radio's own interface name (e.g. "wifi2") and,
            // separate-SSID mode only, its own SSID -- blank for every
            // existing/single-radio router (the overwhelming common case),
            // matching MikroTikProvisioningService::provisioningSettings()'s
            // own defaults exactly (the "two places must not disagree"
            // precedent this file already follows for every other setting).
            'builtin_wifi_interface_2' => '',
            'hotspot_ssid_2' => '',
            'hotspot_ssid' => 'MMS Hotspot',
            'pos_ssid' => 'MMS POS',
            'mgmt_wifi_ssid' => 'MMS Mgmt',
            'staff_wifi_password' => 'MmsStaff2026!',
            'pos_wifi_password' => 'MmsPos2026!',
            'mgmt_wifi_password' => 'MmsMgmt2026!',
            'download_limit' => match ($profile) {
                'small_hotspot' => '80M',
                'pppoe_isp' => '150M',
                default => '120M',
            },
            'upload_limit' => match ($profile) {
                'small_hotspot' => '15M',
                'pppoe_isp' => '25M',
                default => '20M',
            },
            'mgmt_vlan' => 10,
            'hotspot_vlan' => 20,
            'staff_vlan' => 30,
            'pppoe_vlan' => 40,
            'pos_vlan' => 50,
            'mgmt_gateway' => '192.168.10.1/24',
            'mgmt_network' => '192.168.10.0/24',
            'mgmt_pool' => '192.168.10.10-192.168.10.250',
            'hotspot_gateway' => '10.5.50.1/23',
            'hotspot_network' => '10.5.50.0/23',
            'hotspot_pool' => '10.5.50.10-10.5.51.250',
            'staff_gateway' => '192.168.30.1/24',
            'staff_network' => '192.168.30.0/24',
            'staff_pool' => '192.168.30.10-192.168.30.250',
            'pos_gateway' => '192.168.50.1/24',
            'pos_network' => '192.168.50.0/24',
            'pos_pool' => '192.168.50.10-192.168.50.250',
            'pppoe_gateway' => '172.16.40.1/24',
            'pppoe_network' => '172.16.40.0/24',
            'pppoe_pool' => '172.16.40.10-172.16.40.250',
            'lan_vlan' => 60,
            'lan_gateway' => '172.16.60.1/24',
            'lan_network' => '172.16.60.0/24',
            'lan_pool' => '172.16.60.10-172.16.60.250',
            'lan_download_limit' => '10M',
            'lan_upload_limit' => '10M',
            'enable_builtin_wifi' => false,
            // Default a new router to just hotspot + management -- direct
            // request to reduce how much has to be checked/debugged during
            // initial onboarding. Staff/POS/PPPoE each add their own VLAN,
            // addressing, and (if enable_builtin_wifi is also on) virtual
            // wifi SSID/hotspot-profile objects for the admin to verify;
            // none of that is needed until a tenant actually wants that
            // network, and it's a one-checkbox opt-in later via the wizard.
            'enable_staff' => false,
            'enable_mgmt_wifi' => false,
            'enable_mgmt_mac_auth' => false,
            'enable_pos' => false,
            'enable_pppoe' => false,
            'enable_lan' => false,
            'enable_realtime_qos' => true,
            'prevent_tethering' => false,
            'enable_second_wan' => false,
            'skip_wired_mgmt_port' => false,
            'skip_vlan_trunk' => false,
            'route_lan_through_tunnel' => false,
        ];
    }

    private function normalizeProvisioningSettings(array $settings): array
    {
        // Derive interface-name strings from *_port_number BEFORE the
        // blank-stripping filter below (and before merging in profile
        // defaults further down) -- a defaulted (not actually submitted)
        // port number must never overwrite an explicitly-typed raw
        // interface name like "sfp-sfpplus1", which is what the filter
        // ordering originally protected against. But derivePortInterfaceNames()
        // also needs to see an EXPLICITLY-CLEARED (blank) *_port_number key,
        // for the plural extra-port roles, to correctly blank its matching
        // *_ports string sibling too -- once array_filter() strips a blank
        // key, "cleared" and "never submitted" become indistinguishable to
        // it. Confirmed live 2026-10-15: without this ordering, clearing an
        // extra port's number field (whether by typing or via the visual
        // mapper) left its string sibling stale, which survived the save
        // untouched and resurrected the "removed" port on the very next
        // edit-open.
        $settings = $this->derivePortInterfaceNames($settings);
        $settings = array_filter($settings, fn ($value): bool => $value !== null && $value !== '');
        $settings = $settings + ['profile' => 'starlink_plaza'];
        $settings = array_replace($this->defaultProvisioningSettings((string) $settings['profile']), $settings);

        foreach (['enable_builtin_wifi', 'enable_staff', 'enable_mgmt_wifi', 'enable_mgmt_mac_auth', 'enable_pos', 'enable_pppoe', 'enable_lan', 'enable_realtime_qos', 'prevent_tethering', 'enable_second_wan', 'skip_wired_mgmt_port', 'skip_vlan_trunk', 'route_lan_through_tunnel', 'ports_advanced_mode'] as $field) {
            $settings[$field] = (bool) ($settings[$field] ?? false);
        }

        foreach (['mgmt_vlan', 'hotspot_vlan', 'staff_vlan', 'pppoe_vlan', 'pos_vlan', 'lan_vlan'] as $field) {
            $settings[$field] = (int) $settings[$field];
        }

        // The array_replace(defaults, settings) above silently refills
        // pi_port/trunk_port with their hardcoded ether3/ether2 defaults
        // the moment either is blank (array_filter stripped it a few
        // lines up) -- correct for every router that doesn't opt into
        // either toggle, but exactly the "default-refill" this feature
        // exists to stop once an admin has deliberately freed the port.
        // This has to run AFTER the boolean cast above (so the toggle's
        // own value is a clean bool, not whatever raw truthy/falsy form
        // was submitted) and is the one place that actually makes the
        // port disappear, rather than just hiding it in the UI.
        if ($settings['skip_wired_mgmt_port']) {
            $settings['pi_port'] = '';
            $settings['pi_port_number'] = null;
        }

        if ($settings['skip_vlan_trunk']) {
            $settings['trunk_port'] = '';
            $settings['trunk_port_number'] = null;
            $settings['extra_trunk_ports'] = '';
            $settings['extra_trunk_port_numbers'] = '';
        }

        return $settings;
    }

    /**
     * Turns wan1_port_number/wan2_port_number/trunk_port_number/pi_port_number into the
     * "etherN" strings MikroTikProvisioningService actually reads (wan1/wan2/trunk_port/
     * pi_port) -- so that service needs no changes at all to keep consuming the same shape.
     * Left untouched in advanced mode, where the raw strings are trusted as typed.
     *
     * Also derives the plural extra_{mgmt,hotspot,staff,pos}_port_numbers (comma-separated,
     * e.g. "5,6,7") into extra_{...}_ports (comma-separated interface names) the same way --
     * added for a router needing more untagged access ports per VLAN than the 4 singular
     * roles allow (e.g. a second untagged mgmt port for direct laptop testing, separate from
     * the Pi's own port). See App\Support\RouterPortLayout::interfaceNamesFromNumberList().
     */
    private function derivePortInterfaceNames(array $settings): array
    {
        if (($settings['ports_advanced_mode'] ?? false) === true) {
            return $settings;
        }

        foreach ([
            'wan1' => 'wan1_port_number',
            'wan2' => 'wan2_port_number',
            'trunk_port' => 'trunk_port_number',
            'pi_port' => 'pi_port_number',
        ] as $stringKey => $numberKey) {
            if (! empty($settings[$numberKey])) {
                $settings[$stringKey] = RouterPortLayout::interfaceName((int) $settings[$numberKey]);
            }
        }

        // Unlike the four singular roles above, these plural fields are
        // re-derived whenever the number key is present at all -- not just
        // when it's non-empty -- so an explicitly-cleared number (e.g. the
        // admin removed every extra staff port) correctly blanks the string
        // sibling too instead of leaving it stale. Safe to do even when
        // blank: RouterPortLayout::interfaceNamesFromNumberList('') returns
        // [], not null, so this never risks forcing advanced mode the way
        // doing the same for wan1/wan2/trunk_port/pi_port above would.
        foreach ([
            'extra_mgmt_ports' => 'extra_mgmt_port_numbers',
            'extra_trunk_ports' => 'extra_trunk_port_numbers',
            'extra_hotspot_ports' => 'extra_hotspot_port_numbers',
            'extra_staff_ports' => 'extra_staff_port_numbers',
            'extra_pos_ports' => 'extra_pos_port_numbers',
            'extra_pppoe_ports' => 'extra_pppoe_port_numbers',
            'extra_lan_ports' => 'extra_lan_port_numbers',
        ] as $stringKey => $numberKey) {
            if (array_key_exists($numberKey, $settings)) {
                $settings[$stringKey] = implode(',', RouterPortLayout::interfaceNamesFromNumberList((string) ($settings[$numberKey] ?? '')));
            }
        }

        return $settings;
    }

    /**
     * Cross-field validator attached to provisioning_settings.port_count: rejects a role
     * port number higher than the total port count, and rejects two roles sharing a port.
     * No-ops in advanced mode (raw interface-name strings aren't port-count-bound) or when
     * port_count itself hasn't been submitted yet.
     *
     * Public so a scoped single-section editor (e.g. App\Livewire\Admin\RouterNetworkSettingsCard,
     * which only edits one network's extra-ports field at a time) can run the exact same
     * conflict check the full wizard does -- built against a copy of the router's full
     * existing provisioning_settings with just that one field overridden, rather than
     * re-implementing a second, narrower conflict check that could drift from this one.
     */
    public function portConflictRule(array $provisioningSettings): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($provisioningSettings): void {
            // Confirmed live 2026-10-15: advanced mode used to skip conflict
            // detection entirely (the number-based check below genuinely
            // can't run without port numbers), silently allowing the exact
            // same physical interface to be typed into two different role
            // fields -- a real router had "ether3" saved as both the trunk
            // port and an extra management port, only discovered after a
            // live RouterOS push rejected the resulting bridge-VLAN line
            // ("interface cannot be in tagged and untagged at the same
            // time"). This runs the identical conflictingRoles() check
            // against the raw interface-NAME fields instead of port numbers
            // -- still skipped only when there's nothing to compare, not
            // whenever advanced mode is simply on.
            if ($provisioningSettings['ports_advanced_mode'] ?? false) {
                $this->advancedModePortConflictCheck($provisioningSettings, $fail);

                return;
            }

            if (blank($value)) {
                return;
            }

            $portCount = (int) $value;

            $roles = [
                'WAN 1' => $provisioningSettings['wan1_port_number'] ?? null,
                'WAN 2' => ($provisioningSettings['enable_second_wan'] ?? false) ? ($provisioningSettings['wan2_port_number'] ?? null) : null,
                'Trunk port' => ($provisioningSettings['skip_vlan_trunk'] ?? false) ? null : ($provisioningSettings['trunk_port_number'] ?? null),
                'Pi port' => ($provisioningSettings['skip_wired_mgmt_port'] ?? false) ? null : ($provisioningSettings['pi_port_number'] ?? null),
            ];

            // Every individual number in each "extra ports" list gets its own labeled
            // entry, so conflictingRoles() (unchanged, already handles arbitrary-length
            // maps) catches both cross-role collisions AND duplicate numbers typed into
            // the same list (e.g. "5,5") for free -- it flags any two entries sharing a
            // port number regardless of label.
            foreach ([
                'Extra management port' => $provisioningSettings['extra_mgmt_port_numbers'] ?? null,
                'Extra trunk port' => ($provisioningSettings['skip_vlan_trunk'] ?? false) ? null : ($provisioningSettings['extra_trunk_port_numbers'] ?? null),
                'Extra hotspot port' => $provisioningSettings['extra_hotspot_port_numbers'] ?? null,
                'Extra staff port' => ($provisioningSettings['enable_staff'] ?? false) ? ($provisioningSettings['extra_staff_port_numbers'] ?? null) : null,
                'Extra POS port' => ($provisioningSettings['enable_pos'] ?? false) ? ($provisioningSettings['extra_pos_port_numbers'] ?? null) : null,
                'Extra PPPoE port' => ($provisioningSettings['enable_pppoe'] ?? false) ? ($provisioningSettings['extra_pppoe_port_numbers'] ?? null) : null,
                'Extra LAN port' => ($provisioningSettings['enable_lan'] ?? false) ? ($provisioningSettings['extra_lan_port_numbers'] ?? null) : null,
            ] as $roleLabel => $csv) {
                $numbers = array_values(array_filter(array_map('trim', explode(',', (string) $csv)), fn (string $piece): bool => $piece !== ''));

                foreach ($numbers as $i => $portNumber) {
                    $roles["{$roleLabel} (#".($i + 1).')'] = (int) $portNumber;
                }
            }

            foreach ($roles as $role => $portNumber) {
                if ($portNumber !== null && (int) $portNumber > $portCount) {
                    $fail("{$role} is set to port {$portNumber}, which is higher than the total Ethernet port count ({$portCount}).");

                    return;
                }
            }

            $conflicts = RouterPortLayout::conflictingRoles($roles);

            if ($conflicts !== []) {
                $fail(implode(' ', $conflicts));
            }
        };
    }

    /**
     * Advanced mode's own conflict check -- mirrors portConflictRule()'s
     * number-based logic exactly, except keyed on raw interface-NAME
     * strings (RouterPortLayout::conflictingRoles() is generic over its
     * map's values, so the identical duplicate-detection logic works
     * unchanged for either). No port-count bound check here -- advanced
     * mode's interfaces aren't necessarily "etherN" at all (e.g.
     * "sfp-sfpplus1"), so there's no number to bound-check against.
     */
    private function advancedModePortConflictCheck(array $provisioningSettings, Closure $fail): void
    {
        $roles = [
            'WAN 1' => $provisioningSettings['wan1'] ?? null,
            'WAN 2' => ($provisioningSettings['enable_second_wan'] ?? false) ? ($provisioningSettings['wan2'] ?? null) : null,
            'Trunk port' => ($provisioningSettings['skip_vlan_trunk'] ?? false) ? null : ($provisioningSettings['trunk_port'] ?? null),
            'Pi port' => ($provisioningSettings['skip_wired_mgmt_port'] ?? false) ? null : ($provisioningSettings['pi_port'] ?? null),
        ];

        foreach ([
            'Extra management port' => $provisioningSettings['extra_mgmt_ports'] ?? null,
            'Extra trunk port' => ($provisioningSettings['skip_vlan_trunk'] ?? false) ? null : ($provisioningSettings['extra_trunk_ports'] ?? null),
            'Extra hotspot port' => $provisioningSettings['extra_hotspot_ports'] ?? null,
            'Extra staff port' => ($provisioningSettings['enable_staff'] ?? false) ? ($provisioningSettings['extra_staff_ports'] ?? null) : null,
            'Extra POS port' => ($provisioningSettings['enable_pos'] ?? false) ? ($provisioningSettings['extra_pos_ports'] ?? null) : null,
            'Extra PPPoE port' => ($provisioningSettings['enable_pppoe'] ?? false) ? ($provisioningSettings['extra_pppoe_ports'] ?? null) : null,
            'Extra LAN port' => ($provisioningSettings['enable_lan'] ?? false) ? ($provisioningSettings['extra_lan_ports'] ?? null) : null,
        ] as $roleLabel => $csv) {
            $names = array_values(array_filter(array_map('trim', explode(',', (string) $csv)), fn (string $piece): bool => $piece !== ''));

            foreach ($names as $i => $name) {
                $roles["{$roleLabel} (#".($i + 1).')'] = $name;
            }
        }

        // A role simply left blank (e.g. no second WAN, no extra ports) must
        // never collide with another blank role -- filter these out first,
        // since conflictingRoles() only skips a literal null, not an empty
        // string, and every ?? null fallback above still leaves a blank
        // string in place for a key that exists but was submitted empty.
        $roles = array_filter($roles, fn (?string $name): bool => filled($name));

        $conflicts = RouterPortLayout::conflictingRoles($roles);

        if ($conflicts !== []) {
            $fail(implode(' ', $conflicts));
        }
    }

    /**
     * Cross-field, cross-router validator attached to provisioning_settings.route_lan_through_tunnel.
     * Every router's mgmt/staff network defaults to the exact same literal subnet regardless of
     * profile (see defaultProvisioningSettings() below) and nothing else in this class enforces
     * subnet uniqueness -- but WireGuard's AllowedIPs must be unique/non-overlapping per peer on
     * a given interface, so routing two routers' overlapping subnets through the same Pi WireGuard
     * interface would break cryptokey routing the moment a second router opts in. Only checked
     * when the toggle is actually true -- a router that doesn't route its LAN through the tunnel
     * can safely share a subnet with another router that also doesn't.
     */
    private function lanRoutingOverlapRule(?Router $router, array $provisioningSettings): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($router, $provisioningSettings): void {
            if (! $value) {
                return;
            }

            $mgmtNetwork = (string) ($provisioningSettings['mgmt_network'] ?? '');
            $staffNetwork = (string) ($provisioningSettings['staff_network'] ?? '');

            foreach (['Management' => $mgmtNetwork, 'Staff' => $staffNetwork] as $label => $network) {
                if ($network === '') {
                    continue;
                }

                if (CidrOverlap::overlaps($network, '10.8.0.0/24')) {
                    $fail("The {$label} network ({$network}) overlaps the WireGuard tunnel's own 10.8.0.0/24 range and can't be routed through it.");

                    return;
                }
            }

            $otherRouters = Router::query()
                ->when($router, fn ($query) => $query->whereKeyNot($router->id))
                ->get(['id', 'name', 'provisioning_settings']);

            foreach ($otherRouters as $other) {
                if (! (bool) data_get($other->provisioning_settings, 'route_lan_through_tunnel')) {
                    continue;
                }

                foreach (['Management' => $mgmtNetwork, 'Staff' => $staffNetwork] as $label => $network) {
                    if ($network === '') {
                        continue;
                    }

                    foreach (['Management' => 'mgmt_network', 'Staff' => 'staff_network'] as $otherLabel => $otherKey) {
                        $otherNetwork = (string) data_get($other->provisioning_settings, $otherKey, '');

                        if ($otherNetwork !== '' && CidrOverlap::overlaps($network, $otherNetwork)) {
                            $fail("This router's {$label} network ({$network}) overlaps \"{$other->name}\"'s {$otherLabel} network ({$otherNetwork}) -- both can't be routed through the same WireGuard tunnel. Change one of the subnets before enabling this for both.");

                            return;
                        }
                    }
                }
            }
        };
    }
}
