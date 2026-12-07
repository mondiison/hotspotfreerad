<?php

namespace App\Services;

use App\Models\Router;
use Illuminate\Database\Eloquent\Collection;

/**
 * Closes the gap between "paste the bootstrap script" and "push the rest of
 * the config" without an admin having to come back and click a button.
 * `provisionHotspot()`/`provisionPppoe()` are already fully idempotent
 * (syncRadiusClients()/syncWalledGarden()/syncZeroTierNetworkMembership()/
 * syncApiServiceRestriction() all list-then-diff before writing anything),
 * so simply re-attempting them on a schedule until they succeed is safe --
 * no separate reachability probe is needed first, since those methods
 * already fail fast and cleanly against an unreachable router.
 *
 * Mirrors WireGuardPeerSyncService/ZeroTierMembershipSyncService/
 * WireGuardRouteSyncService's exact shape: a reconcile() method gated by
 * its own config flag, safe to run on a schedule, safe to call with no
 * effect when disabled.
 */
class RouterAutoProvisioningService
{
    public function __construct(
        private readonly RouterOsConnectionService $routerOs,
        private readonly MikroTikProvisioningService $provisioning,
    ) {}

    /**
     * @return array{enabled: bool, provisioned: list<string>, pending: list<string>, errors: list<string>}
     */
    public function reconcile(bool $dryRun = false): array
    {
        $enabled = (bool) config('services.mikrotik.auto_provision_routers', false);

        $result = ['enabled' => $enabled, 'provisioned' => [], 'pending' => [], 'errors' => []];

        if (! $enabled) {
            return $result;
        }

        foreach ($this->pendingRouters() as $router) {
            if ($dryRun) {
                $this->previewRouter($router, $result);

                continue;
            }

            $this->provisionRouter($router, $result);
        }

        return $result;
    }

    /**
     * @return Collection<int, Router>
     */
    private function pendingRouters(): Collection
    {
        return Router::query()
            ->whereNotNull('api_username')
            ->whereNull('auto_provisioned_at')
            ->get();
    }

    /**
     * @param  array{provisioned: list<string>, pending: list<string>}  $result
     */
    private function previewRouter(Router $router, array &$result): void
    {
        $test = $this->routerOs->testConnection($router);

        if ($test['success']) {
            $result['provisioned'][] = $router->name;
        } else {
            $result['pending'][] = $router->name;
        }
    }

    /**
     * @param  array{provisioned: list<string>, pending: list<string>, errors: list<string>}  $result
     */
    private function provisionRouter(Router $router, array &$result): void
    {
        $needsPppoe = (bool) data_get($router->provisioning_settings, 'enable_pppoe');

        $hotspotResult = $this->routerOs->provisionHotspot($router);
        $pppoeResult = $needsPppoe ? $this->routerOs->provisionPppoe($router) : ['success' => true, 'steps' => []];
        // provisionPos() already no-ops internally for a router with POS disabled
        // (defaulting enable_pos to true the same way MikroTikProvisioningService's
        // script generator does), so it's always called here rather than
        // duplicating that same default-true logic in a second place.
        $posResult = $this->routerOs->provisionPos($router);
        // provisionStaffWifi() maintains Staff's MAC-auth hotspot regardless of
        // enable_builtin_wifi (works with or without wireless, matching POS) and
        // Management's unconditionally (its VLAN is core/always present) -- only
        // the wifi access-list sync step within it needs a built-in radio.
        // Always calling it here is what actually closes the "trusted-device
        // enforcement isn't pushed to the router automatically" gap
        // docs/staff-wifi-access.md used to flag, the same 5-minute-cycle
        // mechanism that already keeps WireGuard peers/ZeroTier membership/POS
        // MAC-auth in sync without a manual click.
        $staffWifiResult = $this->routerOs->provisionStaffWifi($router);
        // provisionLan() already no-ops internally for a router with the pure
        // LAN port disabled (enable_lan defaults to false), the same
        // "already no-ops, don't duplicate the check here" pattern
        // provisionPos() established above.
        $lanResult = $this->routerOs->provisionLan($router);

        if ($hotspotResult['success'] && $pppoeResult['success'] && $posResult['success'] && $staffWifiResult['success'] && $lanResult['success']) {
            $router->forceFill(['auto_provisioned_at' => now()])->save();
            $result['provisioned'][] = $router->name;

            $this->pushFreshInfrastructureIfBuiltinWifiNeeded($router);

            return;
        }

        $result['pending'][] = $router->name;

        // A router that's simply not reachable yet reports every step failing
        // with the same connection error, repeated on every 5-minute retry
        // until it comes online -- noisy but harmless and already an accepted
        // tradeoff elsewhere in this app (see provisionHotspot()/provisionPppoe()'s
        // own docblock). No attempt is made here to distinguish "still offline"
        // from "reachable but a step genuinely failed" by inspecting error text --
        // that kind of string-matching has been a real source of bugs in this
        // codebase before, so every failed step is just reported plainly.
        foreach (array_merge($hotspotResult['steps'], $pppoeResult['steps'], $posResult['steps'], $staffWifiResult['steps'], $lanResult['steps']) as $step) {
            if (! $step['success'] && $step['error'] !== null) {
                $result['errors'][] = "{$router->name}: {$step['label']} - {$step['error']}";
            }
        }
    }

    /**
     * 2026-12-08: closes a real gap in the zero-touch onboarding flow --
     * RouterProvisioningController only ever pushes generateBootstrapScript()
     * from the phone (WAN/tunnel/firewall only); the actual wireless radio/
     * SSID only exists in generateFreshInfrastructureScript(), which was
     * never pushed automatically before this. Without it, a zero-touch
     * router with built-in Wi-Fi enabled would come fully online (tunnel/
     * RADIUS/hotspot profile all self-heal via the idempotent provision*()
     * calls above) but the Wi-Fi radio itself would never actually turn on.
     *
     * Fresh Infrastructure Script is explicitly NOT idempotent (documented
     * elsewhere in this codebase), so this only ever runs once per router --
     * gated on fresh_infrastructure_pushed_at being null, and this method is
     * only ever reached the one time a router's auto_provisioned_at just
     * got set for the first time (pendingRouters()'s own whereNull() query
     * means provisionRouter() is never called again for an already-
     * provisioned router). A failed push here needs a human to paste the
     * script by hand afterward -- same fallback this whole feature already
     * has for every other provisioning step.
     */
    private function pushFreshInfrastructureIfBuiltinWifiNeeded(Router $router): void
    {
        if ($router->fresh_infrastructure_pushed_at !== null) {
            return;
        }

        if (! (bool) data_get($router->provisioning_settings, 'enable_builtin_wifi')) {
            return;
        }

        $script = $this->provisioning->generateFreshInfrastructureScript($router);
        $this->routerOs->pushFreshInfrastructureScript($router, $script);

        $router->forceFill(['fresh_infrastructure_pushed_at' => now()])->save();
    }
}
