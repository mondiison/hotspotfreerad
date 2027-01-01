<?php

namespace App\Livewire\Admin;

use App\Livewire\Concerns\SortsTable;
use App\Models\Router;
use App\Models\Shop;
use App\Services\MikroTikProvisioningService;
use App\Services\RouterManagementService;
use App\Services\RouterOsConnectionService;
use App\Support\BillingPlanLimits;
use App\Support\RadiusAccountingStats;
use App\Support\RouterPortLayout;
use App\Support\TenantAccess;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Livewire\Component;
use Livewire\WithPagination;

class RoutersIndex extends Component
{
    use SortsTable, WithPagination;

    public string $search = '';

    public string $status = '';

    public string $sortBy = 'created_at';

    public string $sortDirection = 'desc';

    public int $step = 1;

    public bool $showFormModal = false;

    public bool $showDeleteModal = false;

    public ?int $editingRouterId = null;

    public ?int $deletingRouterId = null;

    public string $shop_id = '';

    public string $name = '';

    public string $nas_identifier = '';

    public string $wireguard_internal_ip = '';

    public string $shared_secret = '';

    public ?string $wireguard_public_key = null;

    public ?string $wireguard_endpoint_override_host = null;

    public ?string $wireguard_endpoint_override_port = null;

    public string $tunnel_mode = 'wireguard';

    public ?string $zerotier_node_id = null;

    public ?string $zerotier_ip = null;

    public bool $is_online = false;

    public array $provisioning_settings = [];

    public ?string $savedMessage = null;

    public ?array $detectedHardware = null;

    public ?string $detectHardwareError = null;

    protected $queryString = [
        'search' => ['except' => ''],
        'status' => ['except' => ''],
        'sortBy' => ['except' => 'created_at'],
        'sortDirection' => ['except' => 'desc'],
    ];

    public function mount(array $filters = []): void
    {
        $this->search = (string) ($filters['search'] ?? '');
        $this->status = (string) ($filters['status'] ?? '');

        if (request()->query('open') === 'create') {
            $this->create();
        } elseif (request()->query('open_edit')) {
            $this->edit((int) request()->query('open_edit'));

            // 2026-10-15, direct request: the router show page's read-only
            // Port Map tab has no editing controls at all -- the actual
            // drag-and-drop mapper only lives on this wizard's Hardware
            // step. An "Edit ports" link from that tab passes ?step=2 so
            // it lands directly there instead of the wizard's default
            // Identity step, one extra click closer to what the admin
            // actually came here to do.
            if (request()->query('step')) {
                $this->step = max(1, min(4, (int) request()->query('step')));
            }
        }
    }

    public function updated($property): void
    {
        if (in_array($property, ['search', 'status'], true)) {
            $this->resetPage();
        }
    }

    public function updatedProvisioningSettingsProfile(string $profile): void
    {
        $this->provisioning_settings = array_replace(
            $this->provisioning_settings,
            app(RouterManagementService::class)->defaultProvisioningSettings($profile)
        );
    }

    public function create(): void
    {
        $this->resetForm();
        $this->showFormModal = true;
    }

    public function edit(int $routerId): void
    {
        $router = Router::findOrFail($routerId);
        TenantAccess::assertRouter($router, auth()->user());

        $this->detectedHardware = null;
        $this->detectHardwareError = null;
        $this->editingRouterId = $router->id;
        $this->shop_id = (string) $router->shop_id;
        $this->name = (string) $router->name;
        $this->nas_identifier = (string) $router->nas_identifier;
        $this->wireguard_internal_ip = (string) $router->wireguard_internal_ip;
        $this->wireguard_public_key = $router->wireguard_public_key;
        $this->wireguard_endpoint_override_host = $router->wireguard_endpoint_override_host;
        $this->wireguard_endpoint_override_port = $router->wireguard_endpoint_override_port !== null ? (string) $router->wireguard_endpoint_override_port : null;
        $this->tunnel_mode = (string) $router->tunnel_mode;
        $this->zerotier_node_id = $router->zerotier_node_id;
        $this->zerotier_ip = $router->zerotier_ip;
        $this->is_online = (bool) $router->is_online;
        $this->provisioning_settings = $this->routerProvisioningSettings($router);
        $this->shared_secret = '';
        $this->savedMessage = null;
        $this->step = 1;
        $this->showFormModal = true;
    }

    public function nextStep(RouterManagementService $routers): void
    {
        $router = $this->editingRouterId ? Router::find($this->editingRouterId) : null;
        $rules = $routers->rules(auth()->user(), $router, $this->provisioning_settings);

        $this->validate(Arr::only($rules, $this->stepFields($this->step)));

        $this->step = min(4, $this->step + 1);
    }

    public function previousStep(): void
    {
        $this->step = max(1, $this->step - 1);
    }

    public function updatedShopId(string $value): void
    {
        if ($this->editingRouterId || $this->nas_identifier !== '' || $value === '') {
            return;
        }

        $shop = Shop::find($value);

        if ($shop) {
            $this->nas_identifier = app(RouterManagementService::class)->suggestedNasIdentifier($shop);
        }
    }

    public function suggestWireguardIp(RouterManagementService $routers): void
    {
        $this->wireguard_internal_ip = $routers->suggestedWireguardInternalIp();
    }

    public function regenerateSharedSecret(RouterManagementService $routers): void
    {
        $this->shared_secret = $routers->suggestedSharedSecret();
    }

    public function useLocalWireguardEndpoint(): void
    {
        $host = config('services.wireguard.local_endpoint_host');

        if (blank($host)) {
            $this->addError('wireguard_endpoint_override_host', 'Set WIREGUARD_LOCAL_ENDPOINT_HOST on the Pi first, for example 192.168.188.159.');

            return;
        }

        $this->wireguard_endpoint_override_host = (string) $host;
        $this->wireguard_endpoint_override_port = (string) config('services.wireguard.endpoint_port', 13231);
    }

    public function clearWireguardEndpointOverride(): void
    {
        $this->wireguard_endpoint_override_host = null;
        $this->wireguard_endpoint_override_port = null;
    }

    public function suggestZeroTierIp(RouterManagementService $routers): void
    {
        $this->zerotier_ip = $routers->suggestedZeroTierIp();
    }

    /**
     * Convenience only, for a router whose WireGuard link is still working
     * (tunnel_mode=wireguard_zerotier) -- reads the node ID RouterOS
     * generated for itself the first time "/zerotier enable" ran, over the
     * still-functional WireGuard connection. A router with no working
     * WireGuard at all (tunnel_mode=zerotier) has no path for this and
     * needs the node ID entered manually instead -- see the field's
     * description in the wizard.
     */
    public function fetchZeroTierNodeId(RouterOsConnectionService $routerOs): void
    {
        if (! $this->editingRouterId) {
            $this->addError('zerotier_node_id', 'Save the router once with working WireGuard connectivity first, then fetch its ZeroTier node ID.');

            return;
        }

        $router = Router::find($this->editingRouterId);

        if (! $router || ! $routerOs->isConfigured($router)) {
            $this->addError('zerotier_node_id', 'RouterOS API credentials are not generated for this router yet.');

            return;
        }

        $result = $routerOs->runReadOnlyCommand($router, '/zerotier print');

        if (! $result['success'] || empty($result['rows'])) {
            $this->addError('zerotier_node_id', 'Could not read "/zerotier print" over WireGuard: '.($result['error'] ?? 'no rows returned -- has "/zerotier enable zt1" been run on the router yet?'));

            return;
        }

        // Confirmed live (2026-08-19): "/zerotier print" has no plain "address"
        // field -- the node's own ID is the part before the first ":" in
        // "identity" (name="zt1" ... identity="<node-id>:0:<public-key-hex>:
        // <private-key-hex>") or its public-only counterpart "identity.public"
        // (same prefix, without the private key material -- preferred here
        // purely so a partial failure never has private key bytes to leak).
        $identity = $result['rows'][0]['identity.public'] ?? $result['rows'][0]['identity'] ?? null;
        $nodeId = is_string($identity) && $identity !== '' ? Str::before($identity, ':') : null;

        if (blank($nodeId)) {
            $this->addError('zerotier_node_id', 'Router responded but no node-ID field was found in the output -- enter it manually from "/zerotier print" on the router console instead.');

            return;
        }

        $this->zerotier_node_id = $nodeId;
    }

    /**
     * 2026-10-14, direct request after a live incident: lets the Hardware
     * step pull the router's real model/RouterOS version/port list/wireless
     * capability/switch-chip presence from the live API instead of the
     * admin guessing -- same "only works once a router already has working
     * API connectivity" constraint fetchZeroTierNodeId() above has, since
     * there's no live router to ask anything before that point. A brand-new
     * router still falls back to manual entry.
     */
    public function detectHardware(RouterOsConnectionService $routerOs): void
    {
        $this->detectHardwareError = null;
        $this->detectedHardware = null;

        if (! $this->editingRouterId) {
            $this->detectHardwareError = 'Save the router once with working API connectivity first, then detect its hardware.';

            return;
        }

        $router = Router::find($this->editingRouterId);

        if (! $router || ! $routerOs->isConfigured($router)) {
            $this->detectHardwareError = 'RouterOS API credentials are not generated for this router yet.';

            return;
        }

        $result = $routerOs->detectHardware($router);

        if (! $result['success']) {
            $this->detectHardwareError = 'Could not detect hardware: '.($result['error'] ?? 'unknown error.');

            return;
        }

        $this->detectedHardware = $result;

        // 2026-12-11: same opportunistic persistence as RouterInsight::
        // refreshLive() -- this is the OTHER place this app already fetches
        // a router's real board name, so a router whose admin clicks this
        // button before ever opening the Insight tab still gets the
        // Overview tab's device graphic populated.
        if (filled($result['board_name']) && $result['board_name'] !== $router->detected_board_name) {
            $router->forceFill(['detected_board_name' => $result['board_name']])->save();
        }
    }

    /**
     * Applies the detected physical port count to the wizard field -- a
     * deliberate, explicit action rather than detectHardware() silently
     * overwriting provisioning_settings.port_count itself, matching this
     * wizard's existing habit of never auto-applying a detected/derived
     * value without the admin confirming it first.
     */
    public function applyDetectedPortCount(): void
    {
        if (! $this->detectedHardware) {
            return;
        }

        $this->provisioning_settings['port_count'] = $this->detectedHardware['port_count'];
    }

    /**
     * 2026-10-14, Phase 2 of the drag-and-drop port-mapping request: the
     * fixed set of buckets the visual mapper renders, each backed by the
     * exact same provisioning_settings fields the plain dropdown pickers
     * already read/write -- this is an additive, alternative way to set
     * those same fields, not a new data model of its own. "trunk" merges
     * the singular trunk_port_number with the plural extra_trunk_port_numbers
     * into one bucket for this UI -- there's no meaningful visual
     * difference between "the one required trunk port" and "an additional
     * one", that split only matters for the underlying saved fields and is
     * reconciled back out in writePortBucketAssignments().
     */
    private const SINGLE_CAPACITY_PORT_BUCKETS = ['wan1', 'wan2', 'pi'];

    /**
     * A genuinely NEW router defaults to port 4 as a wired hotspot access
     * port -- direct request 2026-12-09, so a fresh router has a known,
     * predictable wired path onto the customer hotspot VLAN out of the box
     * (a wired AP, a direct-wired customer, or just testing) without an
     * admin having to configure one by hand first. Deliberately NOT baked
     * into RouterManagementService::defaultProvisioningSettings() itself --
     * that method is also what normalizeProvisioningSettings() merges
     * against on every SAVE, including an edit of an already-existing
     * router, and a blank submitted value for this field gets filtered out
     * before that merge (the same "blank vs never-submitted become
     * indistinguishable" shape this codebase has hit before) -- baking the
     * new default in there would have silently injected port 4 into every
     * pre-existing router's settings the next time it's saved, not just new
     * ones. Applied only here, in resetForm() (reached only via create()),
     * and in RouterProvisioningController::provisioningSettingsFrom() for
     * the mobile zero-touch flow -- the two places a router is genuinely
     * being created, never edited.
     */
    private const NEW_ROUTER_PORT_DEFAULTS = [
        'extra_hotspot_port_numbers' => '4',
        'extra_hotspot_ports' => 'ether4',
    ];

    /**
     * @return array<string, list<int>>
     */
    public function portBucketAssignments(): array
    {
        return RouterPortLayout::bucketAssignments($this->provisioning_settings);
    }

    /**
     * @return list<int>
     */
    public function unassignedPorts(): array
    {
        $portCount = max(1, (int) ($this->provisioning_settings['port_count'] ?? 8));
        $assigned = array_merge(...array_values($this->portBucketAssignments()));

        return array_values(array_diff(range(1, $portCount), $assigned));
    }

    /**
     * Drag-and-drop entry point: moves a port number into the given bucket,
     * removing it from wherever it previously sat first (including the
     * target bucket itself, so re-dropping into the same spot is a no-op
     * rather than a duplicate). Single-capacity buckets (wan1/wan2/pi) bump
     * whatever was already there back to the unassigned pool rather than
     * ever holding two ports at once -- SortableJS has no built-in concept
     * of a drop-target's maximum capacity, so this is enforced server-side
     * instead of relying on the drag library to prevent it.
     */
    public function assignPortToBucket(string $bucket, int $portNumber): void
    {
        $assignments = $this->portBucketAssignments();

        if (! array_key_exists($bucket, $assignments)) {
            return;
        }

        foreach ($assignments as $key => $ports) {
            $assignments[$key] = array_values(array_diff($ports, [$portNumber]));
        }

        if (in_array($bucket, self::SINGLE_CAPACITY_PORT_BUCKETS, true)) {
            $assignments[$bucket] = [];
        }

        $assignments[$bucket][] = $portNumber;

        $this->writePortBucketAssignments($assignments);
    }

    /**
     * Drops a port back into the unassigned pool -- removes it from
     * whichever bucket currently holds it without assigning it anywhere
     * new.
     */
    public function unassignPort(int $portNumber): void
    {
        $assignments = $this->portBucketAssignments();

        foreach ($assignments as $key => $ports) {
            $assignments[$key] = array_values(array_diff($ports, [$portNumber]));
        }

        $this->writePortBucketAssignments($assignments);
    }

    /**
     * @param  array<string, list<int>>  $assignments
     */
    private function writePortBucketAssignments(array $assignments): void
    {
        $this->provisioning_settings['wan1_port_number'] = $assignments['wan1'][0] ?? null;
        $this->provisioning_settings['wan2_port_number'] = $assignments['wan2'][0] ?? null;
        $this->provisioning_settings['pi_port_number'] = $assignments['pi'][0] ?? null;

        $trunk = $assignments['trunk'];
        $this->provisioning_settings['trunk_port_number'] = $trunk[0] ?? null;

        // 2026-10-15, live report ("i removed extra port for pos, staff and
        // mgmt but after saving it keeps preloading the old values"): this
        // used to only ever write the numeric extra_*_port_numbers fields,
        // never their raw-interface-name extra_*_ports siblings that
        // MikroTikProvisioningService actually reads and that
        // routerProvisioningSettings() reverse-derives the numeric fields
        // FROM on every edit-open. Clearing a port here left its string
        // sibling stale -- RouterManagementService::derivePortInterfaceNames()
        // only ever SETS a string field when its numeric counterpart is
        // non-empty, it never clears one back to blank when the number
        // becomes blank -- so the very next time the wizard reopened, the
        // stale string field resurrected the "removed" port right back.
        // Writing both representations here, at the one point where "the
        // admin explicitly cleared this" is unambiguous, closes that gap.
        // Safe to blank unconditionally for these plural fields specifically
        // (portNumbersFromInterfaceList('') returns [], not null) -- unlike
        // the four singular roles above, blanking THEIR string siblings the
        // same way would make portNumberFromInterfaceName() return null and
        // force the router into advanced mode on next edit, a worse
        // regression than the one being fixed here, so those are left as-is.
        $this->provisioning_settings['extra_trunk_port_numbers'] = implode(',', array_slice($trunk, 1));
        $this->provisioning_settings['extra_trunk_ports'] = implode(',', array_map(
            RouterPortLayout::interfaceName(...), array_slice($trunk, 1)
        ));

        foreach (['extra_mgmt', 'extra_hotspot', 'extra_staff', 'extra_pos', 'extra_pppoe', 'extra_lan'] as $key) {
            $this->provisioning_settings["{$key}_port_numbers"] = implode(',', $assignments[$key]);
            $this->provisioning_settings["{$key}_ports"] = implode(',', array_map(
                RouterPortLayout::interfaceName(...), $assignments[$key]
            ));
        }
    }

    public function setPreset(string $field, string $value): void
    {
        if ($field !== 'wireguard_internal_ip') {
            return;
        }

        $this->wireguard_internal_ip = $value;
    }

    public function setRouterLayoutPreset(string $preset): void
    {
        $settings = match ($preset) {
            'small_ap_24' => [
                'profile' => 'small_hotspot',
                'download_limit' => '80M',
                'upload_limit' => '15M',
                'hotspot_gateway' => '10.5.50.1/24',
                'hotspot_network' => '10.5.50.0/24',
                'hotspot_pool' => '10.5.50.10-10.5.50.250',
                'enable_pos' => true,
                'enable_pppoe' => false,
                'enable_realtime_qos' => true,
            ],
            default => [
                'profile' => 'starlink_plaza',
                'download_limit' => '120M',
                'upload_limit' => '20M',
                'hotspot_gateway' => '10.5.50.1/23',
                'hotspot_network' => '10.5.50.0/23',
                'hotspot_pool' => '10.5.50.10-10.5.51.250',
                'enable_pos' => true,
                'enable_pppoe' => true,
                'enable_realtime_qos' => true,
            ],
        };

        $this->provisioning_settings = array_replace($this->provisioning_settings, $settings);
    }

    public function setHotspotIpSize(string $size): void
    {
        $settings = match ($size) {
            '22' => [
                'hotspot_gateway' => '10.5.48.1/22',
                'hotspot_network' => '10.5.48.0/22',
                'hotspot_pool' => '10.5.48.10-10.5.51.250',
            ],
            '24' => [
                'hotspot_gateway' => '10.5.50.1/24',
                'hotspot_network' => '10.5.50.0/24',
                'hotspot_pool' => '10.5.50.10-10.5.50.250',
            ],
            default => [
                'hotspot_gateway' => '10.5.50.1/23',
                'hotspot_network' => '10.5.50.0/23',
                'hotspot_pool' => '10.5.50.10-10.5.51.250',
            ],
        };

        $this->provisioning_settings = array_replace($this->provisioning_settings, $settings);
    }

    public function save(RouterManagementService $routers): void
    {
        $router = $this->editingRouterId
            ? Router::findOrFail($this->editingRouterId)
            : null;

        // Blank optional inputs bind as "" from HTML, not null -- normalize before
        // validating so `nullable` short-circuits `integer`/etc. on an intentionally
        // empty field instead of failing validation.
        $this->wireguard_endpoint_override_host = $this->wireguard_endpoint_override_host !== '' ? $this->wireguard_endpoint_override_host : null;
        $this->wireguard_endpoint_override_port = $this->wireguard_endpoint_override_port !== '' ? $this->wireguard_endpoint_override_port : null;

        $data = $this->validate($routers->rules(auth()->user(), $router, $this->provisioning_settings));

        if ($router) {
            $routers->update($router, $data, auth()->user());
            $this->savedMessage = __('Router updated and synced to RADIUS nas.');
        } else {
            $routers->create($data, auth()->user());
            $this->savedMessage = __('Router created and synced to RADIUS nas.');
        }

        $this->showFormModal = false;
        $this->resetForm();
        $this->resetPage();
    }

    public function confirmDelete(int $routerId): void
    {
        $router = Router::findOrFail($routerId);
        TenantAccess::assertRouter($router, auth()->user());

        $this->deletingRouterId = $router->id;
        $this->showDeleteModal = true;
    }

    public function delete(RouterManagementService $routers): void
    {
        if (! $this->deletingRouterId) {
            return;
        }

        $routers->delete(Router::findOrFail($this->deletingRouterId), auth()->user());

        $this->showDeleteModal = false;
        $this->deletingRouterId = null;
        $this->savedMessage = __('Router archived. You can restore it from the Archived filter.');
        $this->resetPage();
    }

    public function restore(int $routerId, RouterManagementService $routers): void
    {
        $router = Router::onlyTrashed()->findOrFail($routerId);

        try {
            $routers->restore($router, auth()->user());
        } catch (ValidationException $exception) {
            $this->addError('restore', collect($exception->errors())->flatten()->first() ?? 'Could not restore this router.');

            return;
        }

        $this->savedMessage = __('Router ":name" restored.', ['name' => $router->name]);
        $this->status = '';
        $this->resetPage();
    }

    public function clearFilters(): void
    {
        $this->reset(['search', 'status']);
        $this->resetPage();
    }

    protected function sortableColumns(): array
    {
        return ['created_at', 'name', 'is_online'];
    }

    public function render(RadiusAccountingStats $radiusStats, MikroTikProvisioningService $mikroTik)
    {
        $this->validateOnlyFilters();

        $user = auth()->user();
        $radiusStats->refreshRouterHealth(TenantAccess::scopeRouters(Router::with('shop.tenant'), $user)->get());

        $routers = TenantAccess::scopeRouters(Router::with('shop.tenant'), $user)
            ->when($this->search, function ($query): void {
                $query->where(function ($query): void {
                    $query
                        ->where('name', 'like', "%{$this->search}%")
                        ->orWhere('nas_identifier', 'like', "%{$this->search}%")
                        ->orWhere('wireguard_internal_ip', 'like', "%{$this->search}%")
                        ->orWhereHas('shop', fn ($shop) => $shop->where('name', 'like', "%{$this->search}%"));
                });
            })
            ->when($this->status === 'online', fn ($query) => $query->where('is_online', true))
            ->when($this->status === 'offline', fn ($query) => $query->where('is_online', false))
            ->when($this->status === 'archived', fn ($query) => $query->onlyTrashed())
            ->orderBy($this->sortBy, $this->sortDirection)
            ->paginate(15);

        return view('livewire.admin.routers-index', [
            'routers' => $routers,
            'shops' => $this->shops(),
            'infrastructureProfiles' => $mikroTik->infrastructureProfiles(),
            'billingUsage' => $this->editingRouterId ? null : BillingPlanLimits::usageSummary($user, 'routers'),
            'planFeatures' => [
                'lan' => BillingPlanLimits::planSupportsFeature($user, 'lan'),
                'staff_wifi' => BillingPlanLimits::planSupportsFeature($user, 'staff_wifi'),
                'pos' => BillingPlanLimits::planSupportsFeature($user, 'pos'),
                'pppoe' => BillingPlanLimits::planSupportsFeature($user, 'pppoe'),
                'anti_tethering' => BillingPlanLimits::planSupportsFeature($user, 'anti_tethering'),
            ],
            'deletingRouter' => $this->deletingRouterId ? Router::find($this->deletingRouterId) : null,
            'archiveRetentionDays' => (int) config('hotspot.router_archive_retention_days', 30),
            'localWireguardEndpointHost' => config('services.wireguard.local_endpoint_host'),
            'defaultWireguardEndpointHost' => config('services.wireguard.endpoint_host'),
            'defaultWireguardEndpointPort' => config('services.wireguard.endpoint_port'),
            'zerotierIpPrefix' => config('services.zerotier.ip_prefix'),
        ]);
    }

    private function shops(): Collection
    {
        return TenantAccess::scopeShops(Shop::with('tenant'), auth()->user())
            ->orderBy('name')
            ->get();
    }

    private function resetForm(): void
    {
        $this->reset([
            'editingRouterId',
            'shop_id',
            'name',
            'nas_identifier',
            'wireguard_internal_ip',
            'shared_secret',
            'wireguard_public_key',
            'wireguard_endpoint_override_host',
            'wireguard_endpoint_override_port',
            'zerotier_node_id',
            'zerotier_ip',
            'provisioning_settings',
            'detectedHardware',
            'detectHardwareError',
        ]);
        $this->tunnel_mode = 'wireguard';
        $this->is_online = false;
        $this->step = 1;
        $this->provisioning_settings = array_merge(
            app(RouterManagementService::class)->defaultProvisioningSettings(),
            self::NEW_ROUTER_PORT_DEFAULTS,
            // enable_mgmt_wifi defaults to true (with a freshly-generated
            // password) for a genuinely new router -- direct request
            // 2026-12-10, after a real wired-management-port connectivity
            // issue on an L009 board (still unresolved: a confirmed
            // switch-chip hardware-offload quirk, hw=no did not fix it)
            // made clear a wireless fallback path to the management VLAN
            // is worth having by default, not something an admin has to
            // turn on by hand first. Harmless when enable_builtin_wifi
            // ends up off -- builtinWifiLines() gates its ENTIRE output on
            // that one toggle, so enable_mgmt_wifi/mgmt_wifi_password just
            // sit unused in that case, never generating any script output.
            // Password generated fresh here (can't be a class constant,
            // unlike NEW_ROUTER_PORT_DEFAULTS above) -- same Str::random()
            // convention RouterManagementService::suggestedSharedSecret()
            // already uses for other auto-generated secrets, shortened to
            // 16 characters since this one may need to be typed by hand on
            // a connecting device, unlike a shared secret that's only ever
            // copy-pasted into a script.
            [
                'enable_mgmt_wifi' => true,
                'mgmt_wifi_password' => Str::random(16),
            ]
        );

        $routers = app(RouterManagementService::class);
        $this->wireguard_internal_ip = $routers->suggestedWireguardInternalIp();
        $this->shared_secret = $routers->suggestedSharedSecret();

        $this->resetValidation();
    }

    /**
     * Loads an existing router's saved settings and, when possible, reverse-derives
     * wan1_port_number/wan2_port_number/trunk_port_number/pi_port_number from its
     * saved "etherN" interface-name strings so the port-picker dropdowns open
     * pre-selected. Every currently-seeded default is "etherN", so this succeeds
     * for the overwhelming majority of existing routers; if any of the four
     * doesn't cleanly parse (e.g. a manually-typed "sfp-sfpplus1"), the router
     * opens in advanced/raw-text mode instead of guessing wrong.
     */
    private function routerProvisioningSettings(Router $router): array
    {
        $settings = array_replace(
            app(RouterManagementService::class)->defaultProvisioningSettings($router->provisioning_settings['profile'] ?? null),
            (array) $router->provisioning_settings
        );

        if (($settings['ports_advanced_mode'] ?? false) === true) {
            return $settings;
        }

        $roleStringKeys = [
            'wan1_port_number' => 'wan1',
            'wan2_port_number' => 'wan2',
            'trunk_port_number' => 'trunk_port',
            'pi_port_number' => 'pi_port',
        ];

        // 2026-12-13: a router that's opted into skip_vlan_trunk/
        // skip_wired_mgmt_port genuinely has no interface name saved for
        // that one role -- without this, the loop below would treat a
        // blank trunk_port/pi_port exactly like a parse failure on any
        // OTHER role (a sign something's actually wrong) and force the
        // whole router into advanced mode on every edit-open, even though
        // nothing here needs guessing at.
        $skippedRoles = array_filter([
            'trunk_port_number' => (bool) ($settings['skip_vlan_trunk'] ?? false),
            'pi_port_number' => (bool) ($settings['skip_wired_mgmt_port'] ?? false),
        ]);

        $parsedPortNumbers = [];

        foreach ($roleStringKeys as $numberKey => $stringKey) {
            if (($skippedRoles[$numberKey] ?? false) && blank($settings[$stringKey] ?? null)) {
                continue;
            }

            $portNumber = RouterPortLayout::portNumberFromInterfaceName($settings[$stringKey] ?? null);

            if ($portNumber === null) {
                $settings['ports_advanced_mode'] = true;

                return $settings;
            }

            $parsedPortNumbers[$numberKey] = $portNumber;
        }

        $extraRoleStringKeys = [
            'extra_mgmt_port_numbers' => 'extra_mgmt_ports',
            'extra_trunk_port_numbers' => 'extra_trunk_ports',
            'extra_hotspot_port_numbers' => 'extra_hotspot_ports',
            'extra_staff_port_numbers' => 'extra_staff_ports',
            'extra_pos_port_numbers' => 'extra_pos_ports',
            'extra_pppoe_port_numbers' => 'extra_pppoe_ports',
            'extra_lan_port_numbers' => 'extra_lan_ports',
        ];

        $parsedExtraPortNumbers = [];
        $allExtraPortNumbers = [];

        foreach ($extraRoleStringKeys as $numberKey => $stringKey) {
            $portNumbers = RouterPortLayout::portNumbersFromInterfaceList($settings[$stringKey] ?? null);

            if ($portNumbers === null) {
                $settings['ports_advanced_mode'] = true;

                return $settings;
            }

            $parsedExtraPortNumbers[$numberKey] = implode(',', $portNumbers);
            $allExtraPortNumbers = array_merge($allExtraPortNumbers, $portNumbers);
        }

        $settings = array_merge($settings, $parsedPortNumbers, $parsedExtraPortNumbers);

        // Confirmed live 2026-09-23, twice: this used to unconditionally
        // overwrite port_count with (max role port number) + 2, discarding
        // whatever the admin had actually saved. A first fix changed the
        // overwrite into a "floor" (max($saved, $computed)) instead, but
        // that still won for most routers -- wan2_port_number defaults to
        // 8 (RouterManagementService::defaultProvisioningSettings()) and is
        // always included in this max() even when the router's second WAN
        // is disabled and that port number is functionally irrelevant, so
        // the "floor" was itself almost always >= 10 regardless of what was
        // actually saved. Only ever derive/override port_count here when
        // the router's OWN saved settings never explicitly had the key at
        // all (e.g. a router created before this field existed) -- any
        // router that has ever saved a real value, however small, now has
        // it trusted completely.
        if (! array_key_exists('port_count', (array) $router->provisioning_settings)) {
            $settings['port_count'] = max(array_merge($parsedPortNumbers, $allExtraPortNumbers)) + 2;
        }

        return $settings;
    }

    private function stepFields(int $step): array
    {
        return match ($step) {
            1 => [
                'shop_id', 'name', 'nas_identifier', 'wireguard_internal_ip',
                'shared_secret', 'wireguard_endpoint_override_host', 'wireguard_endpoint_override_port',
                'tunnel_mode', 'zerotier_node_id', 'zerotier_ip',
            ],
            2 => [
                'provisioning_settings.enable_builtin_wifi', 'provisioning_settings.enable_second_wan',
                'provisioning_settings.skip_vlan_trunk',
                'provisioning_settings.port_count', 'provisioning_settings.ports_advanced_mode',
                'provisioning_settings.wan1_port_number', 'provisioning_settings.wan2_port_number',
                'provisioning_settings.trunk_port_number', 'provisioning_settings.pi_port_number',
                'provisioning_settings.wan1', 'provisioning_settings.wan2',
                'provisioning_settings.trunk_port', 'provisioning_settings.pi_port',
                'provisioning_settings.extra_mgmt_port_numbers', 'provisioning_settings.extra_trunk_port_numbers',
                'provisioning_settings.extra_hotspot_port_numbers',
                'provisioning_settings.extra_staff_port_numbers', 'provisioning_settings.extra_pos_port_numbers',
                'provisioning_settings.extra_pppoe_port_numbers', 'provisioning_settings.extra_lan_port_numbers',
                'provisioning_settings.extra_mgmt_ports', 'provisioning_settings.extra_trunk_ports',
                'provisioning_settings.extra_hotspot_ports',
                'provisioning_settings.extra_staff_ports', 'provisioning_settings.extra_pos_ports',
                'provisioning_settings.extra_pppoe_ports', 'provisioning_settings.extra_lan_ports',
            ],
            3 => [
                'provisioning_settings.enable_staff', 'provisioning_settings.enable_pos',
                'provisioning_settings.enable_mgmt_wifi', 'provisioning_settings.enable_mgmt_mac_auth',
                'provisioning_settings.skip_wired_mgmt_port',
                'provisioning_settings.enable_pppoe', 'provisioning_settings.enable_lan',
                'provisioning_settings.enable_realtime_qos', 'provisioning_settings.download_limit',
                'provisioning_settings.upload_limit', 'provisioning_settings.builtin_wifi_interface',
                'provisioning_settings.staff_wifi_password', 'provisioning_settings.pos_wifi_password',
                'provisioning_settings.mgmt_wifi_password',
                'provisioning_settings.lan_download_limit', 'provisioning_settings.lan_upload_limit',
            ],
            4 => [
                'provisioning_settings.profile',
                'provisioning_settings.mgmt_vlan', 'provisioning_settings.hotspot_vlan',
                'provisioning_settings.staff_vlan', 'provisioning_settings.pppoe_vlan', 'provisioning_settings.pos_vlan',
                'provisioning_settings.lan_vlan',
                'provisioning_settings.mgmt_gateway', 'provisioning_settings.mgmt_network', 'provisioning_settings.mgmt_pool',
                'provisioning_settings.hotspot_gateway', 'provisioning_settings.hotspot_network', 'provisioning_settings.hotspot_pool',
                'provisioning_settings.staff_gateway', 'provisioning_settings.staff_network', 'provisioning_settings.staff_pool',
                'provisioning_settings.pos_gateway', 'provisioning_settings.pos_network', 'provisioning_settings.pos_pool',
                'provisioning_settings.pppoe_gateway', 'provisioning_settings.pppoe_network', 'provisioning_settings.pppoe_pool',
                'provisioning_settings.lan_gateway', 'provisioning_settings.lan_network', 'provisioning_settings.lan_pool',
                'provisioning_settings.route_lan_through_tunnel',
            ],
            default => [],
        };
    }

    private function validateOnlyFilters(): void
    {
        validator([
            'status' => $this->status ?: null,
        ], [
            'status' => ['nullable', Rule::in(['online', 'offline', 'archived'])],
        ])->validate();
    }
}
