<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Router;
use App\Services\MikroTikProvisioningService;
use App\Services\RouterManagementService;
use App\Services\RouterOsConnectionService;
use App\Support\QrCodeSvg;
use App\Support\RadiusAccountingStats;
use App\Support\RouterNetworkDocumentation;
use App\Support\RouterUsageHistory;
use App\Support\TenantAccess;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Str;
use Illuminate\View\View;

class RouterController extends Controller
{
    public function index(RadiusAccountingStats $radiusStats): View
    {
        $user = request()->user();
        $radiusStats->refreshRouterHealth(TenantAccess::scopeRouters(Router::with('shop.tenant'), $user)->get());

        $query = TenantAccess::scopeRouters(Router::with('shop.tenant'), $user)
            ->when(request('search'), function ($query, string $search): void {
                $query->where(function ($query) use ($search): void {
                    $query
                        ->where('name', 'like', "%{$search}%")
                        ->orWhere('nas_identifier', 'like', "%{$search}%")
                        ->orWhere('wireguard_internal_ip', 'like', "%{$search}%")
                        ->orWhereHas('shop', fn ($shop) => $shop->where('name', 'like', "%{$search}%"));
                });
            })
            ->when(request()->filled('status'), fn ($query) => $query->where('is_online', request('status') === 'online'));

        return view('admin.routers.index', [
            'routers' => $query->latest()->paginate(15)->withQueryString(),
            'filters' => request()->only(['search', 'status']),
        ]);
    }

    public function create(): RedirectResponse
    {
        return redirect()->route('admin.routers.index', ['open' => 'create']);
    }

    /**
     * 2026-11-12: locked to super_admin only, like every other technical
     * RouterOS surface below -- see CLAUDE.md's dated entry for the full
     * reasoning. tenant_admin can still create/rename/reconfigure a
     * Router's own settings (index/store/update/destroy, untouched) --
     * what's locked here is specifically the generated scripts, live
     * credentials, console, and every embedded tab on this one page.
     */
    public function show(Router $router, MikroTikProvisioningService $mikroTik, RouterUsageHistory $usageHistory, RadiusAccountingStats $radiusStats): View
    {
        abort_unless(request()->user()->isSuperAdmin(), 403);

        TenantAccess::assertRouter($router, request()->user());

        // 2026-12-11, direct request ("showing heart beat of the router"):
        // the same cheap, DB-only health read (RouterMetricSample/radacct,
        // no live RouterOS API call) every other caller of this shared
        // resource already makes -- mutates $router in place (is_online/
        // last_seen_at persisted, detected_status/heartbeat_latency_ms set
        // as transient attributes), so the Overview tab's heartbeat card
        // gets real status with zero added page-load latency.
        $radiusStats->refreshRouterHealth(new Collection([$router]));

        $dailyUsage = collect($usageHistory->daily($router))->map(fn (array $day): array => [
            'date' => $day['date'],
            'download_gb' => round($day['download_bytes'] / 1073741824, 3),
            'upload_gb' => round($day['upload_bytes'] / 1073741824, 3),
        ])->all();

        return view('admin.routers.show', [
            'router' => $router->load('shop.tenant'),
            'dailyUsage' => $dailyUsage,
            'hasUsageHistory' => collect($dailyUsage)->contains(fn (array $day): bool => $day['download_gb'] > 0 || $day['upload_gb'] > 0),
            'bootstrapScript' => $mikroTik->generateBootstrapScript($router),
            'script' => $mikroTik->generateScript($router),
            'pppoeScript' => $mikroTik->generatePppoeScript($router),
            'posScript' => $mikroTik->generatePosScript($router),
            'staffScript' => $mikroTik->generateStaffScript($router),
            'lanScript' => $mikroTik->generateLanScript($router),
            'freshInfrastructureScript' => $mikroTik->generateFreshInfrastructureScript($router),
            'accessPointGuide' => $mikroTik->generateAccessPointGuide(),
            'infrastructureProfiles' => $mikroTik->infrastructureProfiles(),
            'loginTemplate' => $mikroTik->generateLoginTemplate(),
            // 2026-10-02: the customer-facing self-service "scan to view
            // packages/buy a voucher" QR code/link for this router -- see
            // PortalController::connect() and MikroTikProvisioningService::connectUrl().
            'connectUrl' => $connectUrl = $mikroTik->connectUrl($router),
            'connectQrSvg' => QrCodeSvg::render($connectUrl, 180),
            'provisioningConfig' => [
                'portal_url' => $mikroTik->portalUrl(),
                'radius_server_ip' => config('services.radius.server_ip'),
                'wireguard_endpoint_host' => config('services.wireguard.endpoint_host'),
                'wireguard_endpoint_port' => config('services.wireguard.endpoint_port'),
                'wireguard_public_key' => config('services.wireguard.public_key'),
                'hotspot_dns_name' => config('services.mikrotik.hotspot_dns_name'),
            ],
        ]);
    }

    public function store(Request $request, RouterManagementService $routers): RedirectResponse
    {
        $routers->create($routers->validated($request), $request->user());

        return redirect()->route('admin.routers.index')->with('status', 'Router created and synced to RADIUS nas.');
    }

    public function edit(Router $router): RedirectResponse
    {
        TenantAccess::assertRouter($router, request()->user());

        return redirect()->route('admin.routers.index', ['open_edit' => $router->id]);
    }

    public function update(Request $request, Router $router, RouterManagementService $routers): RedirectResponse
    {
        $routers->update($router, $routers->validated($request, $router), $request->user());

        return redirect()->route('admin.routers.index')->with('status', 'Router updated and synced to RADIUS nas.');
    }

    public function destroy(Request $request, Router $router, RouterManagementService $routers): RedirectResponse
    {
        $routers->delete($router, $request->user());

        return redirect()->route('admin.routers.index')->with('status', 'Router deleted.');
    }

    public function regenerateWireguardKey(Request $request, Router $router, RouterManagementService $routers): RedirectResponse
    {
        abort_unless($request->user()->isSuperAdmin(), 403);

        $routers->regenerateWireguardKey($router, $request->user());

        return redirect()->route('admin.routers.show', $router)
            ->with('status', 'New WireGuard key generated and Pi peer sync attempted. Re-run the WireGuard section of the script on this router.');
    }

    public function regenerateApiCredentials(Request $request, Router $router, RouterManagementService $routers): RedirectResponse
    {
        abort_unless($request->user()->isSuperAdmin(), 403);

        $routers->regenerateApiCredentials($router, $request->user());

        return redirect()->route('admin.routers.show', $router)
            ->with('status', 'New RouterOS API credentials generated. Re-run the script on this router to apply them.');
    }

    /**
     * Network documentation as a printable PDF. ?live=1 also reads the
     * router and includes the live check results.
     */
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

    public function testApiConnection(Request $request, Router $router, RouterOsConnectionService $routerOs): RedirectResponse
    {
        abort_unless($request->user()->isSuperAdmin(), 403);
        TenantAccess::assertRouter($router, $request->user());

        $result = $routerOs->testConnection($router);

        return redirect()->route('admin.routers.show', $router)->with(
            'status',
            $result['success']
                ? 'Connected. RouterOS reports identity "'.$result['identity'].'".'
                : 'Could not connect: '.$result['error']
        );
    }

    public function provisionHotspot(Request $request, Router $router, RouterOsConnectionService $routerOs): RedirectResponse
    {
        abort_unless($request->user()->isSuperAdmin(), 403);
        TenantAccess::assertRouter($router, $request->user());

        $result = $routerOs->provisionHotspot($router);
        $this->markAutoProvisionedIfSuccessful($router, $result);

        return redirect()->route('admin.routers.show', $router)
            ->with('status', $this->summarizeProvisioningResult($result));
    }

    public function provisionPppoe(Request $request, Router $router, RouterOsConnectionService $routerOs): RedirectResponse
    {
        abort_unless($request->user()->isSuperAdmin(), 403);
        TenantAccess::assertRouter($router, $request->user());

        $result = $routerOs->provisionPppoe($router);
        $this->markAutoProvisionedIfSuccessful($router, $result);

        return redirect()->route('admin.routers.show', $router)
            ->with('status', $this->summarizeProvisioningResult($result));
    }

    public function provisionPos(Request $request, Router $router, RouterOsConnectionService $routerOs): RedirectResponse
    {
        abort_unless($request->user()->isSuperAdmin(), 403);
        TenantAccess::assertRouter($router, $request->user());

        $result = $routerOs->provisionPos($router);
        $this->markAutoProvisionedIfSuccessful($router, $result);

        return redirect()->route('admin.routers.show', $router)
            ->with('status', $this->summarizeProvisioningResult($result));
    }

    public function provisionStaffWifi(Request $request, Router $router, RouterOsConnectionService $routerOs): RedirectResponse
    {
        abort_unless($request->user()->isSuperAdmin(), 403);
        TenantAccess::assertRouter($router, $request->user());

        $result = $routerOs->provisionStaffWifi($router);
        $this->markAutoProvisionedIfSuccessful($router, $result);

        return redirect()->route('admin.routers.show', $router)
            ->with('status', $this->summarizeProvisioningResult($result));
    }

    public function provisionLan(Request $request, Router $router, RouterOsConnectionService $routerOs): RedirectResponse
    {
        abort_unless($request->user()->isSuperAdmin(), 403);
        TenantAccess::assertRouter($router, $request->user());

        $result = $routerOs->provisionLan($router);
        $this->markAutoProvisionedIfSuccessful($router, $result);

        return redirect()->route('admin.routers.show', $router)
            ->with('status', $this->summarizeProvisioningResult($result));
    }

    public function pushFreshInfrastructure(Request $request, Router $router, MikroTikProvisioningService $mikroTik, RouterOsConnectionService $routerOs): RedirectResponse
    {
        abort_unless($request->user()->isSuperAdmin(), 403);
        TenantAccess::assertRouter($router, $request->user());

        $result = $routerOs->pushFreshInfrastructureScript($router, $mikroTik->generateFreshInfrastructureScript($router));

        return redirect()->route('admin.routers.show', $router)
            ->with('status', $this->summarizeProvisioningResult($result));
    }

    /**
     * Phase 3 of the router-wizard request (2026-10-15): additive-only live
     * sync of just the configured trunk port(s)' bridge membership and VLAN
     * tagging -- see RouterOsConnectionService::syncTrunkPorts()'s own
     * docblock for the full safety scope. Deliberately does NOT call
     * markAutoProvisionedIfSuccessful() -- this isn't part of the "fully
     * provisioned" bar every other provision* action marks -- and is not
     * wired into the scheduled auto-provisioning loop, since this is brand
     * new, unverified-against-real-hardware code touching a RouterOS menu
     * this app has never touched live before.
     */
    public function syncTrunkPorts(Request $request, Router $router, RouterOsConnectionService $routerOs): RedirectResponse
    {
        abort_unless($request->user()->isSuperAdmin(), 403);
        TenantAccess::assertRouter($router, $request->user());

        $result = $routerOs->syncTrunkPorts($router);

        return redirect()->route('admin.routers.show', $router)
            ->with('status', $this->summarizeProvisioningResult($result));
    }

    /**
     * A manual "Provision via API" click closes the same loop the background
     * hotspot:auto-provision-routers job is trying to close -- marking it here
     * too means the scheduled job doesn't waste a cycle re-attempting a router
     * an admin already finished by hand.
     *
     * @param  array{success: bool, steps: list<array{label: string, success: bool, error: ?string}>}  $result
     */
    private function markAutoProvisionedIfSuccessful(Router $router, array $result): void
    {
        if ($result['success'] && $router->auto_provisioned_at === null) {
            $router->forceFill(['auto_provisioned_at' => now()])->save();
        }
    }

    /**
     * `skipped_vlans`/`drift` only ever come from syncTrunkPorts() -- every
     * other provision*() result has neither key, so this renders exactly as
     * before for them. Both are reporting-only (a VLAN this method wouldn't
     * safely create a row for, and live config that no longer matches saved
     * settings) -- appended as plain informational text, never implying an
     * action was taken on them.
     *
     * @param  array{success: bool, steps: list<array{label: string, success: bool, error: ?string}>, skipped_vlans?: list<string>, drift?: array{orphaned_bridge_ports: list<string>, orphaned_vlan_tags: array<string,list<string>>}}  $result
     */
    private function summarizeProvisioningResult(array $result): string
    {
        $lines = collect($result['steps'])->map(
            fn (array $step): string => ($step['success'] ? 'OK' : 'FAILED').' - '.$step['label'].($step['error'] ? ' ('.$step['error'].')' : '')
        );

        $summary = ($result['success'] ? 'Provisioning complete. ' : 'Provisioning finished with errors. ').$lines->implode(' | ');

        if (! empty($result['skipped_vlans'])) {
            $summary .= ' | Skipped (no existing bridge-vlan row -- run Fresh Infrastructure Script or add it by hand first): VLAN '.implode(', VLAN ', $result['skipped_vlans']).'.';
        }

        $drift = $result['drift'] ?? null;

        if ($drift && ($drift['orphaned_bridge_ports'] !== [] || $drift['orphaned_vlan_tags'] !== [])) {
            $driftParts = [];

            if ($drift['orphaned_bridge_ports'] !== []) {
                $driftParts[] = 'bridge port(s) no longer in your saved settings: '.implode(', ', $drift['orphaned_bridge_ports']);
            }

            foreach ($drift['orphaned_vlan_tags'] as $vlanId => $members) {
                $driftParts[] = 'VLAN '.$vlanId.' still tags: '.implode(', ', $members);
            }

            $summary .= ' | Live config not in your saved settings, review manually (not changed automatically): '.implode('; ', $driftParts).'.';
        }

        return $summary;
    }
}
