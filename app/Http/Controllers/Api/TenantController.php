<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\BillingPlan;
use App\Models\Tenant;
use App\Services\TenantManagementService;
use App\Support\SubscriptionTimeline;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Super admins manage tenants from the app (2026-12-27): list and search
 * tenants, see each one's plan and subscription end, change the plan or end
 * date (e.g. shorten a trial), switch a tenant on or off, and send the owner
 * a password reset link. Everything goes through TenantManagementService,
 * the same as the web Tenants page.
 */
class TenantController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $this->superAdminOnly($request);
        $search = trim((string) $request->query('search', ''));
        $state = (string) $request->query('state', '');

        $tenants = Tenant::query()
            ->with('currentBillingSubscription.billingPlan')
            ->withCount(['shops'])
            ->when($search !== '', fn ($q) => $q->where(fn ($w) => $w
                ->where('company_name', 'like', "%{$search}%")
                ->orWhere('owner_email', 'like', "%{$search}%")))
            ->orderBy('company_name')
            ->get()
            ->map(fn (Tenant $tenant): array => $this->summary($tenant))
            ->when($state !== '', fn ($list) => $list->filter(fn (array $t): bool => $t['subscription']['state'] === $state || ($state === 'trial' && $t['subscription']['is_trial'])))
            ->values();

        return response()->json(['data' => $tenants]);
    }

    public function show(Request $request, Tenant $tenant): JsonResponse
    {
        $this->superAdminOnly($request);
        $tenant->load('currentBillingSubscription.billingPlan')->loadCount('shops');

        return response()->json([
            'data' => $this->summary($tenant),
            'plans' => BillingPlan::query()->where('is_active', true)->orderBy('monthly_price')->get(['id', 'name', 'monthly_price', 'currency']),
        ]);
    }

    public function setPlan(Request $request, Tenant $tenant, TenantManagementService $tenants): JsonResponse
    {
        $data = $request->validate(['billing_plan_id' => ['required', 'integer', 'exists:billing_plans,id']]);
        $tenants->setBillingPlan($tenant, (int) $data['billing_plan_id'], $request->user());

        return $this->show($request, $tenant->refresh());
    }

    public function setEndDate(Request $request, Tenant $tenant, TenantManagementService $tenants): JsonResponse
    {
        $data = $request->validate(['ends_on' => ['required', 'date']]);
        $tenants->setSubscriptionEndDate($tenant, $data['ends_on'], $request->user());

        return $this->show($request, $tenant->refresh());
    }

    public function setActive(Request $request, Tenant $tenant): JsonResponse
    {
        $this->superAdminOnly($request);
        $data = $request->validate(['is_active' => ['required', 'boolean']]);

        $tenant->forceFill(['is_active' => (bool) $data['is_active']])->save();
        // Same as the web form: the owner's login follows the tenant.
        app(TenantManagementService::class)->ownerUserFor($tenant)?->forceFill(['is_active' => (bool) $data['is_active']])->save();

        return $this->show($request, $tenant->refresh());
    }

    public function sendResetLink(Request $request, Tenant $tenant, TenantManagementService $tenants): JsonResponse
    {
        try {
            $message = $tenants->sendOwnerResetLink($tenant, $request->user());
        } catch (ValidationException $e) {
            return response()->json(['message' => collect($e->errors())->flatten()->first() ?? 'Could not send the link.'], 422);
        }

        return response()->json(['message' => $message]);
    }

    private function superAdminOnly(Request $request): void
    {
        abort_unless($request->user()?->isSuperAdmin(), 403);
    }

    /** @return array<string, mixed> */
    private function summary(Tenant $tenant): array
    {
        $subscription = $tenant->currentBillingSubscription;

        return [
            'id' => $tenant->id,
            'company_name' => $tenant->company_name,
            'owner_email' => $tenant->owner_email,
            'contact_phone' => $tenant->contact_phone,
            'is_active' => (bool) $tenant->is_active,
            'shops_count' => (int) ($tenant->shops_count ?? 0),
            'created_at' => $tenant->created_at?->toIso8601String(),
            'subscription' => SubscriptionTimeline::summary($subscription, $subscription?->billingPlan?->name, route('admin.tenants.index')),
        ];
    }
}
