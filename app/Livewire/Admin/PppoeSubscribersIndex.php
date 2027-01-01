<?php

namespace App\Livewire\Admin;

use App\Livewire\Concerns\SortsTable;
use App\Models\Package;
use App\Models\PppoeSubscriber;
use App\Models\Shop;
use App\Services\PppoeSubscriberManagementService;
use App\Services\PppoeSubscriberReportService;
use App\Support\DisplayTime;
use App\Support\TenantAccess;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;
use Livewire\Component;
use Livewire\WithPagination;

class PppoeSubscribersIndex extends Component
{
    use SortsTable, WithPagination;

    public string $search = '';

    public string $status = '';

    public string $sortBy = 'created_at';

    public string $sortDirection = 'desc';

    public bool $showFormModal = false;

    public bool $showDeleteModal = false;

    public bool $showInspectModal = false;

    public bool $showSetupNoteModal = false;

    public ?int $editingSubscriberId = null;

    public ?int $deletingSubscriberId = null;

    public ?int $selectedSubscriberId = null;

    public ?int $setupNoteSubscriberId = null;

    public string $shop_id = '';

    public string $package_id = '';

    public string $username = '';

    public string $password = '';

    public string $full_name = '';

    public string $phone = '';

    public string $email = '';

    public string $starts_at = '';

    public string $expires_at = '';

    public bool $is_active = true;

    public ?string $savedMessage = null;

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

    public function create(PppoeSubscriberManagementService $subscribers): void
    {
        $this->resetForm();
        $firstShop = $this->shops()->first();
        $this->shop_id = $firstShop ? (string) $firstShop->id : '';
        $this->username = $firstShop ? $subscribers->generateUsername($firstShop->name) : '';
        $this->password = $subscribers->generatePassword();
        $this->starts_at = DisplayTime::toInput(now());
        $this->showFormModal = true;
    }

    public function edit(int $subscriberId): void
    {
        $subscriber = PppoeSubscriber::with(['shop', 'package'])->findOrFail($subscriberId);
        TenantAccess::assertPppoeSubscriber($subscriber, auth()->user());

        $this->editingSubscriberId = $subscriber->id;
        $this->shop_id = (string) $subscriber->shop_id;
        $this->package_id = (string) $subscriber->package_id;
        $this->username = (string) $subscriber->username;
        $this->password = '';
        $this->full_name = (string) $subscriber->full_name;
        $this->phone = (string) $subscriber->phone;
        $this->email = (string) $subscriber->email;
        $this->starts_at = DisplayTime::toInput($subscriber->starts_at);
        $this->expires_at = DisplayTime::toInput($subscriber->expires_at);
        $this->is_active = (bool) $subscriber->is_active;
        $this->showFormModal = true;
    }

    public function save(PppoeSubscriberManagementService $subscribers): void
    {
        $subscriber = $this->editingSubscriberId ? PppoeSubscriber::findOrFail($this->editingSubscriberId) : null;
        $data = DisplayTime::formTimesToApp($this->validate($subscribers->rules(auth()->user(), $subscriber)), ['starts_at', 'expires_at']);

        if ($subscriber) {
            $subscribers->update($subscriber, $data, auth()->user());
            $this->savedMessage = __('PPPoE subscriber updated and synced to RADIUS.');
        } else {
            $subscribers->create($data, auth()->user());
            $this->savedMessage = __('PPPoE subscriber created and synced to RADIUS.');
        }

        $this->showFormModal = false;
        $this->resetForm();
        $this->resetPage();
    }

    public function confirmDelete(int $subscriberId): void
    {
        $subscriber = PppoeSubscriber::findOrFail($subscriberId);
        TenantAccess::assertPppoeSubscriber($subscriber, auth()->user());

        $this->deletingSubscriberId = $subscriber->id;
        $this->showDeleteModal = true;
    }

    public function delete(PppoeSubscriberManagementService $subscribers): void
    {
        if (! $this->deletingSubscriberId) {
            return;
        }

        $subscribers->delete(PppoeSubscriber::findOrFail($this->deletingSubscriberId), auth()->user());

        $this->showDeleteModal = false;
        $this->deletingSubscriberId = null;
        $this->savedMessage = __('PPPoE subscriber removed from RADIUS.');
    }

    public function renew(int $subscriberId, PppoeSubscriberManagementService $subscribers): void
    {
        $subscriber = PppoeSubscriber::with('package')->findOrFail($subscriberId);
        $subscribers->renew($subscriber, auth()->user());

        $this->savedMessage = __('PPPoE subscriber renewed and synced to RADIUS.');
    }

    public function sync(int $subscriberId, PppoeSubscriberManagementService $subscribers): void
    {
        $subscriber = PppoeSubscriber::with('package')->findOrFail($subscriberId);
        $subscribers->sync($subscriber, auth()->user());

        $this->savedMessage = __('PPPoE subscriber synced to RADIUS.');
    }

    public function syncUnsynced(PppoeSubscriberManagementService $subscribers): void
    {
        $query = TenantAccess::scopePppoeSubscribers(PppoeSubscriber::with('package'), auth()->user())
            ->whereNull('last_provisioned_at');
        $syncedCount = 0;

        $query->chunkById(100, function ($chunk) use ($subscribers, &$syncedCount): void {
            foreach ($chunk as $subscriber) {
                $subscribers->sync($subscriber, auth()->user());
                $syncedCount++;
            }
        });

        $this->savedMessage = $syncedCount.' PPPoE '.str('subscriber')->plural($syncedCount).' synced to RADIUS.';
        $this->resetPage();
    }

    public function inspect(int $subscriberId): void
    {
        $subscriber = PppoeSubscriber::with(['shop.tenant', 'package'])->findOrFail($subscriberId);
        TenantAccess::assertPppoeSubscriber($subscriber, auth()->user());

        $this->selectedSubscriberId = $subscriber->id;
        $this->showInspectModal = true;
    }

    public function closeInspect(): void
    {
        $this->showInspectModal = false;
        $this->selectedSubscriberId = null;
    }

    public function setupNote(int $subscriberId): void
    {
        $subscriber = PppoeSubscriber::with(['shop.tenant', 'package'])->findOrFail($subscriberId);
        TenantAccess::assertPppoeSubscriber($subscriber, auth()->user());

        $this->setupNoteSubscriberId = $subscriber->id;
        $this->showSetupNoteModal = true;
    }

    public function closeSetupNote(): void
    {
        $this->showSetupNoteModal = false;
        $this->setupNoteSubscriberId = null;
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

    public function render(PppoeSubscriberReportService $reports)
    {
        $this->validateOnlyFilters();

        $query = TenantAccess::scopePppoeSubscribers(PppoeSubscriber::with(['shop.tenant', 'package']), auth()->user())
            ->when($this->search, function ($query): void {
                $query->where(function ($query): void {
                    $query
                        ->where('username', 'like', "%{$this->search}%")
                        ->orWhere('full_name', 'like', "%{$this->search}%")
                        ->orWhere('phone', 'like', "%{$this->search}%")
                        ->orWhere('email', 'like', "%{$this->search}%")
                        ->orWhereHas('shop', fn ($shop) => $shop->where('name', 'like', "%{$this->search}%"));
                });
            });

        $summary = $this->summary(clone $query);

        $query
            ->when($this->status === 'active', fn ($query) => $query->where('is_active', true)->where(fn ($query) => $query->whereNull('expires_at')->orWhere('expires_at', '>', now())))
            ->when($this->status === 'expiring_soon', fn ($query) => $query->where('is_active', true)->whereBetween('expires_at', [now(), now()->addDays(7)]))
            ->when($this->status === 'expired', fn ($query) => $query->whereNotNull('expires_at')->where('expires_at', '<=', now()))
            ->when($this->status === 'disabled', fn ($query) => $query->where('is_active', false))
            ->when($this->status === 'unsynced', fn ($query) => $query->whereNull('last_provisioned_at'));

        $subscribers = $query->orderBy($this->sortBy, $this->sortDirection)->paginate(15);
        $reports->attachUsage($subscribers->getCollection());

        return view('livewire.admin.pppoe-subscribers-index', [
            'subscribers' => $subscribers,
            'summary' => $summary,
            'shops' => $this->shops(),
            'packages' => $this->packages(),
            'deletingSubscriber' => $this->deletingSubscriberId ? PppoeSubscriber::find($this->deletingSubscriberId) : null,
            'selectedSubscriber' => $this->selectedSubscriber($reports),
            'setupNoteSubscriber' => $this->setupNoteSubscriber(),
        ]);
    }

    private function selectedSubscriber(PppoeSubscriberReportService $reports): ?PppoeSubscriber
    {
        if (! $this->selectedSubscriberId) {
            return null;
        }

        $subscriber = PppoeSubscriber::with(['shop.tenant', 'package', 'payments' => fn ($query) => $query->latest('paid_at')])->find($this->selectedSubscriberId);

        if (! $subscriber) {
            return null;
        }

        TenantAccess::assertPppoeSubscriber($subscriber, auth()->user());
        $reports->attachUsage(collect([$subscriber]));
        $subscriber->setAttribute('radius_sessions', $reports->sessionsFor($subscriber));

        return $subscriber;
    }

    private function summary($query): array
    {
        return [
            'total' => (clone $query)->count(),
            'active' => (clone $query)
                ->where('is_active', true)
                ->where(fn ($query) => $query->whereNull('expires_at')->orWhere('expires_at', '>', now()))
                ->count(),
            'expiring_soon' => (clone $query)
                ->where('is_active', true)
                ->whereBetween('expires_at', [now(), now()->addDays(7)])
                ->count(),
            'expired' => (clone $query)
                ->whereNotNull('expires_at')
                ->where('expires_at', '<=', now())
                ->count(),
            'disabled' => (clone $query)->where('is_active', false)->count(),
            'unsynced' => (clone $query)->whereNull('last_provisioned_at')->count(),
        ];
    }

    private function setupNoteSubscriber(): ?PppoeSubscriber
    {
        if (! $this->setupNoteSubscriberId) {
            return null;
        }

        $subscriber = PppoeSubscriber::with(['shop.tenant', 'package'])->find($this->setupNoteSubscriberId);

        if (! $subscriber) {
            return null;
        }

        TenantAccess::assertPppoeSubscriber($subscriber, auth()->user());

        return $subscriber;
    }

    private function shops(): Collection
    {
        return TenantAccess::scopeShops(Shop::with('tenant'), auth()->user())->orderBy('name')->get();
    }

    private function packages(): Collection
    {
        $query = TenantAccess::scopePackages(Package::with('shop.tenant'), auth()->user())
            ->where('is_active', true)
            ->whereIn('service_type', ['pppoe', 'both'])
            ->orderBy('name');

        if ($this->shop_id) {
            $query->where('shop_id', $this->shop_id);
        }

        return $query->get();
    }

    private function resetForm(): void
    {
        $this->reset([
            'editingSubscriberId',
            'shop_id',
            'package_id',
            'username',
            'password',
            'full_name',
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
            'status' => ['nullable', Rule::in(['active', 'expiring_soon', 'expired', 'disabled', 'unsynced'])],
        ])->validate();
    }
}
