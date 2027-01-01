<?php

namespace App\Livewire\Admin;

use App\Models\Package;
use App\Models\Router;
use App\Models\TrustedWifiDevice;
use App\Services\PosDeviceManagementService;
use App\Services\RouterOsConnectionService;
use App\Services\TrustedWifiDeviceManagementService;
use App\Support\RouterNetworkClients;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Component;

class RouterConnectedDevices extends Component
{
    #[Locked]
    public int $routerId;

    public string $network = 'mgmt';

    public array $leases = [];

    /** MACs on the current network that aren't registered yet (normalized). */
    public array $unregisteredMacs = [];

    public ?string $error = null;

    public bool $hasLoaded = false;

    public ?string $statusMessage = null;

    // "Register as POS device" form (2026-12-30): a POS device needs a plan,
    // so unlike trusted Wi-Fi it can't be a one-click register.
    public bool $showPosModal = false;

    public string $posMac = '';

    public string $posName = '';

    public ?int $posPackageId = null;

    public function mount(Router $router): void
    {
        $this->routerId = $router->id;
    }

    public function updatedNetwork(): void
    {
        $this->hasLoaded = false;
        $this->leases = [];
        $this->unregisteredMacs = [];
        $this->error = null;
    }

    public function refresh(RouterOsConnectionService $routerOs, RouterNetworkClients $networkClients): void
    {
        $router = Router::find($this->routerId);

        if (! $router) {
            return;
        }

        $this->hasLoaded = true;
        $result = $routerOs->dhcpLeases($router, 'dhcp-'.$this->network);

        if (! $result['success']) {
            $this->error = $result['error'];
            $this->leases = [];
            $this->unregisteredMacs = [];

            return;
        }

        $this->error = null;
        $this->leases = $result['leases'];
        $this->unregisteredMacs = collect($networkClients->unregisteredLeases($router, $this->network, $result['leases']))
            ->pluck('mac_address')
            ->all();
    }

    public function registerAsTrusted(string $macAddress, string $hostname, TrustedWifiDeviceManagementService $devices): void
    {
        $router = Router::find($this->routerId);

        if (! $router || ! in_array($this->network, [TrustedWifiDevice::NETWORK_MGMT, TrustedWifiDevice::NETWORK_STAFF], true)) {
            return;
        }

        $devices->create([
            'shop_id' => $router->shop_id,
            'network' => $this->network,
            'device_name' => $hostname !== '' ? $hostname : 'Unnamed device',
            'mac_address' => $macAddress,
            'is_active' => true,
        ], auth()->user());

        $this->markRegistered($macAddress);
        $this->statusMessage = __('Device registered as trusted. Re-run the router script (or reapply Wi-Fi access control) to actually enforce it -- registering alone does not block or allow traffic yet.');
    }

    public function openPosRegister(string $macAddress, string $hostname): void
    {
        $this->resetErrorBag();
        $this->posMac = $macAddress;
        $this->posName = $hostname;
        $this->posPackageId = $this->posPackages()->first()?->id;
        $this->showPosModal = true;
    }

    public function registerAsPos(PosDeviceManagementService $devices): void
    {
        $router = Router::find($this->routerId);

        if (! $router || $this->network !== 'pos') {
            return;
        }

        $data = [
            'shop_id' => $router->shop_id,
            'package_id' => $this->posPackageId,
            'device_name' => trim($this->posName) !== '' ? trim($this->posName) : 'POS device',
            'mac_address' => $this->posMac,
            'is_active' => true,
        ];

        try {
            validator($data, $devices->rules(auth()->user()))->validate();
        } catch (ValidationException $e) {
            $this->setErrorBag($e->validator->errors());

            return;
        }

        $devices->create($data, auth()->user());

        $this->markRegistered($this->posMac);
        $this->showPosModal = false;
        $this->statusMessage = __('POS device registered. It gets internet access the next time it reconnects.');
    }

    private function markRegistered(string $macAddress): void
    {
        $normalized = strtoupper($macAddress);
        $this->unregisteredMacs = array_values(array_filter(
            $this->unregisteredMacs,
            fn (string $mac) => $mac !== $normalized,
        ));
    }

    private function posPackages()
    {
        $router = Router::find($this->routerId);

        return Package::query()
            ->where('shop_id', $router?->shop_id)
            ->where('is_active', true)
            ->whereIn('service_type', ['hotspot', 'both'])
            ->orderBy('name')
            ->get();
    }

    public function render()
    {
        return view('livewire.admin.router-connected-devices', [
            'posPackages' => $this->network === 'pos' ? $this->posPackages() : collect(),
        ]);
    }
}
