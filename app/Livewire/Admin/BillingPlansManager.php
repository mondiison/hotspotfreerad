<?php

namespace App\Livewire\Admin;

use App\Models\BillingPlan;
use App\Services\BillingPlanManagementService;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Livewire\Component;

class BillingPlansManager extends Component
{
    public bool $showFormModal = false;

    public bool $showDeleteModal = false;

    public ?int $editingPlanId = null;

    public ?int $deletingPlanId = null;

    public string $name = '';

    public string $slug = '';

    public string $monthly_price = '0';

    public string $currency = 'NGN';

    public string $shop_limit = '';

    public string $router_limit = '';

    public string $package_limit = '';

    public string $features = '';

    public bool $is_active = true;

    public bool $supports_wallet = false;

    public string $wallet_commission_rate = '';

    public bool $supports_client_reselling = false;

    public string $default_client_commission_rate = '';

    public string $default_client_trial_days = '14';

    /**
     * 2026-12-11, direct request: router-provisioning features that can be
     * restricted per plan -- hotspot itself has no equivalent toggle
     * anywhere in this codebase (it's always on), so it's not gateable the
     * same way. All four default true, matching the DB columns' own
     * default, so a newly-created plan allows everything unless a
     * super_admin explicitly restricts it.
     */
    public bool $supports_lan = true;

    public bool $supports_staff_wifi = true;

    public bool $supports_pos = true;

    public bool $supports_pppoe = true;

    /**
     * 2026-12-18: "all features should start from basic" -- premium
     * templates and the setup flyer default ON for a new plan; a super
     * admin switches them off per plan. Hiding the portal footer ad
     * (supports_remove_powered_by) is the one Basic-off item.
     */
    public bool $supports_premium_hotspot_templates = true;

    public bool $supports_setup_flyer = true;

    public bool $supports_remove_powered_by = false;

    public bool $supports_portal_customization = true;

    public bool $supports_anti_tethering = true;

    public bool $supports_content_filter = true;

    public ?string $savedMessage = null;

    public function mount(BillingPlanManagementService $plans): void
    {
        $plans->assertSuperAdmin(auth()->user());
    }

    public function create(): void
    {
        $this->resetForm();
        $this->showFormModal = true;
    }

    public function edit(int $planId, BillingPlanManagementService $plans): void
    {
        $plans->assertSuperAdmin(auth()->user());

        $plan = BillingPlan::findOrFail($planId);

        $this->editingPlanId = $plan->id;
        $this->name = (string) $plan->name;
        $this->slug = (string) $plan->slug;
        $this->monthly_price = (string) $plan->monthly_price;
        $this->currency = (string) $plan->currency;
        $this->shop_limit = (string) $plan->shop_limit;
        $this->router_limit = (string) $plan->router_limit;
        $this->package_limit = (string) $plan->package_limit;
        $this->features = collect($plan->features ?? [])->implode("\n");
        $this->is_active = (bool) $plan->is_active;
        $this->supports_wallet = (bool) $plan->supports_wallet;
        $this->wallet_commission_rate = $plan->wallet_commission_rate !== null ? (string) $plan->wallet_commission_rate : '';
        $this->supports_client_reselling = (bool) $plan->supports_client_reselling;
        $this->default_client_commission_rate = $plan->default_client_commission_rate !== null ? (string) $plan->default_client_commission_rate : '';
        $this->default_client_trial_days = (string) ($plan->default_client_trial_days ?? 14);
        $this->supports_lan = (bool) $plan->supports_lan;
        $this->supports_staff_wifi = (bool) $plan->supports_staff_wifi;
        $this->supports_pos = (bool) $plan->supports_pos;
        $this->supports_pppoe = (bool) $plan->supports_pppoe;
        $this->supports_premium_hotspot_templates = (bool) $plan->supports_premium_hotspot_templates;
        $this->supports_setup_flyer = (bool) $plan->supports_setup_flyer;
        $this->supports_remove_powered_by = (bool) $plan->supports_remove_powered_by;
        $this->supports_portal_customization = (bool) $plan->supports_portal_customization;
        $this->supports_anti_tethering = (bool) $plan->supports_anti_tethering;
        $this->supports_content_filter = (bool) $plan->supports_content_filter;
        $this->savedMessage = null;
        $this->showFormModal = true;
    }

    public function save(BillingPlanManagementService $plans): void
    {
        $plan = $this->editingPlanId ? BillingPlan::findOrFail($this->editingPlanId) : null;
        $data = Validator::make([
            'name' => $this->name,
            'slug' => $this->slug,
            'monthly_price' => $this->monthly_price,
            'currency' => $this->currency,
            'shop_limit' => $this->shop_limit,
            'router_limit' => $this->router_limit,
            'package_limit' => $this->package_limit,
            'features' => $this->features,
            'is_active' => $this->is_active,
            'supports_wallet' => $this->supports_wallet,
            'wallet_commission_rate' => $this->wallet_commission_rate,
            'supports_client_reselling' => $this->supports_client_reselling,
            'default_client_commission_rate' => $this->default_client_commission_rate,
            'default_client_trial_days' => $this->default_client_trial_days,
            'supports_lan' => $this->supports_lan,
            'supports_staff_wifi' => $this->supports_staff_wifi,
            'supports_pos' => $this->supports_pos,
            'supports_pppoe' => $this->supports_pppoe,
            'supports_premium_hotspot_templates' => $this->supports_premium_hotspot_templates,
            'supports_setup_flyer' => $this->supports_setup_flyer,
            'supports_remove_powered_by' => $this->supports_remove_powered_by,
            'supports_portal_customization' => $this->supports_portal_customization,
            'supports_anti_tethering' => $this->supports_anti_tethering,
            'supports_content_filter' => $this->supports_content_filter,
        ], $plans->rules($plan))->validate();

        if ($plan) {
            $plans->update($plan, $data, auth()->user());
            $this->savedMessage = 'Billing plan updated.';
        } else {
            $plans->create($data, auth()->user());
            $this->savedMessage = 'Billing plan created.';
        }

        $this->showFormModal = false;
        $this->resetForm();
    }

    public function confirmDelete(int $planId, BillingPlanManagementService $plans): void
    {
        $plans->assertSuperAdmin(auth()->user());

        $this->deletingPlanId = BillingPlan::findOrFail($planId)->id;
        $this->showDeleteModal = true;
    }

    public function delete(BillingPlanManagementService $plans): void
    {
        if (! $this->deletingPlanId) {
            return;
        }

        try {
            $plans->delete(BillingPlan::findOrFail($this->deletingPlanId), auth()->user());
        } catch (ValidationException $exception) {
            $this->showDeleteModal = false;
            $this->addError('billing_plan', $exception->errors()['billing_plan'][0] ?? 'Unable to delete this billing plan.');

            return;
        }

        $this->showDeleteModal = false;
        $this->deletingPlanId = null;
        $this->savedMessage = 'Billing plan deleted.';
    }

    public function render()
    {
        return view('livewire.admin.billing-plans-manager', [
            'plans' => BillingPlan::withCount('tenantSubscriptions')->orderBy('monthly_price')->get(),
            'deletingPlan' => $this->deletingPlanId ? BillingPlan::find($this->deletingPlanId) : null,
        ]);
    }

    private function resetForm(): void
    {
        $this->reset([
            'editingPlanId',
            'name',
            'slug',
            'shop_limit',
            'router_limit',
            'package_limit',
            'features',
            'supports_wallet',
            'wallet_commission_rate',
            'supports_client_reselling',
            'default_client_commission_rate',
            'supports_lan',
            'supports_staff_wifi',
            'supports_pos',
            'supports_pppoe',
            'supports_premium_hotspot_templates',
            'supports_setup_flyer',
            'supports_remove_powered_by',
            'supports_portal_customization',
            'supports_anti_tethering',
            'supports_content_filter',
        ]);
        $this->monthly_price = '0';
        $this->currency = 'NGN';
        $this->is_active = true;
        $this->default_client_trial_days = '14';
        $this->resetValidation();
    }
}
