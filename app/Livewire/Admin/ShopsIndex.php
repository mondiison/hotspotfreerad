<?php

namespace App\Livewire\Admin;

use App\Livewire\Concerns\SortsTable;
use App\Models\Shop;
use App\Models\Tenant;
use App\Services\ShopManagementService;
use App\Support\BillingPlanLimits;
use App\Support\TenantAccess;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;
use Livewire\Component;
use Livewire\WithPagination;

class ShopsIndex extends Component
{
    use SortsTable, WithPagination;

    public string $search = '';

    public string $status = '';

    public string $payments = '';

    public string $sortBy = 'created_at';

    public string $sortDirection = 'desc';

    public bool $showFormModal = false;

    public bool $showDeleteModal = false;

    public ?int $editingShopId = null;

    public ?int $deletingShopId = null;

    public string $tenant_id = '';

    public string $name = '';

    public string $location_city = '';

    public string $contact_phone = '';

    public string $portal_locale = '';

    public bool $is_active = true;

    public bool $online_payments_enabled = true;

    public bool $allow_test_access = false;

    public bool $auto_recover_mac_changes = false;

    public bool $collect_customer_phone = false;

    public bool $collect_customer_email = false;

    public bool $require_customer_phone = false;

    public bool $pppoe_expiry_reminders_enabled = false;

    public bool $trial_enabled = false;

    public int $trial_duration_minutes = 15;

    public int $trial_max_uses_per_day = 1;

    public string $trial_speed_limit_profile = '1M/1M';

    public ?string $savedMessage = null;

    protected $queryString = [
        'search' => ['except' => ''],
        'status' => ['except' => ''],
        'payments' => ['except' => ''],
        'sortBy' => ['except' => 'created_at'],
        'sortDirection' => ['except' => 'desc'],
    ];

    public function mount(array $filters = []): void
    {
        $this->search = (string) ($filters['search'] ?? '');
        $this->status = (string) ($filters['status'] ?? '');
        $this->payments = (string) ($filters['payments'] ?? '');
    }

    public function updated($property): void
    {
        if (in_array($property, ['search', 'status', 'payments'], true)) {
            $this->resetPage();
        }
    }

    public function create(): void
    {
        $this->resetForm();
        $this->tenant_id = (string) (auth()->user()->isSuperAdmin() ? '' : auth()->user()->tenant_id);
        $this->showFormModal = true;
    }

    public function edit(int $shopId): void
    {
        $shop = Shop::findOrFail($shopId);
        TenantAccess::assertShop($shop, auth()->user());

        $this->editingShopId = $shop->id;
        $this->tenant_id = (string) $shop->tenant_id;
        $this->name = (string) $shop->name;
        $this->location_city = (string) $shop->location_city;
        $this->contact_phone = (string) $shop->contact_phone;
        $this->portal_locale = (string) $shop->portal_locale;
        $this->is_active = (bool) $shop->is_active;
        $this->online_payments_enabled = (bool) ($shop->online_payments_enabled ?? true);
        $this->allow_test_access = (bool) $shop->allow_test_access;
        $this->auto_recover_mac_changes = (bool) $shop->auto_recover_mac_changes;
        $this->collect_customer_phone = (bool) $shop->collect_customer_phone;
        $this->collect_customer_email = (bool) $shop->collect_customer_email;
        $this->require_customer_phone = (bool) $shop->require_customer_phone;
        $this->pppoe_expiry_reminders_enabled = (bool) $shop->pppoe_expiry_reminders_enabled;
        $this->trial_enabled = (bool) $shop->trial_enabled;
        $this->trial_duration_minutes = (int) $shop->trial_duration_minutes;
        $this->trial_max_uses_per_day = (int) $shop->trial_max_uses_per_day;
        $this->trial_speed_limit_profile = (string) $shop->trial_speed_limit_profile;
        $this->savedMessage = null;
        $this->showFormModal = true;
    }

    public function save(ShopManagementService $shops): void
    {
        $data = $this->validate($shops->rules());

        if ($this->editingShopId) {
            $shops->update(Shop::findOrFail($this->editingShopId), $data, auth()->user());
            $this->savedMessage = __('Shop updated.');
        } else {
            $shops->create($data, auth()->user());
            $this->savedMessage = __('Shop created.');
        }

        $this->showFormModal = false;
        $this->resetForm();
        $this->resetPage();
    }

    public function confirmDelete(int $shopId): void
    {
        $shop = Shop::findOrFail($shopId);
        TenantAccess::assertShop($shop, auth()->user());

        $this->deletingShopId = $shop->id;
        $this->showDeleteModal = true;
    }

    public function delete(ShopManagementService $shops): void
    {
        if (! $this->deletingShopId) {
            return;
        }

        $shops->delete(Shop::findOrFail($this->deletingShopId), auth()->user());

        $this->showDeleteModal = false;
        $this->deletingShopId = null;
        $this->savedMessage = __('Shop deleted.');
        $this->resetPage();
    }

    public function clearFilters(): void
    {
        $this->reset(['search', 'status', 'payments']);
        $this->resetPage();
    }

    protected function sortableColumns(): array
    {
        return ['created_at', 'name', 'location_city'];
    }

    public function render()
    {
        $this->validateOnlyFilters();

        $user = auth()->user();

        $shops = TenantAccess::scopeShops(Shop::with('tenant')->withCount(['routers', 'packages']), $user)
            ->when($this->search, function ($query): void {
                $query->where(function ($query): void {
                    $query
                        ->where('name', 'like', "%{$this->search}%")
                        ->orWhere('location_city', 'like', "%{$this->search}%")
                        ->orWhereHas('tenant', fn ($tenant) => $tenant->where('company_name', 'like', "%{$this->search}%"));
                });
            })
            ->when($this->status === 'active', fn ($query) => $query->where('is_active', true))
            ->when($this->status === 'inactive', fn ($query) => $query->where('is_active', false))
            ->when($this->payments === 'configured', fn ($query) => $query
                ->whereNotNull('flutterwave_client_id')
                ->whereNotNull('flutterwave_client_secret'))
            ->when($this->payments === 'unconfigured', fn ($query) => $query
                ->where(fn ($query) => $query
                    ->whereNull('flutterwave_client_id')
                    ->orWhereNull('flutterwave_client_secret')))
            ->orderBy($this->sortBy, $this->sortDirection)
            ->paginate(15);

        return view('livewire.admin.shops-index', [
            'shops' => $shops,
            'tenants' => $this->tenants(),
            'billingUsage' => $this->editingShopId ? null : BillingPlanLimits::usageSummary($user, 'shops'),
            'deletingShop' => $this->deletingShopId ? Shop::find($this->deletingShopId) : null,
            'editingShop' => $this->editingShopId
                ? Shop::with('tenant')->withCount('payments')->find($this->editingShopId)
                : null,
        ]);
    }

    private function tenants(): Collection
    {
        $user = auth()->user();

        return $user->isSuperAdmin()
            ? Tenant::orderBy('company_name')->get()
            : Tenant::whereKey($user->tenant_id)->get();
    }

    private function resetForm(): void
    {
        $this->reset([
            'editingShopId',
            'tenant_id',
            'name',
            'location_city',
            'contact_phone',
            'portal_locale',
        ]);
        $this->is_active = true;
        $this->online_payments_enabled = true;
        $this->allow_test_access = false;
        $this->auto_recover_mac_changes = false;
        $this->collect_customer_phone = false;
        $this->collect_customer_email = false;
        $this->require_customer_phone = false;
        $this->pppoe_expiry_reminders_enabled = false;
        $this->trial_enabled = false;
        $this->trial_duration_minutes = 15;
        $this->trial_max_uses_per_day = 1;
        $this->trial_speed_limit_profile = '1M/1M';
        $this->resetValidation();
    }

    private function validateOnlyFilters(): void
    {
        validator([
            'status' => $this->status ?: null,
            'payments' => $this->payments ?: null,
        ], [
            'status' => ['nullable', Rule::in(['active', 'inactive'])],
            'payments' => ['nullable', Rule::in(['configured', 'unconfigured'])],
        ])->validate();
    }
}
