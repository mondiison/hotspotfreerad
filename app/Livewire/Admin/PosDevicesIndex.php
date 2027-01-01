<?php

namespace App\Livewire\Admin;

use App\Livewire\Concerns\SortsTable;
use App\Models\Package;
use App\Models\PosDevice;
use App\Models\Shop;
use App\Services\PosDeviceManagementService;
use App\Support\DisplayTime;
use App\Support\PosConnectionStatus;
use App\Support\TenantAccess;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;
use Livewire\Component;
use Livewire\WithPagination;

class PosDevicesIndex extends Component
{
    use SortsTable, WithPagination;

    public string $search = '';

    public string $status = '';

    public string $sortBy = 'created_at';

    public string $sortDirection = 'desc';

    public bool $showFormModal = false;

    public bool $showDeleteModal = false;

    public ?int $editingDeviceId = null;

    public ?int $deletingDeviceId = null;

    public string $shop_id = '';

    public string $package_id = '';

    public string $device_name = '';

    public string $mac_address = '';

    public string $owner_name = '';

    public string $phone = '';

    public string $email = '';

    public string $starts_at = '';

    public string $expires_at = '';

    public bool $is_active = true;

    public ?string $savedMessage = null;

    /** The device whose renewal history modal is open. */
    public ?int $historyDeviceId = null;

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
    }

    public function updated($property): void
    {
        if (in_array($property, ['search', 'status'], true)) {
            $this->resetPage();
        }
    }

    public function updatedShopId(): void
    {
        $this->package_id = '';
    }

    /**
     * Reactively derives "Expires at" from the selected package's own
     * uptime duration, the same starts_at + limit_uptime_seconds math
     * PosDeviceManagementService::normalize() already falls back to when
     * expires_at is left blank -- this just makes that calculation visible
     * and automatic in the form instead of a silent default an admin has
     * to discover by leaving the field empty. Still a plain input
     * afterward, so a custom expiry can be typed in to override it.
     */
    public function updatedPackageId(): void
    {
        $this->recalculateExpiry();
    }

    public function updatedStartsAt(): void
    {
        $this->recalculateExpiry();
    }

    private function recalculateExpiry(): void
    {
        if (blank($this->package_id)) {
            return;
        }

        $package = Package::find($this->package_id);

        if (! $package) {
            return;
        }

        $startsAt = filled($this->starts_at) ? Carbon::parse($this->starts_at) : DisplayTime::now();

        $this->expires_at = $startsAt->copy()->addSeconds((int) $package->limit_uptime_seconds)->format('Y-m-d\TH:i');
    }

    public function create(): void
    {
        $this->resetForm();
        $firstShop = $this->shops()->first();
        $this->shop_id = $firstShop ? (string) $firstShop->id : '';
        $this->starts_at = DisplayTime::toInput(now());
        $this->showFormModal = true;
    }

    public function edit(int $deviceId): void
    {
        $device = PosDevice::with(['shop', 'package'])->findOrFail($deviceId);
        TenantAccess::assertPosDevice($device, auth()->user());

        $this->editingDeviceId = $device->id;
        $this->shop_id = (string) $device->shop_id;
        $this->package_id = (string) $device->package_id;
        $this->device_name = (string) $device->device_name;
        $this->mac_address = (string) $device->mac_address;
        $this->owner_name = (string) $device->owner_name;
        $this->phone = (string) $device->phone;
        $this->email = (string) $device->email;
        $this->starts_at = DisplayTime::toInput($device->starts_at);
        $this->expires_at = DisplayTime::toInput($device->expires_at);
        $this->is_active = (bool) $device->is_active;
        $this->showFormModal = true;
    }

    public function save(PosDeviceManagementService $devices): void
    {
        $device = $this->editingDeviceId ? PosDevice::findOrFail($this->editingDeviceId) : null;
        $data = DisplayTime::formTimesToApp($this->validate($devices->rules(auth()->user(), $device)), ['starts_at', 'expires_at']);

        if ($device) {
            $devices->update($device, $data, auth()->user());
            $this->savedMessage = __('POS device updated and synced to RADIUS.');
        } else {
            $created = $devices->create($data, auth()->user());
            $created->loadMissing('package');
            $this->savedMessage = __('POS device registered and synced to RADIUS. Payment of :amount recorded.', ['amount' => $created->package->currency.' '.number_format((float) $created->package->price, 2)]);
        }

        $this->showFormModal = false;
        $this->resetForm();
        $this->resetPage();
    }

    public function renew(int $deviceId, PosDeviceManagementService $devices): void
    {
        $device = PosDevice::with('package')->findOrFail($deviceId);
        $renewed = $devices->renew($device, auth()->user());
        $renewed->loadMissing('package');

        $this->savedMessage = __('POS access renewed and synced to RADIUS. Payment of :amount recorded.', ['amount' => $renewed->package->currency.' '.number_format((float) $renewed->package->price, 2)]);
    }

    public function sync(int $deviceId, PosDeviceManagementService $devices): void
    {
        $device = PosDevice::with('package')->findOrFail($deviceId);
        $devices->sync($device, auth()->user());

        $this->savedMessage = __('POS device synced to RADIUS.');
    }

    public function openHistory(int $deviceId): void
    {
        $device = PosDevice::findOrFail($deviceId);
        TenantAccess::assertPosDevice($device, auth()->user());

        $this->historyDeviceId = $device->id;
    }

    public function closeHistory(): void
    {
        $this->historyDeviceId = null;
    }

    public function confirmDelete(int $deviceId): void
    {
        $device = PosDevice::findOrFail($deviceId);
        TenantAccess::assertPosDevice($device, auth()->user());

        $this->deletingDeviceId = $device->id;
        $this->showDeleteModal = true;
    }

    public function delete(PosDeviceManagementService $devices): void
    {
        if (! $this->deletingDeviceId) {
            return;
        }

        $devices->delete(PosDevice::findOrFail($this->deletingDeviceId), auth()->user());

        $this->showDeleteModal = false;
        $this->deletingDeviceId = null;
        $this->savedMessage = __('POS device removed from RADIUS.');
    }

    public function clearFilters(): void
    {
        $this->reset(['search', 'status']);
        $this->resetPage();
    }

    protected function sortableColumns(): array
    {
        return ['created_at', 'expires_at'];
    }

    public function render()
    {
        $this->validateOnlyFilters();

        $query = TenantAccess::scopePosDevices(PosDevice::with(['shop.tenant', 'package', 'latestPayment'])->withCount('payments'), auth()->user())
            ->when($this->search, function ($query): void {
                $query->where(function ($query): void {
                    $query
                        ->where('device_name', 'like', "%{$this->search}%")
                        ->orWhere('mac_address', 'like', "%{$this->search}%")
                        ->orWhere('owner_name', 'like', "%{$this->search}%")
                        ->orWhere('phone', 'like', "%{$this->search}%")
                        ->orWhereHas('shop', fn ($shop) => $shop->where('name', 'like', "%{$this->search}%"));
                });
            });

        $summary = $this->summary(clone $query);

        $query
            ->when($this->status === 'active', fn ($query) => $query->where('is_active', true)->where(fn ($query) => $query->whereNull('expires_at')->orWhere('expires_at', '>', now())))
            ->when($this->status === 'expiring_soon', fn ($query) => $query->where('is_active', true)->whereBetween('expires_at', [now(), now()->addDays(7)]))
            ->when($this->status === 'expired', fn ($query) => $query->whereNotNull('expires_at')->where('expires_at', '<=', now()))
            ->when($this->status === 'disabled', fn ($query) => $query->where('is_active', false))
            ->when($this->status === 'unsynced', fn ($query) => $query->whereNull('last_provisioned_at'))
            ->when($this->status === 'online', fn ($query) => PosConnectionStatus::scopeOnline($query));

        $devices = $query->orderBy($this->sortBy, $this->sortDirection)->paginate(15);
        $historyDevice = $this->historyDeviceId
            ? TenantAccess::scopePosDevices(PosDevice::with(['package', 'payments' => fn ($payments) => $payments->with('package')->latest('paid_at')]), auth()->user())->find($this->historyDeviceId)
            : null;

        return view('livewire.admin.pos-devices-index', [
            'devices' => $devices,
            'onlineSince' => PosConnectionStatus::onlineSince($devices->pluck('mac_address')),
            'historyDevice' => $historyDevice,
            'summary' => $summary,
            'shops' => $this->shops(),
            'packages' => $this->packages(),
            'deletingDevice' => $this->deletingDeviceId ? PosDevice::find($this->deletingDeviceId) : null,
        ]);
    }

    private function summary($query): array
    {
        return [
            'total' => (clone $query)->count(),
            'online' => PosConnectionStatus::scopeOnline(clone $query)->count(),
            'active' => (clone $query)->where('is_active', true)->where(fn ($query) => $query->whereNull('expires_at')->orWhere('expires_at', '>', now()))->count(),
            'expiring_soon' => (clone $query)->where('is_active', true)->whereBetween('expires_at', [now(), now()->addDays(7)])->count(),
            'expired' => (clone $query)->whereNotNull('expires_at')->where('expires_at', '<=', now())->count(),
            'disabled' => (clone $query)->where('is_active', false)->count(),
            'unsynced' => (clone $query)->whereNull('last_provisioned_at')->count(),
        ];
    }

    private function shops(): Collection
    {
        return TenantAccess::scopeShops(Shop::with('tenant'), auth()->user())->orderBy('name')->get();
    }

    private function packages(): Collection
    {
        $query = TenantAccess::scopePackages(Package::with('shop.tenant'), auth()->user())
            ->where('is_active', true)
            ->whereIn('service_type', ['hotspot', 'both'])
            ->orderBy('name');

        if ($this->shop_id) {
            $query->where('shop_id', $this->shop_id);
        }

        return $query->get();
    }

    private function resetForm(): void
    {
        $this->reset([
            'editingDeviceId',
            'shop_id',
            'package_id',
            'device_name',
            'mac_address',
            'owner_name',
            'phone',
            'email',
            'starts_at',
            'expires_at',
            'is_active',
        ]);
        $this->is_active = true;
        $this->resetValidation();
    }

    private function validateOnlyFilters(): void
    {
        validator([
            'status' => $this->status ?: null,
        ], [
            'status' => ['nullable', Rule::in(['online', 'active', 'expiring_soon', 'expired', 'disabled', 'unsynced'])],
        ])->validate();
    }
}
