<?php

namespace App\Http\Controllers\Api\Client;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\RouterResource;
use App\Models\Router;
use App\Services\RouterOsConnectionService;
use App\Services\SecurityActivityService;
use App\Support\ClientAccess;
use Illuminate\Database\Eloquent\Builder;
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
    public function index(Request $request): AnonymousResourceCollection
    {
        $clientId = $request->user()->client_id;

        $routers = Router::query()
            ->whereHas('shop', fn (Builder $query) => $query->where('client_id', $clientId))
            ->with('shop')
            ->orderBy('name')
            ->get();

        return RouterResource::collection($routers);
    }

    public function credentials(Request $request, Router $router): JsonResponse
    {
        $user = $request->user();
        ClientAccess::assertRouter($router, $user);

        $router->ensureViewerCredentials();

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

        $result = $routerOs->applySsid($router, $validated['ssid']);

        return response()->json($result);
    }
}
