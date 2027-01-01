<?php

namespace App\Services;

use App\Models\ClientBillingPlan;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Platform-wide (2026-12-08, per direct request: "super admin would handle
 * the plans and pricing"): mirrors BillingPlanManagementService's shape
 * exactly now -- super-admin-only, one shared price list every tenant's
 * Clients subscribe from, not a per-tenant one. Was tenant-owned before
 * this; client_billing_plans/client_billing_subscriptions had zero rows in
 * production at the time of the change, so there was nothing to migrate.
 */
class ClientBillingPlanManagementService
{
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'price' => ['required', 'numeric', 'min:0', 'max:99999999.99'],
            'annual_price' => ['nullable', 'numeric', 'min:0', 'max:99999999.99'],
            'currency' => ['nullable', 'string', 'size:3'],
            'shop_limit' => ['nullable', 'integer', 'min:1'],
            'features' => ['nullable', 'string', 'max:5000'],
            'is_active' => ['nullable', 'boolean'],
        ];
    }

    public function validated(Request $request): array
    {
        return $this->normalize($request->validate($this->rules()) + ['is_active' => true]);
    }

    public function create(array $data, User $user): ClientBillingPlan
    {
        abort_unless($user->isSuperAdmin(), 403);

        return ClientBillingPlan::create($this->normalize($data));
    }

    public function update(ClientBillingPlan $plan, array $data, User $user): ClientBillingPlan
    {
        $this->assertOwner($plan, $user);

        $plan->update($this->normalize($data));

        return $plan;
    }

    public function delete(ClientBillingPlan $plan, User $user): void
    {
        $this->assertOwner($plan, $user);

        if ($plan->clientSubscriptions()->exists()) {
            throw ValidationException::withMessages([
                'client_billing_plan' => 'This plan already has Client subscriptions. Deactivate it instead of deleting it.',
            ]);
        }

        $plan->delete();
    }

    public function normalize(array $data): array
    {
        // Priced in the owning tenant's currency (2027-01-01).
        $tenantCurrency = filled($data['tenant_id'] ?? null) ? Tenant::find($data['tenant_id'])?->currencyCode() : null;
        $data['currency'] = $tenantCurrency ?? strtoupper((string) ($data['currency'] ?? 'NGN'));
        $data['is_active'] = (bool) ($data['is_active'] ?? false);
        $data['shop_limit'] = filled($data['shop_limit'] ?? null) ? (int) $data['shop_limit'] : null;
        $data['annual_price'] = filled($data['annual_price'] ?? null) ? (float) $data['annual_price'] : null;

        $features = is_array($data['features'] ?? null)
            ? $data['features']
            : preg_split('/\r\n|\r|\n/', (string) ($data['features'] ?? ''));

        $data['features'] = collect($features)
            ->map(fn (string $feature): string => trim($feature))
            ->filter()
            ->values()
            ->all();

        return $data;
    }

    public function assertOwner(ClientBillingPlan $plan, User $user): void
    {
        abort_unless($user->isSuperAdmin(), 403);
    }
}
