<?php

namespace App\Livewire\Admin;

use App\Livewire\Concerns\SortsTable;
use App\Models\BillingPlan;
use App\Models\Coupon;
use App\Models\Tenant;
use App\Models\User;
use App\Services\BillingReminderService;
use App\Services\RenewalCouponService;
use App\Services\TenantManagementService;
use App\Support\Countries;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Livewire\Component;
use Livewire\WithPagination;

class TenantsIndex extends Component
{
    use SortsTable, WithPagination;

    public string $search = '';

    public string $status = '';

    public string $billing_model = '';

    public string $two_factor_status = '';

    public string $sortBy = 'created_at';

    public string $sortDirection = 'desc';

    public bool $showFormModal = false;

    public bool $showDeleteModal = false;

    public ?int $editingTenantId = null;

    public ?int $deletingTenantId = null;

    public string $company_name = '';

    public string $slug = '';

    public string $owner_email = '';

    public string $subscription_plan = 'basic';

    public string $form_billing_model = 'subscription';

    public string $commission_rate = '0';

    // 2026-11-12: per-tenant overrides for the Client-reselling program
    // (see ClientResellingService::enable(), which copies the tenant's
    // platform plan's defaults onto these same columns) -- directly
    // super-admin-editable afterward, mirroring how commission_rate is
    // already directly editable here today.
    public string $client_commission_rate = '0';

    public string $default_client_trial_days = '14';

    public bool $auto_void_unused_vouchers_every_cycle = false;

    public ?string $clientCommissionSubaccountError = null;

    public string $trial_ends_at = '';

    public bool $is_active = true;

    public bool $require_two_factor = false;

    public bool $online_payments_enabled = true;

    /** Country, currency and time zone (2027-01-01). */
    public string $country = 'NG';

    public string $currency = 'NGN';

    public string $timezone = 'Africa/Lagos';

    public bool $currencyLocked = false;

    public bool $public_site_enabled = true;

    public string $brand_color = '#0f766e';

    public string $public_site_tagline = '';

    public string $public_site_about = '';

    public string $contact_phone = '';

    public string $contact_email = '';

    public string $contact_address = '';

    public ?string $savedMessage = null;

    // 2026-12-11, direct request after the free-text "Subscription plan"
    // field below was confirmed to be a cosmetic public-site label, not
    // the tenant's real platform billing plan (see
    // TenantManagementService::setBillingPlan()'s own docblock) -- its
    // own separate "save vs. provision" pair, same shape as the
    // subaccount cards right below.
    public string $billing_plan_id = '';

    public ?string $billingPlanError = null;

    /** End date of the current subscription (2026-12-27), Y-m-d. */
    public string $subscription_ends_at = '';

    public ?string $subscriptionEndError = null;

    /** Offline renewal payment (2026-12-28), see TenantManagementService::recordOfflinePayment(). */
    public string $payment_plan_id = '';

    public string $payment_months = '1';

    public string $payment_amount = '';

    public string $payment_method = 'bank_transfer';

    public string $payment_reference = '';

    public string $payment_note = '';

    public string $payment_coupon_code = '';

    /** This tenant's own renewal coupon (2026-12-28), see RenewalCouponService. */
    public string $renewal_coupon_id = '';

    public ?string $paymentError = null;

    // 2026-10-10: automated subaccount settlement pilot (Paystack only) --
    // deliberately separate from the main tenant form's properties/save()
    // above, since this is a super-admin-only "save vs. provision" pair
    // of actions (see TenantManagementService::setSubaccountGateway()/
    // createSubaccount()), not a field a tenant ever sees or that belongs
    // in the general create/update data array.
    public string $subaccount_settlement_gateway = '';

    public ?string $subaccountError = null;

    // 2026-10-10: automated commission collection on a tenant's OWN
    // gateway (the mirror image of the wallet-pilot card above) --
    // deliberately a separate error property so the two cards' errors
    // can never land under the wrong one.
    public ?string $commissionSubaccountError = null;

    protected $queryString = [
        'search' => ['except' => ''],
        'status' => ['except' => ''],
        'billing_model' => ['except' => ''],
        'two_factor_status' => ['except' => ''],
        'sortBy' => ['except' => 'created_at'],
        'sortDirection' => ['except' => 'desc'],
    ];

    public function mount(TenantManagementService $tenants, array $filters = []): void
    {
        $tenants->assertSuperAdmin(auth()->user());

        $this->search = (string) ($filters['search'] ?? '');
        $this->status = (string) ($filters['status'] ?? '');
        $this->billing_model = (string) ($filters['billing_model'] ?? '');
        $this->two_factor_status = (string) ($filters['two_factor_status'] ?? '');
    }

    public function updated($property): void
    {
        if (in_array($property, ['search', 'status', 'billing_model', 'two_factor_status'], true)) {
            $this->resetPage();
        }

        if ($property === 'form_billing_model' && $this->form_billing_model !== 'commission') {
            $this->commission_rate = '0';
        }
    }

    public function create(): void
    {
        $this->resetForm();
        $this->showFormModal = true;
    }

    public function edit(int $tenantId, TenantManagementService $tenants): void
    {
        $tenants->assertSuperAdmin(auth()->user());

        $tenant = Tenant::findOrFail($tenantId);

        $this->editingTenantId = $tenant->id;
        $this->company_name = (string) $tenant->company_name;
        $this->slug = (string) $tenant->slug;
        $this->owner_email = (string) $tenant->owner_email;
        $this->subscription_plan = (string) ($tenant->subscription_plan ?: 'basic');
        $this->form_billing_model = (string) ($tenant->billing_model ?: 'subscription');
        $this->commission_rate = (string) ($tenant->commission_rate ?? '0');
        $this->client_commission_rate = (string) ($tenant->client_commission_rate ?? '0');
        $this->default_client_trial_days = (string) ($tenant->default_client_trial_days ?? 14);
        $this->auto_void_unused_vouchers_every_cycle = (bool) $tenant->auto_void_unused_vouchers_every_cycle;
        $this->clientCommissionSubaccountError = null;
        $this->trial_ends_at = $tenant->trial_ends_at?->format('Y-m-d\TH:i') ?? '';
        $this->is_active = (bool) $tenant->is_active;
        $this->require_two_factor = (bool) $tenant->require_two_factor;
        $this->online_payments_enabled = (bool) $tenant->online_payments_enabled;
        $this->country = (string) $tenant->country;
        $this->currency = $tenant->currencyCode();
        $this->timezone = $tenant->timezoneName();
        $this->currencyLocked = $tenant->hasSales();
        $this->public_site_enabled = (bool) $tenant->public_site_enabled;
        $this->brand_color = (string) ($tenant->brand_color ?: '#0f766e');
        $this->public_site_tagline = (string) $tenant->public_site_tagline;
        $this->public_site_about = (string) $tenant->public_site_about;
        $this->contact_phone = (string) $tenant->contact_phone;
        $this->contact_email = (string) $tenant->contact_email;
        $this->contact_address = (string) $tenant->contact_address;
        $this->subaccount_settlement_gateway = (string) ($tenant->subaccount_settlement_gateway ?? '');
        $this->subaccountError = null;
        $this->commissionSubaccountError = null;
        $this->billing_plan_id = (string) ($tenant->currentBillingSubscription?->billing_plan_id ?? '');
        $this->billingPlanError = null;
        $currentSub = $tenant->currentBillingSubscription;
        $this->subscription_ends_at = ($currentSub?->status === 'trialing' ? $currentSub?->trial_ends_at : $currentSub?->current_period_ends_at)?->format('Y-m-d') ?? '';
        $this->subscriptionEndError = null;
        $this->resetPaymentForm($this->billing_plan_id);
        $this->renewal_coupon_id = (string) ($tenant->renewal_coupon_id ?? '');
        $this->savedMessage = null;
        $this->showFormModal = true;
    }

    /**
     * See TenantManagementService::setBillingPlan()'s own docblock.
     * Mirrors saveSubaccountGateway()'s exact shape -- its own action,
     * its own error property, no Livewire-side validation beyond the
     * dropdown itself only ever offering real, active plan ids.
     */
    public function saveBillingPlan(TenantManagementService $tenants): void
    {
        if (! $this->editingTenantId) {
            return;
        }

        $this->billingPlanError = null;

        try {
            $tenants->setBillingPlan(
                Tenant::findOrFail($this->editingTenantId),
                $this->billing_plan_id !== '' ? (int) $this->billing_plan_id : null,
                auth()->user()
            );
            $this->savedMessage = __('Platform billing plan updated.');
        } catch (ValidationException $exception) {
            $this->billingPlanError = $exception->errors()['billing'][0] ?? 'Unable to update the billing plan.';
        }
    }

    /** See TenantManagementService::setSubscriptionEndDate(). */
    public function saveSubscriptionEndDate(TenantManagementService $tenants): void
    {
        if (! $this->editingTenantId) {
            return;
        }

        $this->subscriptionEndError = null;

        if ($this->subscription_ends_at === '') {
            $this->subscriptionEndError = __('Pick a date.');

            return;
        }

        try {
            $tenants->setSubscriptionEndDate(Tenant::findOrFail($this->editingTenantId), $this->subscription_ends_at, auth()->user());
            $this->savedMessage = __('Subscription end date updated.');
        } catch (ValidationException $exception) {
            $this->subscriptionEndError = $exception->errors()['subscription_ends_at'][0] ?? 'Unable to update the end date.';
        }
    }

    public function recordOfflinePayment(TenantManagementService $tenants): void
    {
        if (! $this->editingTenantId) {
            return;
        }

        $this->paymentError = null;
        $data = Validator::make([
            'billing_plan_id' => $this->payment_plan_id,
            'months' => $this->payment_months,
            'amount' => $this->payment_amount === '' ? null : $this->payment_amount,
            'method' => $this->payment_method,
            'reference' => $this->payment_reference,
            'note' => $this->payment_note,
            'coupon_code' => $this->payment_coupon_code,
        ], [
            'billing_plan_id' => ['required', 'integer', 'exists:billing_plans,id'],
            'months' => ['required', 'integer', 'min:1', 'max:24'],
            'amount' => ['nullable', 'numeric', 'min:0'],
            'method' => ['required', 'in:cash,bank_transfer,other'],
            'reference' => ['nullable', 'string', 'max:255'],
            'note' => ['nullable', 'string', 'max:1000'],
            'coupon_code' => ['nullable', 'string', 'max:50'],
        ], [], ['billing_plan_id' => 'plan'])->validate();

        $payment = $tenants->recordOfflinePayment(Tenant::findOrFail($this->editingTenantId), $data, auth()->user());
        $ends = $payment->tenantBillingSubscription?->current_period_ends_at?->format('j M Y');

        $this->savedMessage = $ends ? __('Payment recorded. Subscription now runs to :date.', ['date' => $ends]) : __('Payment recorded.');
        $this->subscription_ends_at = $payment->tenantBillingSubscription?->current_period_ends_at?->format('Y-m-d') ?? $this->subscription_ends_at;
        $this->billing_plan_id = (string) $payment->billing_plan_id;
        $this->resetPaymentForm($this->billing_plan_id);
    }

    public function sendRenewalReminder(BillingReminderService $reminders): void
    {
        if (! $this->editingTenantId) {
            return;
        }

        $count = $reminders->sendNow(Tenant::findOrFail($this->editingTenantId), auth()->user());
        $this->savedMessage = trans_choice('Renewal reminder sent to :count admin.|Renewal reminder sent to :count admins.', $count);
    }

    public function saveRenewalCoupon(RenewalCouponService $renewal): void
    {
        if (! $this->editingTenantId) {
            return;
        }

        $this->validate(['renewal_coupon_id' => ['nullable', 'integer', 'exists:coupons,id']]);
        $renewal->setForTenant(Tenant::findOrFail($this->editingTenantId), $this->renewal_coupon_id !== '' ? (int) $this->renewal_coupon_id : null, auth()->user());
        $this->savedMessage = $this->renewal_coupon_id !== '' ? 'Renewal coupon set for this tenant.' : 'This tenant now gets the coupon for all tenants (if any).';
    }

    private function resetPaymentForm(string $planId = ''): void
    {
        $this->payment_plan_id = $planId;
        $this->payment_months = '1';
        $this->payment_amount = '';
        $this->payment_method = 'bank_transfer';
        $this->payment_reference = '';
        $this->payment_note = '';
        $this->payment_coupon_code = '';
        $this->paymentError = null;
    }

    public function createCommissionSubaccount(TenantManagementService $tenants): void
    {
        if (! $this->editingTenantId) {
            return;
        }

        $this->commissionSubaccountError = null;

        try {
            $tenants->createCommissionSubaccount(Tenant::findOrFail($this->editingTenantId), auth()->user());
            $this->savedMessage = __('Commission subaccount created.');
        } catch (ValidationException $exception) {
            $this->commissionSubaccountError = $exception->errors()['commission_subaccount_gateway'][0] ?? 'Unable to create commission subaccount.';
        } catch (\Throwable $exception) {
            $this->commissionSubaccountError = __('Paystack request failed: :error', ['error' => $exception->getMessage()]);
        }
    }

    public function createClientCommissionSubaccount(TenantManagementService $tenants): void
    {
        if (! $this->editingTenantId) {
            return;
        }

        $this->clientCommissionSubaccountError = null;

        try {
            $tenants->createClientCommissionSubaccount(Tenant::findOrFail($this->editingTenantId), auth()->user());
            $this->savedMessage = __('Client commission subaccount created.');
        } catch (ValidationException $exception) {
            $this->clientCommissionSubaccountError = $exception->errors()['client_commission_subaccount_gateway'][0] ?? 'Unable to create commission subaccount.';
        } catch (\Throwable $exception) {
            $this->clientCommissionSubaccountError = __('Paystack request failed: :error', ['error' => $exception->getMessage()]);
        }
    }

    public function saveSubaccountGateway(TenantManagementService $tenants): void
    {
        if (! $this->editingTenantId) {
            return;
        }

        $this->subaccountError = null;

        try {
            $tenants->setSubaccountGateway(
                Tenant::findOrFail($this->editingTenantId),
                $this->subaccount_settlement_gateway ?: null,
                auth()->user()
            );
            $this->savedMessage = __('Subaccount settlement gateway updated.');
        } catch (ValidationException $exception) {
            $this->subaccountError = $exception->errors()['subaccount_settlement_gateway'][0] ?? 'Unable to update.';
        }
    }

    public function createSubaccount(TenantManagementService $tenants): void
    {
        if (! $this->editingTenantId) {
            return;
        }

        $this->subaccountError = null;

        try {
            $tenants->createSubaccount(Tenant::findOrFail($this->editingTenantId), auth()->user());
            $this->savedMessage = __('Subaccount created.');
        } catch (ValidationException $exception) {
            $this->subaccountError = $exception->errors()['subaccount_settlement_gateway'][0] ?? 'Unable to create subaccount.';
        } catch (\Throwable $exception) {
            $this->subaccountError = __('Paystack request failed: :error', ['error' => $exception->getMessage()]);
        }
    }

    /** Picking a country suggests its currency (unless locked) and time zone. */
    public function updatedCountry(): void
    {
        if (! $this->currencyLocked) {
            $this->currency = Countries::currency($this->country);
        }

        $this->timezone = Countries::defaultTimezone($this->country);
    }

    public function save(TenantManagementService $tenants): void
    {
        $tenant = $this->editingTenantId ? Tenant::findOrFail($this->editingTenantId) : null;
        $data = Validator::make($this->formData(), $tenants->rules($tenant))->validate();

        if ($tenant) {
            $tenants->update($tenant, $data, auth()->user());
            $this->savedMessage = __('Tenant updated.');
        } else {
            $tenants->create($data, auth()->user());
            $this->savedMessage = __('Tenant created and temporary password sent to owner email.');
        }

        $this->showFormModal = false;
        $this->resetForm();
        $this->resetPage();
    }

    public function sendResetLink(int $tenantId, TenantManagementService $tenants): void
    {
        try {
            $this->savedMessage = $tenants->sendOwnerResetLink(Tenant::findOrFail($tenantId), auth()->user());
        } catch (ValidationException $exception) {
            $this->addError('owner_email', $exception->errors()['owner_email'][0] ?? 'Unable to send reset link.');
        }
    }

    public function confirmDelete(int $tenantId, TenantManagementService $tenants): void
    {
        $tenants->assertSuperAdmin(auth()->user());

        $this->deletingTenantId = Tenant::findOrFail($tenantId)->id;
        $this->showDeleteModal = true;
    }

    public function delete(TenantManagementService $tenants): void
    {
        if (! $this->deletingTenantId) {
            return;
        }

        $tenants->delete(Tenant::findOrFail($this->deletingTenantId), auth()->user());

        $this->showDeleteModal = false;
        $this->deletingTenantId = null;
        $this->savedMessage = __('Tenant deleted.');
        $this->resetPage();
    }

    public function clearFilters(): void
    {
        $this->reset(['search', 'status', 'billing_model', 'two_factor_status']);
        $this->resetPage();
    }

    protected function sortableColumns(): array
    {
        return ['created_at', 'company_name', 'owner_email'];
    }

    public function render()
    {
        $this->validateOnlyFilters();

        $tenants = Tenant::query()
            ->with('currentBillingSubscription.billingPlan')
            ->when($this->search, function ($query): void {
                $query->where(function ($query): void {
                    $query
                        ->where('company_name', 'like', "%{$this->search}%")
                        ->orWhere('slug', 'like', "%{$this->search}%")
                        ->orWhere('owner_email', 'like', "%{$this->search}%");
                });
            })
            ->when($this->status === 'active', fn ($query) => $query->where('is_active', true))
            ->when($this->status === 'inactive', fn ($query) => $query->where('is_active', false))
            ->when($this->billing_model, fn ($query) => $query->where('billing_model', $this->billing_model))
            ->when($this->two_factor_status === 'required', fn ($query) => $query->where('require_two_factor', true))
            ->when($this->two_factor_status === 'ready', fn ($query) => $query
                ->where('require_two_factor', true)
                ->whereExists($this->twoFactorOwnerExistsQuery()))
            ->when($this->two_factor_status === 'missing', fn ($query) => $query
                ->where('require_two_factor', true)
                ->whereNotExists($this->twoFactorOwnerExistsQuery()))
            ->orderBy($this->sortBy, $this->sortDirection)
            ->paginate(15);

        return view('livewire.admin.tenants-index', [
            'tenants' => $tenants,
            'ownerUsers' => $this->ownerUsers($tenants->getCollection()->pluck('id'), $tenants->getCollection()->pluck('owner_email')),
            'editingOwnerUser' => $this->editingOwnerUser(),
            'editingTenant' => $this->editingTenantId ? Tenant::find($this->editingTenantId) : null,
            'deletingTenant' => $this->deletingTenantId ? Tenant::find($this->deletingTenantId) : null,
            'securitySummary' => $this->securitySummary(),
            'billingPlans' => BillingPlan::where('is_active', true)->orderBy('monthly_price')->get(),
            'renewalCoupons' => Coupon::query()->where('is_active', true)->orderBy('code')->get(['id', 'code']),
            'renewalOffer' => $this->editingTenantId && ($t = Tenant::find($this->editingTenantId)) ? app(RenewalCouponService::class)->offerFor($t) : null,
        ]);
    }

    private function ownerUsers($tenantIds, $ownerEmails)
    {
        return User::query()
            ->whereIn('tenant_id', $tenantIds)
            ->whereIn('email', $ownerEmails)
            ->where('role', 'tenant_admin')
            ->get()
            ->keyBy('tenant_id');
    }

    private function editingOwnerUser(): ?User
    {
        if (! $this->editingTenantId || ! $this->owner_email) {
            return null;
        }

        return User::query()
            ->where('tenant_id', $this->editingTenantId)
            ->where('email', $this->owner_email)
            ->where('role', 'tenant_admin')
            ->first();
    }

    private function formData(): array
    {
        return [
            'company_name' => $this->company_name,
            'slug' => $this->slug,
            'owner_email' => $this->owner_email,
            'subscription_plan' => $this->subscription_plan,
            'billing_model' => $this->form_billing_model,
            'commission_rate' => $this->commission_rate,
            'client_commission_rate' => $this->client_commission_rate,
            'default_client_trial_days' => $this->default_client_trial_days,
            'auto_void_unused_vouchers_every_cycle' => $this->auto_void_unused_vouchers_every_cycle,
            'trial_ends_at' => $this->trial_ends_at,
            'is_active' => $this->is_active,
            'require_two_factor' => $this->require_two_factor,
            'online_payments_enabled' => $this->online_payments_enabled,
            'country' => $this->country,
            'currency' => $this->currency,
            'timezone' => $this->timezone,
            'public_site_enabled' => $this->public_site_enabled,
            'brand_color' => $this->brand_color,
            'public_site_tagline' => $this->public_site_tagline,
            'public_site_about' => $this->public_site_about,
            'contact_phone' => $this->contact_phone,
            'contact_email' => $this->contact_email,
            'contact_address' => $this->contact_address,
        ];
    }

    private function resetForm(): void
    {
        $this->reset([
            'editingTenantId',
            'company_name',
            'slug',
            'owner_email',
            'commission_rate',
            'client_commission_rate',
            'trial_ends_at',
            'public_site_tagline',
            'public_site_about',
            'contact_phone',
            'contact_email',
            'contact_address',
        ]);
        $this->subscription_plan = 'basic';
        $this->form_billing_model = 'subscription';
        $this->commission_rate = '0';
        $this->default_client_trial_days = '14';
        $this->auto_void_unused_vouchers_every_cycle = false;
        $this->clientCommissionSubaccountError = null;
        $this->is_active = true;
        $this->require_two_factor = false;
        $this->online_payments_enabled = true;
        $this->country = Countries::DEFAULT_COUNTRY;
        $this->currency = Countries::currency(Countries::DEFAULT_COUNTRY);
        $this->timezone = Countries::defaultTimezone(Countries::DEFAULT_COUNTRY);
        $this->currencyLocked = false;
        $this->public_site_enabled = true;
        $this->brand_color = '#0f766e';
        $this->subaccount_settlement_gateway = '';
        $this->subaccountError = null;
        $this->commissionSubaccountError = null;
        $this->billing_plan_id = '';
        $this->billingPlanError = null;
        $this->subscription_ends_at = '';
        $this->subscriptionEndError = null;
        $this->resetPaymentForm();
        $this->resetValidation();
    }

    private function validateOnlyFilters(): void
    {
        validator([
            'status' => $this->status ?: null,
            'billing_model' => $this->billing_model ?: null,
            'two_factor_status' => $this->two_factor_status ?: null,
        ], [
            'status' => ['nullable', Rule::in(['active', 'inactive'])],
            'billing_model' => ['nullable', Rule::in(['subscription', 'commission'])],
            'two_factor_status' => ['nullable', Rule::in(['required', 'ready', 'missing'])],
        ])->validate();
    }

    private function securitySummary(): array
    {
        $required = Tenant::query()->where('require_two_factor', true)->count();
        $ready = Tenant::query()
            ->where('require_two_factor', true)
            ->whereExists($this->twoFactorOwnerExistsQuery())
            ->count();

        return [
            'required' => $required,
            'ready' => $ready,
            'missing' => max(0, $required - $ready),
        ];
    }

    private function twoFactorOwnerExistsQuery(): \Closure
    {
        return fn ($query) => $query
            ->select(DB::raw(1))
            ->from('users')
            ->whereColumn('users.tenant_id', 'tenants.id')
            ->whereColumn('users.email', 'tenants.owner_email')
            ->where('users.role', 'tenant_admin')
            ->whereNotNull('users.two_factor_confirmed_at');
    }
}
