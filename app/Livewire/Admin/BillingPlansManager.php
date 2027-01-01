<?php

namespace App\Livewire\Admin;

use App\Models\BillingPlan;
use App\Services\BillingPlanManagementService;
use App\Services\ExchangeRateService;
use App\Support\PricingRegions;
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

    /** Regional prices by currency (2027-01-01), e.g. ['USD' => '12']. */
    public array $regional_prices = [];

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
        $this->regional_prices = collect((array) ($plan->regional_prices ?? []))->map(fn ($price): string => (string) $price)->all();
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
            'regional_prices' => array_filter($this->regional_prices, fn ($price): bool => filled($price)),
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
            $this->savedMessage = __('Billing plan updated.');
        } else {
            $plans->create($data, auth()->user());
            $this->savedMessage = __('Billing plan created.');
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
        $this->savedMessage = __('Billing plan deleted.');
    }

    /** Fill a currency's price with today's converted USD price, rounded. */
    public function useSuggested(string $currency, ExchangeRateService $rates): void
    {
        $usd = $this->usdReference($this->formPrices(), $rates);
        $suggested = $usd ? $rates->suggest($usd, $currency) : null;

        if ($suggested !== null && PricingRegions::isSupported($currency)) {
            $this->regional_prices[strtoupper($currency)] = (string) $suggested;
        }
    }

    public function render(ExchangeRateService $rates)
    {
        $plans = BillingPlan::withCount('tenantSubscriptions')->orderBy('monthly_price')->get();
        $formPrices = $this->formPrices();

        return view('livewire.admin.billing-plans-manager', [
            'rates' => $rates->usdRates(),
            'regionalCurrencies' => array_values(array_diff(PricingRegions::CURRENCIES, [strtoupper($this->currency)])),
            'formUsdReference' => $this->usdReference($formPrices, $rates),
            'formComparison' => $rates->compare($formPrices, $this->usdReference($formPrices, $rates)),
            'planComparisons' => $plans->mapWithKeys(function (BillingPlan $plan) use ($rates): array {
                $prices = $this->pricesFor(strtoupper((string) $plan->currency), (float) $plan->monthly_price, (array) ($plan->regional_prices ?? []));

                return [$plan->id => [
                    'usd' => $this->usdReference($prices, $rates),
                    'has_usd_price' => isset($prices['USD']),
                    'rows' => $rates->compare($prices, $this->usdReference($prices, $rates)),
                ]];
            })->all(),
            'plans' => $plans,
            'deletingPlan' => $this->deletingPlanId ? BillingPlan::find($this->deletingPlanId) : null,
        ]);
    }

    /** @return array<string, float> every price the open form has, base included */
    private function formPrices(): array
    {
        return $this->pricesFor(strtoupper($this->currency), (float) $this->monthly_price, $this->regional_prices);
    }

    /** @return array<string, float> */
    private function pricesFor(string $baseCurrency, float $basePrice, array $regional): array
    {
        $prices = collect($regional)
            ->mapWithKeys(fn ($price, $currency): array => [strtoupper((string) $currency) => $price])
            ->filter(fn ($price): bool => is_numeric($price))
            ->map(fn ($price): float => (float) $price)
            ->all();
        $prices[$baseCurrency] = $basePrice;

        return $prices;
    }

    /** The USD price to compare against: the plan's own, else the base converted. */
    private function usdReference(array $prices, ExchangeRateService $rates): ?float
    {
        if (isset($prices['USD']) && $prices['USD'] > 0) {
            return (float) $prices['USD'];
        }

        foreach ($prices as $currency => $price) {
            if ($price > 0 && ($usd = $rates->toUsd((float) $price, (string) $currency))) {
                return $usd;
            }
        }

        return null;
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
            'regional_prices',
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
