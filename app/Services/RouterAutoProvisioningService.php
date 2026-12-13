<?php

namespace App\Services;

use App\Models\Router;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Cache;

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
     * 2026-12-13: Schedule::command(...)->withoutOverlapping() only guards
     * the SCHEDULER's own cron-triggered invocations against each other --
     * it's enforced by Event::run() inside schedule:run, never by this
     * command's own handle() logic. A manual `php artisan
     * hotspot:auto-provision-routers` run from the console has zero
     * awareness of that mutex and can execute fully concurrently with the
     * scheduler's own per-minute tick -- confirmed live 2026-12-13: a
     * router reset ~3 minutes earlier had 8 duplicate copies of Fresh
     * Infrastructure Script's firewall-rule block (those lines are
     * deliberately unguarded, since RouterOS doesn't enforce uniqueness on
     * rule content -- which is exactly why this failed silently as
     * duplication rather than a trap). Both the scheduler's tick and the
     * manual run read fresh_infrastructure_pushed_at as null at nearly the
     * same instant and both proceeded -- a plain check-then-act race the
     * guard column alone can't close, regardless of how many invocation
     * paths exist. A per-router Cache::lock() closes it for every path at
     * once: non-blocking (block(0)) since a router another process is
     * already working is correctly left for the very next cycle, not
     * queued here: Schedule::command() already runs this every minute, so
     * there's no reason to make one invocation wait on another when the
     * next tick arrives shortly anyway.
     */
    private function provisionRouter(Router $router, array &$result): void
    {
        $lock = Cache::lock("router-auto-provision:{$router->id}", seconds: 300);

        if (! $lock->get()) {
            // Another invocation (the scheduler's own tick, a concurrent
            // manual run, anything) is already working this exact router --
            // leave it alone this cycle rather than racing it.
            $result['pending'][] = $router->name;

            return;
        }

        try {
            // Re-read fresh from the database now that the lock is held --
            // the copy pendingRouters() loaded moments ago could already be
            // stale if another process just finished (and released the
            // lock) in between.
            $router->refresh();

            if ($router->auto_provisioned_at !== null) {
                $result['provisioned'][] = $router->name;

                return;
            }

            $this->provisionRouterLocked($router, $result);
        } finally {
            $lock->release();
        }
    }

    /**
     * @param  array{provisioned: list<string>, pending: list<string>, errors: list<string>}  $result
     */
    private function provisionRouterLocked(Router $router, array &$result): void
    {
        $freshInfraResult = $this->pushFreshInfrastructureScriptIfNeeded($router);

        // Reported unconditionally, not just when the five steps below don't
        // all succeed -- a Fresh Infra failure alongside five otherwise-
        // successful steps still marks the router "provisioned" (those five
        // genuinely did succeed), but that failure must never be silently
        // swallowed just because the overall router ends up looking fine.
        foreach ($freshInfraResult['steps'] as $step) {
            if (! $step['success'] && $step['error'] !== null) {
                $result['errors'][] = "{$router->name}: {$step['label']} - {$step['error']}";
            }
        }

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
     * from the phone (WAN/tunnel/firewall only). Fresh Infrastructure Script
     * (bridge/VLAN/firewall base, the hotspot/POS/staff/LAN VLAN wiring, the
     * wireless radio/SSID, the defconf-removal/MGMT-ACCESS lockdown) was
     * never pushed automatically before this, so a zero-touch router would
     * come fully online at the tunnel/RADIUS/hotspot-profile level (those
     * self-heal via the idempotent provision*() calls above, which each
     * create their own piece of VLAN/address/pool/DHCP infrastructure
     * independently) but the actual bridge port VLAN tagging and firewall
     * rules this app's own script creates would never exist -- nothing
     * physically reaches the VLANs those other steps set up.
     *
     * Originally gated on enable_builtin_wifi (reasoning only about the
     * wireless radio never turning on) -- widened 2026-12-11, the same day
     * a live test confirmed Fresh Infrastructure Script is now genuinely
     * idempotent end-to-end (every guardedAdd()/guardedBridgePortAdd() fix
     * added this same session), once it became clear the OLD gate meant a
     * wired-only zero-touch router (no built-in Wi-Fi at all) never got its
     * bridge/VLAN/firewall infrastructure pushed automatically either --
     * the wifi radio was never the only thing this unlocks.
     *
     * Only ever attempted while fresh_infrastructure_pushed_at is still
     * null, and only marked as pushed ON SUCCESS -- a transient failure (the
     * router briefly unreachable, etc.) is retried on the very next
     * scheduled cycle rather than silently never trying again, the same
     * retry-until-success shape every other step in provisionRouter() above
     * already has. Deliberately independent of auto_provisioned_at/
     * pendingRouters()'s own gating: this runs for any router with API
     * credentials, regardless of whether the OTHER five steps have ever
     * succeeded, since they depend on the infrastructure this establishes.
     * Safe for every already-auto-provisioned production router (RB5009
     * included): pendingRouters() only returns routers whose
     * auto_provisioned_at is still null, so a router that's already been
     * successfully auto-provisioned once never reaches provisionRouter() --
     * and therefore never reaches this method -- again, regardless of what
     * fresh_infrastructure_pushed_at holds for it.
     */
    private function pushFreshInfrastructureScriptIfNeeded(Router $router): array
    {
        if ($router->fresh_infrastructure_pushed_at !== null) {
            return ['success' => true, 'steps' => []];
        }

        $script = $this->provisioning->generateFreshInfrastructureScript($router);
        $result = $this->routerOs->pushFreshInfrastructureScript($router, $script);

        if ($result['success']) {
            $router->forceFill(['fresh_infrastructure_pushed_at' => now()])->save();
        }

        return $result;
    }
}
