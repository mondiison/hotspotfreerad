<?php

namespace App\Http\Controllers\Api\Client;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\RouterResource;
use App\Models\Router;
use App\Services\RouterOsConnectionService;
use App\Support\ClientAccess;
use App\Support\RadiusAccountingStats;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * Client's own sibling of the operator Api\RouterConsoleController -- same
 * response shapes (reusing Api\RouterResource unchanged, and the exact same
 * live RouterOsConnectionService::applySsid()/applyMgmtSsid()/
 * applyMgmtWifiPassword() pushes for SSID/password changes) so the mobile
 * app's existing screens work unchanged for either role, just scoped via
 * ClientAccess::assertRouter() instead of TenantAccess -- a Client only
 * ever sees routers behind their own shops.
 *
 * credentials() (the raw tunnel IP + read-only Winbox/SSH login) was
 * removed outright 2026-12-11, direct request ("no router details expose
 * to clients or tenants, they only see the basic settings that concerns
 * the router setup, ssid management"): a Client is a mutually-exclusive
 * role from super_admin, so there was no way to gate this endpoint down
 * to "nobody who ever calls it" the way the operator sibling's
 * abort_unless(isSuperAdmin) does -- removing it entirely is the only
 * meaningful way to express "never" here. SSID/password management (the
 * one genuinely safe write this whole feature offers -- see
 * RouterOsConnectionService::applySsid()'s own docblock for why it's
 * pushed server-side through the already-restricted mmsradius-api
 * connection, never through a raw RouterOS account) is unaffected and
 * stays fully available to Client.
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

        return response()->json($this->plain($routerOs->applySsid($router, $validated['ssid'])));
    }

    /**
     * Management Wi-Fi siblings of updateSsid() above (2026-12-11) --
     * mirrors Api\RouterConsoleController::updateMgmtSsid()/
     * updateMgmtWifiPassword() exactly, just ClientAccess-scoped.
     */
    public function updateMgmtSsid(Request $request, Router $router, RouterOsConnectionService $routerOs): JsonResponse
    {
        $user = $request->user();
        ClientAccess::assertRouter($router, $user);

        $validated = $request->validate([
            'ssid' => ['required', 'string', 'max:32'],
        ]);

        if (! $this->mgmtWifiEnabled($router)) {
            return response()->json([
                'success' => false,
                'error' => 'This router has no management Wi-Fi enabled, so there is no SSID to change.',
            ]);
        }

        return response()->json($this->plain($routerOs->applyMgmtSsid($router, $validated['ssid'])));
    }

    public function updateMgmtWifiPassword(Request $request, Router $router, RouterOsConnectionService $routerOs): JsonResponse
    {
        $user = $request->user();
        ClientAccess::assertRouter($router, $user);

        $validated = $request->validate([
            'password' => ['required', 'string', 'min:8', 'max:63'],
        ]);

        if (! $this->mgmtWifiEnabled($router)) {
            return response()->json([
                'success' => false,
                'error' => 'This router has no management Wi-Fi enabled, so there is no password to change.',
            ]);
        }

        return response()->json($this->plain($routerOs->applyMgmtWifiPassword($router, $validated['password'])));
    }

    public function updatePosSsid(Request $request, Router $router, RouterOsConnectionService $routerOs): JsonResponse
    {
        ClientAccess::assertRouter($router, $request->user());

        $validated = $request->validate([
            'ssid' => ['required', 'string', 'max:32'],
        ]);

        if (! $this->posWifiEnabled($router)) {
            return response()->json([
                'success' => false,
                'error' => 'This router has no POS Wi-Fi enabled, so there is no SSID to change.',
            ]);
        }

        return response()->json($this->plain($routerOs->applyPosSsid($router, $validated['ssid'])));
    }

    public function updatePosWifiPassword(Request $request, Router $router, RouterOsConnectionService $routerOs): JsonResponse
    {
        ClientAccess::assertRouter($router, $request->user());

        $validated = $request->validate([
            'password' => ['required', 'string', 'min:8', 'max:63'],
        ]);

        if (! $this->posWifiEnabled($router)) {
            return response()->json([
                'success' => false,
                'error' => 'This router has no POS Wi-Fi enabled, so there is no password to change.',
            ]);
        }

        return response()->json($this->plain($routerOs->applyPosWifiPassword($router, $validated['password'])));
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
     * Clients never see raw router errors (2026-12-28).
     *
     * @param  array<string, mixed>  $result
     * @return array<string, mixed>
     */
    private function plain(array $result): array
    {
        if (! empty($result['error'])) {
            $result['error'] = 'Saved, but the router could not be updated right now. Make sure it is online and try again.';
        }

        return $result;
    }
}
