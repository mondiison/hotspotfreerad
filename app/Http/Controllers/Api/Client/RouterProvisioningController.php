<?php

namespace App\Http\Controllers\Api\Client;

use App\Http\Controllers\Api\RouterProvisioningController as OperatorRouterProvisioningController;
use App\Http\Controllers\Controller;
use App\Models\Router;
use App\Models\Shop;
use App\Services\MikroTikProvisioningService;
use App\Services\RouterManagementService;
use App\Services\RouterOsConnectionService;
use App\Services\SecurityActivityService;
use App\Services\ZeroTierMembershipSyncService;
use App\Support\ClientAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * A Client's own zero-touch router onboarding -- confirmed acceptable
 * (via direct question) as a deliberate, scoped widening of "Client has
 * zero RouterOS technical visibility" for this one phone-driven flow only;
 * every other router technical surface (scripts, live console, port map)
 * stays super_admin-only exactly as before. Identical logic to the
 * operator Api\RouterProvisioningController, scoped via ClientAccess
 * instead of TenantAccess -- shares that controller's static
 * provisioningRules()/validateWirelessCompatibility()/provisioningSettingsFrom()
 * helpers so the widened field set (RouterOS version, built-in Wi-Fi,
 * SSID) can never silently drift between the two callers.
 */
class RouterProvisioningController extends Controller
{
    public function store(Request $request, RouterManagementService $routers, MikroTikProvisioningService $provisioning): JsonResponse
    {
        $user = $request->user();

        $validated = $request->validate(OperatorRouterProvisioningController::provisioningRules(ClientAccess::shopExistsRule($user)));
        OperatorRouterProvisioningController::validateWirelessCompatibility($validated);

        $shop = ClientAccess::scopeShops(Shop::query(), $user)->findOrFail($validated['shop_id']);

        $router = $routers->create([
            'shop_id' => $shop->id,
            'name' => $validated['name'],
            'nas_identifier' => $routers->suggestedNasIdentifier($shop),
            'wireguard_internal_ip' => $routers->suggestedWireguardInternalIp(),
            'shared_secret' => $routers->suggestedSharedSecret(),
            'tunnel_mode' => $validated['tunnel_mode'] ?? 'wireguard',
            'provisioning_settings' => OperatorRouterProvisioningController::provisioningSettingsFrom($validated),
        ], $user);

        $script = $provisioning->generateBootstrapScript($router);

        app(SecurityActivityService::class)->log(
            $user,
            'router_bootstrap_script_issued',
            'Zero-touch bootstrap script issued to the mobile app (Client self-onboarding).',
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
        ClientAccess::assertRouter($router, $request->user());

        $router->forceFill(['bootstrap_pushed_at' => now()])->save();

        return response()->json(['bootstrap_pushed_at' => $router->bootstrap_pushed_at]);
    }

    public function saveZeroTierNodeId(
        Request $request,
        Router $router,
        RouterManagementService $routers,
        ZeroTierMembershipSyncService $zeroTierMembers,
        RouterOsConnectionService $routerOs,
    ): JsonResponse {
        ClientAccess::assertRouter($router, $request->user());

        if (! in_array($router->tunnel_mode, ['wireguard_zerotier', 'zerotier'], true)) {
            return response()->json(['message' => 'This router is not configured to use ZeroTier.'], 422);
        }

        $validated = $request->validate([
            'node_id' => ['required', 'string', 'max:16', Rule::unique('routers', 'zerotier_node_id')->ignore($router->id)],
        ]);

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

        $sync = $routerOs->syncZeroTierNetworkMembership($router);

        return response()->json([
            'zerotier_ip' => $router->zerotier_ip,
            'authorized' => true,
            'network_sync' => $sync['success'],
        ]);
    }

    public function status(Request $request, Router $router): JsonResponse
    {
        ClientAccess::assertRouter($router, $request->user());

        return response()->json([
            'bootstrap_pushed_at' => $router->bootstrap_pushed_at,
            'auto_provisioned_at' => $router->auto_provisioned_at,
            'fresh_infrastructure_pushed_at' => $router->fresh_infrastructure_pushed_at,
            'is_online' => (bool) $router->is_online,
        ]);
    }

    /**
     * See the operator controller's own planFeaturesPayload() docblock --
     * BillingPlanLimits::planSupportsFeature() reads straight off the
     * acting user's own tenant_id, which a Client carries the same way a
     * tenant_admin/tenant_staff user does, so this needs no ClientAccess
     * scoping of its own, just the identical delegation store() already uses.
     */
    public function catalogMatch(Request $request): JsonResponse
    {
        return response()->json(OperatorRouterProvisioningController::catalogMatchPayload((string) $request->query('board_name', '')));
    }

    public function planFeatures(Request $request): JsonResponse
    {
        return response()->json(OperatorRouterProvisioningController::planFeaturesPayload($request->user()));
    }

    /**
     * See the operator controller's own setupFlyerPayload() docblock --
     * same "Client carries tenant_id the same way, needs no extra
     * scoping beyond assertRouter()" reasoning as planFeatures() above.
     */
    public function setupFlyer(Request $request, Router $router): JsonResponse
    {
        ClientAccess::assertRouter($router, $request->user());

        return response()->json(OperatorRouterProvisioningController::setupFlyerPayload($request->user(), $router));
    }
}
