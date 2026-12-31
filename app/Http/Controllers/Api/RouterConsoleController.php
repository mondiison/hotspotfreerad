<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\RouterResource;
use App\Models\Router;
use App\Services\RemoteSshForwardService;
use App\Services\RouterOsConnectionService;
use App\Services\SecurityActivityService;
use App\Support\AudienceMessage;
use App\Support\BillingPlanLimits;
use App\Support\RadiusAccountingStats;
use App\Support\RouterAvailabilityHistory;
use App\Support\RouterMetricHistory;
use App\Support\RouterNetworkClients;
use App\Support\RouterNetworkDocumentation;
use App\Support\TenantAccess;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * The phone-facing "remote access" feature (2026-11-18) -- NOT a console
 * proxy. Winbox/SSH/WebFig all need a direct network path to the router's
 * management IP, which only the backend has today (via the WireGuard/
 * ZeroTier tunnel) -- a phone would need a VPN client embedded in the app
 * to get that same reach, which this doesn't attempt. Instead, this hands
 * tenant_admin the router's tunnel IP + a dedicated, read-only RouterOS
 * login (see Router::VIEWER_USERNAME / MikroTikProvisioningService::
 * viewerGroupPolicy()) so they can open their own Winbox/SSH/WebFig
 * client from any device that already has reachability (their laptop over
 * its own WireGuard peer, or being physically on-site) -- the admin's own
 * device needs real network access to that IP either way; this endpoint
 * only ever supplies the credentials, never a connection.
 *
 * That viewer account is deliberately read-only -- RouterOS user-group
 * policy has no "write, but only to this one menu" concept, so `write` is
 * all-or-nothing, and denying it entirely is the only way to guarantee
 * "no breaking changes" at the RouterOS level itself. The one genuinely
 * safe, catalogued exception (changing the hotspot SSID) is deliberately
 * NOT done through that account -- updateSsid() below pushes it over the
 * existing, already-restricted mmsradius-api connection server-side,
 * scoped to one property on one object by this app's own code.
 *
 * Deliberately never added to StaffPermissions::ROUTE_PERMISSIONS, the
 * same precedent RouterProvisioningController's own routes already set --
 * tenant_admin/super_admin only.
 */
class RouterConsoleController extends Controller
{
    /**
     * 2026-12-11: RouterResource has carried last_seen_at/detected_status
     * since it was first written for exactly this screen (see its own
     * docblock), but this method never actually populated them -- the
     * mobile router list's UI code (status line, online/offline icon,
     * "last seen Xm ago") was built and shipped already expecting this
     * data, silently rendering nulls the whole time. refreshRouterHealth()
     * is the same call every other caller of this shared resource already
     * makes first (the web dashboard, RoutersIndex, etc.).
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        $routers = TenantAccess::scopeRouters(Router::query(), $request->user())
            ->with('shop')
            ->orderBy('name')
            ->get();

        app(RadiusAccountingStats::class)->refreshRouterHealth($routers);

        return RouterResource::collection($routers);
    }

    /**
     * "if a router is clicked, the first tab should [be] details of the
     * router, resources, uptime ... heart beat graphics, model, version
     * etc." (2026-12-11) -- the Overview tab's one data source. Mirrors
     * RouterInsight::refreshLive() on web exactly: a live
     * systemResource() call (cpu/ram/disk/uptime/board_name/version),
     * with the same opportunistic detected_board_name persistence (so a
     * phone that happens to reach a router before the web Insight tab
     * ever did still gets the model recorded), plus the cheap, DB-only
     * heartbeat/last-seen read every other router-list caller already
     * makes. A router that's genuinely unreachable still returns 200 --
     * the heartbeat/shop/model fields are always real, only `resource`
     * is null with `resource_error` explaining why, the same "don't fail
     * the whole screen over one unreachable live call" shape
     * RouterInsight's own error state already uses.
     *
     * Confirmed live 2026-12-12, a real "Overview tab just spins forever"
     * report: refreshRouterHealth() below sets detected_status/
     * heartbeat_latency_ms via setAttribute() -- deliberately transient,
     * never persisted, since neither is a real `routers` column (see that
     * method's own docblock). Calling forceFill(...)->save() for
     * detected_board_name on the SAME $router instance AFTER that ran
     * flushed those transient attributes too -- Eloquent's save() persists
     * every currently-dirty attribute, not just the ones in its own
     * forceFill() call -- producing a genuine
     * "Unknown column 'detected_status'" SQL error that the mobile app
     * correctly displayed as a request failure, just one that looked like
     * an endless spinner because the error only surfaced after the live
     * RouterOS round trip completed. refreshRouterHealth() now runs LAST,
     * after the one save() this method itself performs, so nothing ever
     * calls save() on this instance again afterward.
     */
    public function overview(Request $request, Router $router, RouterOsConnectionService $routerOs, RadiusAccountingStats $radiusStats): JsonResponse
    {
        TenantAccess::assertRouter($router, $request->user());

        $resource = $routerOs->systemResource($router);

        if ($resource['success'] && filled($resource['board_name'] ?? null) && $resource['board_name'] !== $router->detected_board_name) {
            $router->forceFill(['detected_board_name' => $resource['board_name']])->save();
        }

        $radiusStats->refreshRouterHealth(new Collection([$router]));

        return response()->json([
            'is_online' => (bool) $router->is_online,
            'detected_status' => $router->detected_status,
            'last_seen_at' => $router->last_seen_at?->toIso8601String(),
            'shop_name' => $router->shop?->name,
            'tunnel_mode' => $router->tunnel_mode,
            'board_name' => $router->detected_board_name,
            'resource' => $resource['success'] ? [
                'cpu_percent' => $resource['cpu_percent'],
                'ram_used_bytes' => $resource['ram_used_bytes'],
                'ram_total_bytes' => $resource['ram_total_bytes'],
                'disk_used_bytes' => $resource['disk_used_bytes'],
                'disk_total_bytes' => $resource['disk_total_bytes'],
                'uptime_seconds' => $resource['uptime_seconds'],
                'version' => $resource['version'],
            ] : null,
            'resource_error' => $resource['success'] ? null : AudienceMessage::for($request->user(), $resource['error'] ?? 'Could not reach this router.', 'Could not reach this router right now. Check that it is powered on and connected to the internet.'),
        ]);
    }

    /**
     * "where would be the best to add timeline outage graph" (2026-12-12) --
     * mirrors Livewire\Admin\RouterAvailability on web exactly, same
     * range values ('today'/'7d'/'30d', default '7d') and the same
     * RouterAvailabilityHistory::summary() this reuses rather than
     * re-deriving online/offline windows a second way. Operator-only (no
     * Client API equivalent), gated the same as overview() above --
     * RouterDetailScreen never builds this tab at all for a Client viewer,
     * per direct confirmation ("No clients don't need to see this").
     */
    /**
     * Turn hotspot sharing prevention on or off (2026-12-18, Phase 5):
     * saves the router setting, then applies it live over the existing API
     * connection. A router that's offline still keeps the saved setting,
     * which the next provisioning run applies.
     */
    public function updateAntiTethering(Request $request, Router $router, RouterOsConnectionService $routerOs): JsonResponse
    {
        TenantAccess::assertRouter($router, $request->user());
        $enabled = (bool) $request->validate(['enabled' => ['required', 'boolean']])['enabled'];

        if ($enabled) {
            BillingPlanLimits::assertCanEnableFeature($request->user(), 'anti_tethering', 'hotspot sharing prevention');
        }

        $router->forceFill([
            'provisioning_settings' => array_merge((array) $router->provisioning_settings, ['prevent_tethering' => $enabled]),
        ])->save();

        $result = $routerOs->syncAntiTethering($router);
        $error = collect($result['steps'])->firstWhere('success', false)['error'] ?? null;

        return response()->json([
            'enabled' => $enabled,
            'applied' => $result['success'],
            'message' => $result['success']
                ? ($enabled ? 'Sharing prevention is on.' : 'Sharing prevention is off.')
                : 'Saved. The router couldn\'t be reached just now, so it will be applied on the next sync.',
            'error' => AudienceMessage::for($request->user(), $error, 'The router could not be reached.'),
        ]);
    }

    /**
     * CPU/RAM/disk history for the Overview tab's graph (2026-12-18, Phase
     * 1), from the per-minute router_metric_samples -- no live RouterOS
     * call. Same tolerant range handling as availability() below.
     */
    public function metrics(Request $request, Router $router, RouterMetricHistory $history): JsonResponse
    {
        TenantAccess::assertRouter($router, $request->user());

        $range = in_array($request->query('range'), ['1h', '24h', '7d'], true)
            ? $request->query('range')
            : '1h';

        $to = now();
        $from = match ($range) {
            '24h' => now()->subDay(),
            '7d' => now()->subDays(6)->startOfDay(),
            default => now()->subHour(),
        };

        return response()->json([
            'range' => $range,
            'series' => $history->series($router, Carbon::instance($from), Carbon::instance($to)),
        ]);
    }

    public function availability(Request $request, Router $router, RouterAvailabilityHistory $history): JsonResponse
    {
        TenantAccess::assertRouter($router, $request->user());

        // Tolerant, not a validation error, matching RouterAvailability's
        // own web-side setRange() -- an unrecognized value just falls back
        // to '7d' rather than rejecting the request.
        $range = in_array($request->query('range'), ['today', '7d', '30d'], true)
            ? $request->query('range')
            : '7d';

        $to = now();
        $from = match ($range) {
            'today' => now()->startOfDay(),
            '30d' => now()->subDays(29)->startOfDay(),
            default => now()->subDays(6)->startOfDay(),
        };

        $summary = $history->summary($router, Carbon::instance($from), Carbon::instance($to));

        return response()->json([
            'range' => $range,
            'range_start' => $summary['range_start']->toIso8601String(),
            'range_end' => $summary['range_end']->toIso8601String(),
            'uptime_percent' => $summary['uptime_percent'],
            'uptime_seconds' => $summary['uptime_seconds'],
            'downtime_seconds' => $summary['downtime_seconds'],
            'has_samples' => $summary['has_samples'],
            'segments' => array_map(fn (array $segment): array => [
                'status' => $segment['status'],
                'start' => $segment['start']->toIso8601String(),
                'end' => $segment['end']->toIso8601String(),
                'duration_seconds' => $segment['duration_seconds'],
            ], $summary['segments']),
            'downtime_incidents' => array_map(fn (array $segment): array => [
                'status' => $segment['status'],
                'start' => $segment['start']->toIso8601String(),
                'end' => $segment['end']->toIso8601String(),
                'duration_seconds' => $segment['duration_seconds'],
            ], $summary['downtime_incidents']),
        ]);
    }

    /**
     * Returns the router's tunnel IP(s) plus the viewer account's
     * username/password and the fixed Winbox/SSH ports -- generating the
     * viewer credentials on first request for a router created before
     * this feature existed (Router::ensureViewerCredentials()). This is
     * one of the few places in the whole system that returns a raw
     * RouterOS password over the network, hence the audit log entry --
     * every reveal is logged, not just the first.
     *
     * super_admin-only as of 2026-12-11, direct request ("no router
     * details expose to clients or tenants"): this used to also reach
     * tenant_admin -- see the mobile app's own `canManageRemoteAccess`
     * flag, now narrowed to just gating whether the Routers tab exists at
     * all, not whether this specific call succeeds. Client never had this
     * endpoint gated here in the first place -- its own sibling,
     * Api\Client\RouterController, had the identical method removed
     * entirely instead (see that class's own docblock for why a plain
     * gate wasn't the right fix there).
     */
    /**
     * Network documentation (ports, VLANs, Wi-Fi). Super admin only, like
     * the web router page.
     */
    public function networkDoc(Request $request, Router $router): JsonResponse
    {
        abort_unless($request->user()->isSuperAdmin(), 403);
        TenantAccess::assertRouter($router, $request->user());

        return response()->json(['data' => RouterNetworkDocumentation::build($router)]);
    }

    /**
     * Compare the documentation with the router's live config. An
     * unreachable router is a normal 200 with success=false.
     */
    public function networkDocLiveCheck(Request $request, Router $router): JsonResponse
    {
        abort_unless($request->user()->isSuperAdmin(), 403);
        TenantAccess::assertRouter($router, $request->user());

        return response()->json([
            'data' => RouterNetworkDocumentation::liveCheck($router, RouterNetworkDocumentation::build($router)),
        ]);
    }

    public function networkDocPdf(Request $request, Router $router): Response
    {
        abort_unless($request->user()->isSuperAdmin(), 403);
        TenantAccess::assertRouter($router, $request->user());

        $doc = RouterNetworkDocumentation::build($router);
        $liveCheck = $request->boolean('live') ? RouterNetworkDocumentation::liveCheck($router, $doc) : null;

        return Pdf::loadView('admin.routers.network-doc-pdf', ['doc' => $doc, 'liveCheck' => $liveCheck])
            ->setPaper('a4', 'portrait')
            ->download('network-doc-'.Str::slug($router->name).'.pdf');
    }

    public function credentials(Request $request, Router $router, RemoteSshForwardService $sshForwards): JsonResponse
    {
        $user = $request->user();
        abort_unless($user->isSuperAdmin(), 403);
        TenantAccess::assertRouter($router, $user);

        $router->ensureViewerCredentials();
        $router->ensureRemoteSshPort();

        app(SecurityActivityService::class)->log(
            $user,
            'router_remote_credentials_viewed',
            'Router remote-access (Winbox/SSH/WebFig) credentials viewed from the mobile app.',
            ['router_id' => $router->id, 'router_name' => $router->name],
            $request
        );

        return response()->json([
            'wireguard_ip' => $router->wireguard_internal_ip,
            'zerotier_ip' => $router->zerotier_ip,
            'winbox_port' => Router::VIEWER_WINBOX_PORT,
            'ssh_port' => Router::VIEWER_SSH_PORT,
            // Direct live report, 2026-12: wireguard_ip/zerotier_ip above are
            // internal-only, unreachable from a phone off that tunnel. Null
            // unless WIREGUARD_MANAGE_SSH_FORWARDS is actually on and this
            // router has a WireGuard tunnel IP to forward from -- see
            // RemoteSshForwardService::publicAddressFor()'s own docblock.
            'public_ssh' => $sshForwards->publicAddressFor($router),
            'username' => $router->viewer_username,
            'password' => $router->viewer_password,
            'note' => 'This login is read-only and cannot change the router. Your own device also needs network access to one of these IPs (e.g. your own WireGuard connection, or being on-site) -- this screen only supplies the login, not a connection.',
        ]);
    }

    /**
     * "Clients connected to hotspot or management or pppoe" (2026-12-11) --
     * mirrors Api\Client\RouterController::onlineSessions() exactly, just
     * scoped via TenantAccess instead of ClientAccess: cheap, DB-only reads
     * of the existing radacct accounting data and the already-maintained
     * is_online/last_seen_at heartbeat -- no new live RouterOS call, same
     * as every other polling endpoint in this feature.
     */
    /**
     * 2026-12-11, direct request: "connected now" should also be reachable
     * as a tab on a single router's own detail screen, not only the
     * all-routers view reached from the Routers tab's app-bar icon. The
     * optional `router_id` scopes every one of the three calls below
     * (refreshRouterHealth/summary/onlineSessions already take a plain
     * EloquentCollection, so narrowing it to one row before calling them
     * needed no changes to RadiusAccountingStats itself) -- a router_id
     * that isn't actually this tenant's own (TenantAccess::scopeRouters()
     * already filters it out before the `where` below ever runs) just
     * yields an empty result set, not a 403, since this is a read-only
     * stats view reached only by tapping a router the caller can already
     * see in their own already-scoped list.
     */
    public function onlineSessions(Request $request, RadiusAccountingStats $radiusStats): JsonResponse
    {
        $validated = $request->validate([
            'router_id' => ['nullable', 'integer'],
        ]);

        $query = TenantAccess::scopeRouters(Router::query(), $request->user())->with('shop');

        if (filled($validated['router_id'] ?? null)) {
            $query->where('id', $validated['router_id']);
        }

        $routers = $query->get();
        $radiusStats->refreshRouterHealth($routers);

        $summary = $radiusStats->summary($routers);
        $sessions = $radiusStats->onlineSessions($routers, limit: 50);

        return response()->json([
            'online_user_count' => $summary['online_user_count'],
            'active_session_count' => $summary['active_session_count'],
            'sessions' => $sessions->map(fn ($session): array => [
                'username' => $session->username,
                'router_name' => $session->router_name,
                'shop_name' => $session->shop_name,
                'started_at' => $session->acctstarttime,
                'total_bytes' => $session->total_bytes,
            ])->values(),
        ]);
    }

    /**
     * "Under router We should be able to see no of clients connected to
     * management network and hotspot or pppoe/pos/staff base on the
     * tenant plans" (2026-12-12) -- the per-network breakdown this app's
     * single mixed "Connected now" list never had. RouterNetworkClients
     * classifies each currently-open radacct session by cross-referencing
     * its username against whichever management table (TrustedWifiDevice/
     * Subscription/PosDevice/PppoeSubscriber) actually owns that identity;
     * `enabled` reflects both the router's own enable_staff/pos/pppoe
     * toggle AND BillingPlanLimits::planSupportsFeature() for those three,
     * so a tenant whose plan doesn't include (say) PPPoE sees that tile
     * explicitly marked unavailable rather than just a confusing zero.
     */
    public function networkClients(Request $request, Router $router, RouterNetworkClients $networkClients): JsonResponse
    {
        $user = $request->user();
        TenantAccess::assertRouter($router, $user);

        return response()->json(['networks' => $networkClients->summary($router, $user)]);
    }

    /**
     * Drill-down sibling of networkClients() above -- "when the stat is
     * clicked it should also pull list/details of the devices." A network
     * key that isn't currently enabled (plan-gated off, or the router's own
     * toggle is off) still returns an empty list rather than an error --
     * the summary endpoint already told the caller it's unavailable, so
     * this just has nothing to show, the same as a genuinely empty network.
     */
    public function networkClientDevices(Request $request, Router $router, string $network, RouterNetworkClients $networkClients): JsonResponse
    {
        TenantAccess::assertRouter($router, $request->user());

        $validated = validator(['network' => $network], [
            'network' => ['required', 'string', 'in:'.implode(',', array_keys(RouterNetworkClients::NETWORK_LABELS))],
        ])->validate();

        $devices = $networkClients->devices($router, $validated['network']);

        return response()->json([
            'network' => $validated['network'],
            'label' => RouterNetworkClients::NETWORK_LABELS[$validated['network']],
            'devices' => $devices->map(fn (array $device): array => [
                'identifier' => $device['identifier'],
                'name' => $device['name'],
                'owner_name' => $device['owner_name'],
                'connected_since' => $device['connected_since'],
                'total_bytes' => $device['total_bytes'],
            ])->values(),
        ]);
    }

    /**
     * Devices plugged into a POS/Staff/Management network that aren't
     * registered yet, read live from the router's DHCP leases, so the
     * operator can register one straight from the list instead of typing
     * its MAC. An unreachable router returns 200 with `error` set -- an
     * expected, routine outcome, like overview()'s resource_error.
     */
    public function unregisteredDevices(Request $request, Router $router, string $network, RouterOsConnectionService $routerOs, RouterNetworkClients $networkClients): JsonResponse
    {
        TenantAccess::assertRouter($router, $request->user());

        $validated = validator(['network' => $network], [
            'network' => ['required', 'string', 'in:'.implode(',', RouterNetworkClients::REGISTRABLE_NETWORKS)],
        ])->validate();

        $result = $routerOs->dhcpLeases($router, 'dhcp-'.$validated['network']);

        if (! $result['success']) {
            return response()->json([
                'devices' => [],
                'error' => 'Could not read this router\'s connected devices right now. Check that it is online and try again.',
            ]);
        }

        return response()->json([
            'shop_id' => $router->shop_id,
            'devices' => collect($networkClients->unregisteredLeases($router, $validated['network'], $result['leases']))
                ->map(fn (array $lease) => [
                    'mac_address' => $lease['mac_address'],
                    'ip_address' => $lease['ip_address'],
                    'hostname' => $lease['hostname'],
                    'status' => $lease['status'],
                ])->values(),
            'error' => null,
        ]);
    }

    public function updateSsid(Request $request, Router $router, RouterOsConnectionService $routerOs): JsonResponse
    {
        $user = $request->user();
        TenantAccess::assertRouter($router, $user);

        $validated = $request->validate([
            'ssid' => ['required', 'string', 'max:32'],
        ]);

        // Mirrors the web admin's RouterNetworkSettingsCard/web Client
        // router page, both of which already hide this field when the
        // router has no built-in Wi-Fi radio enabled -- this is the same
        // check enforced server-side, since applySsid() would otherwise
        // just fail with a confusing raw RouterOS "object not found"
        // error for a router that was never going to have this object at
        // all (see RouterOsConnectionService::applySsid()'s own docblock).
        if (! ($router->provisioning_settings['enable_builtin_wifi'] ?? false)) {
            return response()->json([
                'success' => false,
                'error' => 'This router has no built-in Wi-Fi enabled, so there is no SSID to change.',
            ]);
        }

        return response()->json($this->plainForNonAdmins($request, $routerOs->applySsid($router, $validated['ssid'])));
    }

    /**
     * Management Wi-Fi sibling of updateSsid() above (2026-12-11) -- same
     * gating (built-in Wi-Fi must be on), plus the management-Wi-Fi-
     * specific toggle, since a router can have built-in Wi-Fi on for the
     * customer hotspot alone with enable_mgmt_wifi off.
     */
    public function updateMgmtSsid(Request $request, Router $router, RouterOsConnectionService $routerOs): JsonResponse
    {
        $user = $request->user();
        TenantAccess::assertRouter($router, $user);

        $validated = $request->validate([
            'ssid' => ['required', 'string', 'max:32'],
        ]);

        if (! $this->mgmtWifiEnabled($router)) {
            return response()->json([
                'success' => false,
                'error' => 'This router has no management Wi-Fi enabled, so there is no SSID to change.',
            ]);
        }

        return response()->json($this->plainForNonAdmins($request, $routerOs->applyMgmtSsid($router, $validated['ssid'])));
    }

    public function updateMgmtWifiPassword(Request $request, Router $router, RouterOsConnectionService $routerOs): JsonResponse
    {
        $user = $request->user();
        TenantAccess::assertRouter($router, $user);

        $validated = $request->validate([
            'password' => ['required', 'string', 'min:8', 'max:63'],
        ]);

        if (! $this->mgmtWifiEnabled($router)) {
            return response()->json([
                'success' => false,
                'error' => 'This router has no management Wi-Fi enabled, so there is no password to change.',
            ]);
        }

        return response()->json($this->plainForNonAdmins($request, $routerOs->applyMgmtWifiPassword($router, $validated['password'])));
    }

    public function updatePosSsid(Request $request, Router $router, RouterOsConnectionService $routerOs): JsonResponse
    {
        TenantAccess::assertRouter($router, $request->user());

        $validated = $request->validate([
            'ssid' => ['required', 'string', 'max:32'],
        ]);

        if (! $this->posWifiEnabled($router)) {
            return response()->json([
                'success' => false,
                'error' => 'This router has no POS Wi-Fi enabled, so there is no SSID to change.',
            ]);
        }

        return response()->json($this->plainForNonAdmins($request, $routerOs->applyPosSsid($router, $validated['ssid'])));
    }

    public function updatePosWifiPassword(Request $request, Router $router, RouterOsConnectionService $routerOs): JsonResponse
    {
        TenantAccess::assertRouter($router, $request->user());

        $validated = $request->validate([
            'password' => ['required', 'string', 'min:8', 'max:63'],
        ]);

        if (! $this->posWifiEnabled($router)) {
            return response()->json([
                'success' => false,
                'error' => 'This router has no POS Wi-Fi enabled, so there is no password to change.',
            ]);
        }

        return response()->json($this->plainForNonAdmins($request, $routerOs->applyPosWifiPassword($router, $validated['password'])));
    }

    private function posWifiEnabled(Router $router): bool
    {
        return ($router->provisioning_settings['enable_builtin_wifi'] ?? false)
            && ($router->provisioning_settings['enable_pos'] ?? false);
    }

    private function mgmtWifiEnabled(Router $router): bool
    {
        return ($router->provisioning_settings['enable_builtin_wifi'] ?? false)
            && ($router->provisioning_settings['enable_mgmt_wifi'] ?? false);
    }

    /**
     * A failed Wi-Fi change keeps its router error for super admins only
     * (2026-12-28); everyone else gets a plain sentence.
     *
     * @param  array<string, mixed>  $result
     * @return array<string, mixed>
     */
    private function plainForNonAdmins(Request $request, array $result): array
    {
        if (! empty($result['error'])) {
            $result['error'] = AudienceMessage::for($request->user(), (string) $result['error'], 'Saved, but the router could not be updated right now. Make sure it is online and try again.');
        }

        return $result;
    }
}
