<?php

namespace App\Http\Controllers\Api\Client;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\RouterResource;
use App\Models\Router;
use App\Services\RemoteSshForwardService;
use App\Services\RouterOsConnectionService;
use App\Services\SecurityActivityService;
use App\Support\ClientAccess;
use App\Support\RadiusAccountingStats;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * Client's own sibling of the operator Api\RouterConsoleController -- same
 * response shapes (reusing Api\RouterResource unchanged, and the exact same
 * live RouterOsConnectionService::applySsid() push for SSID changes) so the
 * mobile app's existing remote-access screens work unchanged for either
 * role, just scoped via ClientAccess::assertRouter() instead of
 * TenantAccess -- a Client only ever sees routers behind their own shops.
 * Reuses the same read-only viewer-account mechanism (never full RouterOS
 * write access) the operator endpoint already established.
 */
class RouterController extends Controller
{
    public function index(Request $request, RadiusAccountingStats $radiusStats): AnonymousResourceCollection
    {
        $routers = ClientAccess::scopeRouters(Router::query(), $request->user())
            ->with('shop')
            ->orderBy('name')
            ->get();

        // Mirrors every admin-facing router listing (Admin\DashboardController,
        // Admin\RouterController, Admin\TopologyController, RoutersIndex) --
        // this was the one router-listing call site that never refreshed
        // is_online/last_seen_at/detected_status at all, so a Client's
        // router list showed whatever stale value the DB happened to hold
        // from the last time an admin loaded one of those pages.
        $radiusStats->refreshRouterHealth($routers);

        return RouterResource::collection($routers);
    }

    /**
     * "Users online" -- reuses RadiusAccountingStats::summary()/
     * onlineSessions(), already fully built and proven on the admin
     * dashboard, scoped to just this Client's own routers.
     */
    public function onlineSessions(Request $request, RadiusAccountingStats $radiusStats): JsonResponse
    {
        $routers = ClientAccess::scopeRouters(Router::query(), $request->user())->with('shop')->get();
        $radiusStats->refreshRouterHealth($routers);

        $summary = $radiusStats->summary($routers);
        $sessions = $radiusStats->onlineSessions($routers, limit: 20);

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

    public function credentials(Request $request, Router $router, RemoteSshForwardService $sshForwards): JsonResponse
    {
        $user = $request->user();
        ClientAccess::assertRouter($router, $user);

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
            // Mirrors Api\RouterConsoleController::credentials() exactly --
            // see RemoteSshForwardService::publicAddressFor()'s docblock.
            'public_ssh' => $sshForwards->publicAddressFor($router),
            'username' => $router->viewer_username,
            'password' => $router->viewer_password,
            'note' => 'This login is read-only and cannot change the router. Your own device also needs network access to one of these IPs (e.g. your own WireGuard connection, or being on-site) -- this screen only supplies the login, not a connection.',
        ]);
    }

    public function updateSsid(Request $request, Router $router, RouterOsConnectionService $routerOs): JsonResponse
    {
        $user = $request->user();
        ClientAccess::assertRouter($router, $user);

        $validated = $request->validate([
            'ssid' => ['required', 'string', 'max:32'],
        ]);

        // Mirrors the web Client router page's own enable_builtin_wifi
        // gate -- see Api\RouterConsoleController::updateSsid()'s
        // identical check and docblock.
        if (! ($router->provisioning_settings['enable_builtin_wifi'] ?? false)) {
            return response()->json([
                'success' => false,
                'error' => 'This router has no built-in Wi-Fi enabled, so there is no SSID to change.',
            ]);
        }

        $result = $routerOs->applySsid($router, $validated['ssid']);

        return response()->json($result);
    }
}
