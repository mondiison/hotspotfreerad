<?php

namespace App\Services;

use App\Models\BillingPlan;
use App\Models\User;
use App\Support\PricingRegions;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class BillingPlanManagementService
{
    public function rules(?BillingPlan $plan = null): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'slug' => [
                'nullable',
                'string',
                'max:255',
                'alpha_dash:ascii',
                Rule::unique('billing_plans', 'slug')->ignore($plan?->id),
            ],
            'monthly_price' => ['required', 'numeric', 'min:0', 'max:99999999.99'],
            'currency' => ['required', 'string', 'size:3'],
            // Regional prices (2027-01-01): a price per supported currency.
            'regional_prices' => ['nullable', 'array'],
            'regional_prices.*' => ['nullable', 'numeric', 'min:0', 'max:99999999.99'],
            'shop_limit' => ['nullable', 'integer', 'min:1'],
            'router_limit' => ['nullable', 'integer', 'min:1'],
            'package_limit' => ['nullable', 'integer', 'min:1'],
            'features' => ['nullable', 'string', 'max:5000'],
            'is_active' => ['nullable', 'boolean'],
            'supports_wallet' => ['nullable', 'boolean'],
            'wallet_commission_rate' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'supports_client_reselling' => ['nullable', 'boolean'],
            'default_client_commission_rate' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'default_client_trial_days' => ['nullable', 'integer', 'min:0', 'max:365'],
            'supports_lan' => ['nullable', 'boolean'],
            'supports_staff_wifi' => ['nullable', 'boolean'],
            'supports_pos' => ['nullable', 'boolean'],
            'supports_pppoe' => ['nullable', 'boolean'],
            'supports_premium_hotspot_templates' => ['nullable', 'boolean'],
            'supports_setup_flyer' => ['nullable', 'boolean'],
            'supports_remove_powered_by' => ['nullable', 'boolean'],
            'supports_portal_customization' => ['nullable', 'boolean'],
            'supports_anti_tethering' => ['nullable', 'boolean'],
            'supports_content_filter' => ['nullable', 'boolean'],
        ];
    }

    public function validated(Request $request, ?BillingPlan $plan = null): array
    {
        return $this->normalize($request->validate($this->rules($plan)) + [
            'is_active' => false,
            'supports_wallet' => false,
            'supports_client_reselling' => false,
            'supports_lan' => false,
            'supports_staff_wifi' => false,
            'supports_pos' => false,
            'supports_pppoe' => false,
            'supports_premium_hotspot_templates' => false,
            'supports_setup_flyer' => false,
            'supports_remove_powered_by' => false,
            'supports_portal_customization' => false,
            'supports_anti_tethering' => false,
            'supports_content_filter' => false,
        ]);
    }

    public function create(array $data, User $user): BillingPlan
    {
        $this->assertSuperAdmin($user);

        return BillingPlan::create($this->normalize($data));
    }

    public function update(BillingPlan $plan, array $data, User $user): BillingPlan
    {
        $this->assertSuperAdmin($user);

        $plan->update($this->normalize($data));

        return $plan;
    }

    public function delete(BillingPlan $plan, User $user): void
    {
        $this->assertSuperAdmin($user);

        if ($plan->tenantSubscriptions()->exists()) {
            throw ValidationException::withMessages([
                'billing_plan' => 'This billing plan is already used by tenant subscriptions. Hide it instead of deleting it.',
            ]);
        }

        $plan->delete();
    }

    public function normalize(array $data): array
    {
        $data['slug'] = Str::slug(($data['slug'] ?? null) ?: $data['name']);
        $data['currency'] = strtoupper($data['currency']);
        if (array_key_exists('regional_prices', $data)) {
            $data['regional_prices'] = collect((array) $data['regional_prices'])
                ->mapWithKeys(fn ($price, $currency): array => [strtoupper((string) $currency) => $price])
                ->filter(fn ($price, string $currency): bool => PricingRegions::isSupported($currency)
                    && $currency !== $data['currency']
                    && is_numeric($price))
                ->map(fn ($price): float => round((float) $price, 2))
                ->all() ?: null;
        }
        $data['is_active'] = (bool) ($data['is_active'] ?? false);
        $data['supports_wallet'] = (bool) ($data['supports_wallet'] ?? false);
        $data['wallet_commission_rate'] = filled($data['wallet_commission_rate'] ?? null) ? (float) $data['wallet_commission_rate'] : null;
        $data['supports_client_reselling'] = (bool) ($data['supports_client_reselling'] ?? false);
        $data['default_client_commission_rate'] = filled($data['default_client_commission_rate'] ?? null) ? (float) $data['default_client_commission_rate'] : 0;
        $data['default_client_trial_days'] = filled($data['default_client_trial_days'] ?? null) ? (int) $data['default_client_trial_days'] : 14;
        $data['supports_lan'] = (bool) ($data['supports_lan'] ?? false);
        $data['supports_staff_wifi'] = (bool) ($data['supports_staff_wifi'] ?? false);
        $data['supports_pos'] = (bool) ($data['supports_pos'] ?? false);
        $data['supports_pppoe'] = (bool) ($data['supports_pppoe'] ?? false);
        $data['supports_premium_hotspot_templates'] = (bool) ($data['supports_premium_hotspot_templates'] ?? false);
        $data['supports_setup_flyer'] = (bool) ($data['supports_setup_flyer'] ?? false);
        $data['supports_remove_powered_by'] = (bool) ($data['supports_remove_powered_by'] ?? false);
        $data['supports_portal_customization'] = (bool) ($data['supports_portal_customization'] ?? false);
        $data['supports_anti_tethering'] = (bool) ($data['supports_anti_tethering'] ?? false);
        $data['supports_content_filter'] = (bool) ($data['supports_content_filter'] ?? false);
        $features = is_array($data['features'] ?? null)
            ? $data['features']
            : preg_split('/\r\n|\r|\n/', (string) ($data['features'] ?? ''));

        $data['features'] = collect($features)
            ->map(fn (string $feature): string => trim($feature))
            ->filter()
            ->values()
            ->all();

        foreach (['shop_limit', 'router_limit', 'package_limit'] as $field) {
            $data[$field] = filled($data[$field] ?? null) ? (int) $data[$field] : null;
        }

        return $data;
    }

    public function assertSuperAdmin(User $user): void
    {
        abort_unless($user->isSuperAdmin(), 403);
    }
}
