<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\BillingPlan;
use App\Models\Coupon;
use App\Models\PlatformBillingPayment;
use App\Models\Tenant;
use App\Services\BillingReminderService;
use App\Services\RenewalCouponService;
use App\Services\TenantManagementService;
use App\Support\SubscriptionTimeline;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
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

        return response()->json([
            'data' => $tenants,
            'plans' => BillingPlan::query()->where('is_active', true)->orderBy('monthly_price')->get(['id', 'name', 'monthly_price', 'currency']),
        ]);
    }

    /**
     * Create a tenant from the app (2026-12-28): the same
     * TenantManagementService::create() the web form uses (the owner gets
     * an email with a temporary password), plus an optional free trial on
     * a chosen plan.
     */
    public function store(Request $request, TenantManagementService $tenants): JsonResponse
    {
        $this->superAdminOnly($request);
        $extra = $request->validate([
            'billing_plan_id' => ['nullable', 'integer', 'exists:billing_plans,id'],
            'trial_days' => ['nullable', 'integer', 'min:0', 'max:365'],
        ]);
        $plan = filled($extra['billing_plan_id'] ?? null) ? BillingPlan::find($extra['billing_plan_id']) : null;

        $data = Validator::make([
            'company_name' => $request->input('company_name'),
            'owner_email' => $request->input('owner_email'),
            'contact_phone' => $request->input('contact_phone'),
            'subscription_plan' => $plan?->name ?? 'basic',
            'brand_color' => '#0f766e',
            'is_active' => true,
            'online_payments_enabled' => true,
        ], $tenants->rules())->validate();

        $tenant = $tenants->create($data, $request->user());

        $trialDays = (int) ($extra['trial_days'] ?? 0);
        if ($plan && $trialDays > 0) {
            $tenants->startTrial($tenant, $plan->id, $trialDays, $request->user());
        }

        return response()->json(['message' => 'Tenant created. The owner has been emailed a temporary password.'] + $this->show($request, $tenant->refresh())->getData(true), 201);
    }

    /** The coupon offered to this tenant on renewal; null clears it (2026-12-28). */
    public function setRenewalCoupon(Request $request, Tenant $tenant, RenewalCouponService $renewal): JsonResponse
    {
        $this->superAdminOnly($request);
        $data = $request->validate(['coupon_id' => ['nullable', 'integer', 'exists:coupons,id']]);
        $renewal->setForTenant($tenant, $data['coupon_id'] ?? null, $request->user());

        return response()->json(['message' => filled($data['coupon_id'] ?? null) ? 'Renewal coupon set' : 'Renewal coupon removed'] + $this->show($request, $tenant->refresh())->getData(true));
    }

    /** Send this tenant a renewal reminder now (2026-12-28). */
    public function sendReminder(Request $request, Tenant $tenant, BillingReminderService $reminders): JsonResponse
    {
        $this->superAdminOnly($request);
        $count = $reminders->sendNow($tenant, $request->user());

        return response()->json(['message' => 'Reminder sent to '.$count.' '.($count === 1 ? 'admin' : 'admins').'.']);
    }

    /** Record a renewal paid outside the app (cash, bank transfer). */
    public function recordPayment(Request $request, Tenant $tenant, TenantManagementService $tenants): JsonResponse
    {
        $this->superAdminOnly($request);
        $data = $request->validate([
            'billing_plan_id' => ['required', 'integer', 'exists:billing_plans,id'],
            'months' => ['required', 'integer', 'min:1', 'max:24'],
            'amount' => ['nullable', 'numeric', 'min:0'],
            'method' => ['required', Rule::in(['cash', 'bank_transfer', 'other'])],
            'reference' => ['nullable', 'string', 'max:255'],
            'note' => ['nullable', 'string', 'max:1000'],
            'coupon_code' => ['nullable', 'string', 'max:50'],
        ]);

        $payment = $tenants->recordOfflinePayment($tenant, $data, $request->user());
        $ends = $payment->tenantBillingSubscription?->current_period_ends_at?->format('j M Y');

        return response()->json(['message' => 'Payment recorded'.($ends ? ". Subscription now runs to {$ends}." : '.')] + $this->show($request, $tenant->refresh())->getData(true));
    }

    public function show(Request $request, Tenant $tenant): JsonResponse
    {
        $this->superAdminOnly($request);
        $tenant->load('currentBillingSubscription.billingPlan')->loadCount('shops');

        return response()->json([
            'data' => $this->summary($tenant),
            'plans' => BillingPlan::query()->where('is_active', true)->orderBy('monthly_price')->get(['id', 'name', 'monthly_price', 'currency']),
            // Renewal coupon (2026-12-28): this tenant's own pick, what they're actually offered, and the choices.
            'renewal_coupon' => [
                'tenant_coupon_id' => $tenant->renewal_coupon_id,
                'offer' => app(RenewalCouponService::class)->offerFor($tenant),
            ],
            'coupons' => Coupon::query()->where('is_active', true)->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))->orderBy('code')->get()
                ->map(fn (Coupon $c): array => ['id' => $c->id, 'code' => $c->code, 'summary' => app(RenewalCouponService::class)->describe($c)])->values(),
            // Pick the 10 newest ids first, then load those rows: sorting whole
            // rows (large JSON payloads) ran MySQL out of sort memory (2026-12-28).
            'payments' => PlatformBillingPayment::query()->with('billingPlan')
                ->whereIn('id', PlatformBillingPayment::query()->where('tenant_id', $tenant->id)->orderByDesc('id')->limit(10)->pluck('id'))
                ->orderByDesc('id')
                ->get()
                ->map(fn (PlatformBillingPayment $p): array => [
                    'id' => $p->id,
                    'plan' => $p->billingPlan?->name,
                    'amount' => (float) $p->amount,
                    'currency' => $p->currency,
                    'status' => $p->status,
                    'provider' => $p->provider,
                    'method' => $p->payload['method'] ?? null,
                    'reference' => $p->provider_reference,
                    'paid_at' => $p->paid_at?->toIso8601String(),
                    'created_at' => $p->created_at?->toIso8601String(),
                ])->values(),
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
