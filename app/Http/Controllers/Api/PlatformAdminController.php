<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Coupon;
use App\Models\PlatformBillingPayment;
use App\Models\SecurityActivity;
use App\Models\Tenant;
use App\Models\WalletWithdrawal;
use App\Services\PlatformEmailSettingsService;
use App\Services\RenewalCouponService;
use App\Services\SecurityActivityReportService;
use App\Services\WalletWithdrawalService;
use App\Support\SubscriptionTimeline;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Super-admin platform screens for the app (2026-12-28): the wallet
 * withdrawal queue, a platform billing overview and the security activity
 * log. Each reuses the same service the web page does
 * (WalletWithdrawalService, SecurityActivityReportService), so an action
 * taken on the phone is identical to one taken on the web.
 */
class PlatformAdminController extends Controller
{
    public function withdrawals(Request $request): JsonResponse
    {
        $this->superAdminOnly($request);
        $status = (string) $request->query('status', 'pending');

        $withdrawals = WalletWithdrawal::query()
            ->with(['tenant', 'requestedBy', 'processedBy'])
            ->when($status !== 'all', fn ($q) => $q->where('status', $status))
            ->latest()
            ->paginate(30);

        $counts = WalletWithdrawal::query()
            ->selectRaw('status, count(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status');

        return response()->json([
            'data' => collect($withdrawals->items())->map(fn (WalletWithdrawal $w) => $this->withdrawalPayload($w))->values(),
            'meta' => [
                'current_page' => $withdrawals->currentPage(),
                'last_page' => $withdrawals->lastPage(),
                'total' => $withdrawals->total(),
                'counts' => [
                    'pending' => (int) ($counts['pending'] ?? 0),
                    'approved' => (int) ($counts['approved'] ?? 0),
                    'paid' => (int) ($counts['paid'] ?? 0),
                    'rejected' => (int) ($counts['rejected'] ?? 0),
                ],
            ],
        ]);
    }

    public function updateWithdrawal(Request $request, WalletWithdrawal $withdrawal, WalletWithdrawalService $service): JsonResponse
    {
        $this->superAdminOnly($request);
        $data = $request->validate([
            'action' => ['required', Rule::in(['approve', 'reject', 'mark_paid'])],
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);
        $notes = filled($data['notes'] ?? null) ? $data['notes'] : null;

        try {
            match ($data['action']) {
                'approve' => $service->approve($withdrawal, $request->user(), $notes),
                'reject' => $service->reject($withdrawal, $request->user(), $notes),
                'mark_paid' => $service->markPaid($withdrawal, $request->user(), $notes),
            };
        } catch (ValidationException $e) {
            return response()->json([
                'message' => collect($e->errors())->flatten()->first() ?? 'Could not update this request.',
                'errors' => $e->errors(),
            ], 422);
        }

        $label = match ($data['action']) {
            'approve' => 'Withdrawal approved',
            'reject' => 'Withdrawal rejected and refunded to the wallet',
            'mark_paid' => 'Withdrawal marked paid',
        };

        return response()->json([
            'message' => $label,
            'data' => $this->withdrawalPayload($withdrawal->refresh()->load(['tenant', 'requestedBy', 'processedBy'])),
        ]);
    }

    public function billing(Request $request): JsonResponse
    {
        $this->superAdminOnly($request);

        $tenants = Tenant::query()->with('currentBillingSubscription.billingPlan')->orderBy('company_name')->get();
        $states = ['trial' => 0, 'active' => 0, 'ending_soon' => 0, 'lapsed' => 0, 'none' => 0];
        $attention = [];

        foreach ($tenants as $tenant) {
            $sub = $tenant->currentBillingSubscription;
            $summary = SubscriptionTimeline::summary($sub, $sub?->billingPlan?->name, route('admin.tenants.index'));

            if ($summary['state'] === 'none') {
                $states['none']++;
            } elseif ($summary['state'] === 'lapsed') {
                $states['lapsed']++;
            } elseif ($summary['state'] === 'ending_soon') {
                $states['ending_soon']++;
            } elseif ($summary['is_trial']) {
                $states['trial']++;
            } else {
                $states['active']++;
            }

            if (in_array($summary['state'], ['lapsed', 'ending_soon'], true) && $tenant->is_active) {
                $attention[] = [
                    'id' => $tenant->id,
                    'company_name' => $tenant->company_name,
                    'subscription' => $summary,
                ];
            }
        }

        usort($attention, fn (array $a, array $b): int => ($a['subscription']['days_left'] ?? -9999) <=> ($b['subscription']['days_left'] ?? -9999));

        $payments = PlatformBillingPayment::query();
        $monthStart = now()->startOfMonth();

        return response()->json([
            'tenants' => [
                'total' => $tenants->count(),
                ...$states,
            ],
            'attention' => $attention,
            'payments' => [
                'revenue_this_month' => (float) (clone $payments)->where('status', 'successful')->where('paid_at', '>=', $monthStart)->sum('amount'),
                'revenue_total' => (float) (clone $payments)->where('status', 'successful')->sum('amount'),
                'successful' => (clone $payments)->where('status', 'successful')->count(),
                'pending' => (clone $payments)->where('status', 'pending')->count(),
                'failed' => (clone $payments)->whereIn('status', ['failed', 'verification_failed'])->count(),
            ],
            'recent_payments' => PlatformBillingPayment::query()
                ->with(['tenant', 'billingPlan'])
                ->latest('id')
                ->limit(25)
                ->get()
                ->map(fn (PlatformBillingPayment $p): array => [
                    'id' => $p->id,
                    'tenant_id' => $p->tenant_id,
                    'tenant_name' => $p->tenant?->company_name,
                    'plan' => $p->billingPlan?->name,
                    'amount' => (float) $p->amount,
                    'currency' => $p->currency,
                    'status' => $p->status,
                    'provider' => $p->provider,
                    'tx_ref' => $p->tx_ref,
                    'paid_at' => $p->paid_at?->toIso8601String(),
                    'created_at' => $p->created_at?->toIso8601String(),
                ])
                ->values(),
        ]);
    }

    public function securityActivity(Request $request, SecurityActivityReportService $reports): JsonResponse
    {
        $this->superAdminOnly($request);

        $filters = $reports->filters($request->only(['search', 'action_group', 'action', 'attention', 'tenant_id', 'date_preset']));
        $activities = $reports->query($request->user(), $filters)->latest('created_at')->paginate(30);

        return response()->json([
            'data' => collect($activities->items())->map(fn (SecurityActivity $a): array => [
                'id' => $a->id,
                'action' => $a->action,
                'action_label' => $reports->actionLabel($a->action),
                'label' => $a->label,
                'needs_attention' => $reports->priorityForAction($a->action) === 'attention',
                'user_name' => $a->user?->name,
                'user_email' => $a->user?->email,
                'tenant_name' => $a->tenant?->company_name,
                'ip_address' => $a->ip_address,
                'user_agent' => $a->user_agent,
                'created_at' => $a->created_at?->toIso8601String(),
            ])->values(),
            'meta' => [
                'current_page' => $activities->currentPage(),
                'last_page' => $activities->lastPage(),
                'total' => $activities->total(),
                'summary' => $reports->summary($request->user()),
                'groups' => collect($reports->actionGroups())->map(fn ($label, $key) => ['key' => $key, 'label' => $label])->values(),
                'date_presets' => collect($reports->datePresets())->map(fn ($label, $key) => ['key' => (string) $key, 'label' => $label])->values(),
            ],
        ]);
    }

    /** Which kinds of email the platform sends (2026-12-28), see PlatformEmailSettingsService. */
    public function emailSettings(Request $request, PlatformEmailSettingsService $settings): JsonResponse
    {
        $this->superAdminOnly($request);

        return response()->json(['data' => $this->emailSettingsPayload($settings)]);
    }

    public function updateEmailSettings(Request $request, PlatformEmailSettingsService $settings): JsonResponse
    {
        $this->superAdminOnly($request);
        $rules = collect(PlatformEmailSettingsService::catalog())->mapWithKeys(fn ($meta, $key) => [$key => ['required', 'boolean']])->all();
        $settings->update($request->validate($rules), $request->user());

        return response()->json(['message' => 'Email settings saved', 'data' => $this->emailSettingsPayload($settings)]);
    }

    /** @return array<int, array<string, mixed>> */
    private function emailSettingsPayload(PlatformEmailSettingsService $settings): array
    {
        $values = $settings->settings();

        return collect(PlatformEmailSettingsService::catalog())
            ->map(fn (array $meta, string $key): array => ['key' => $key, 'enabled' => $values[$key]] + $meta)
            ->values()
            ->all();
    }

    /** The renewal coupon for all tenants (2026-12-28), see RenewalCouponService. */
    public function renewalCoupon(Request $request, RenewalCouponService $renewal): JsonResponse
    {
        $this->superAdminOnly($request);

        return response()->json($this->renewalCouponPayload($renewal));
    }

    public function updateRenewalCoupon(Request $request, RenewalCouponService $renewal): JsonResponse
    {
        $this->superAdminOnly($request);
        $data = $request->validate(['coupon_id' => ['nullable', 'integer', 'exists:coupons,id']]);
        $renewal->setGlobal($data['coupon_id'] ?? null, $request->user());

        return response()->json(['message' => filled($data['coupon_id'] ?? null) ? 'Renewal coupon saved' : 'Renewal coupon removed'] + $this->renewalCouponPayload($renewal));
    }

    /** @return array<string, mixed> */
    private function renewalCouponPayload(RenewalCouponService $renewal): array
    {
        return [
            'coupon_id' => $renewal->globalCouponId(),
            'coupons' => Coupon::query()->where('is_active', true)->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))->orderBy('code')->get()
                ->map(fn (Coupon $c): array => ['id' => $c->id, 'code' => $c->code, 'summary' => $renewal->describe($c)])->values(),
        ];
    }

    private function superAdminOnly(Request $request): void
    {
        abort_unless($request->user()?->isSuperAdmin(), 403);
    }

    /** @return array<string, mixed> */
    private function withdrawalPayload(WalletWithdrawal $w): array
    {
        return [
            'id' => $w->id,
            'tenant_id' => $w->tenant_id,
            'tenant_name' => $w->tenant?->company_name,
            'tenant_phone' => $w->tenant?->contact_phone,
            'amount' => (float) $w->amount,
            'fee_amount' => (float) $w->fee_amount,
            'gross_amount' => $w->grossAmount(),
            'bank_name' => $w->bank_name,
            'account_number' => $w->account_number,
            'account_name' => $w->account_name,
            'status' => $w->status,
            'admin_notes' => $w->admin_notes,
            'requested_by' => $w->requestedBy?->name,
            'processed_by' => $w->processedBy?->name,
            'processed_at' => $w->processed_at?->toIso8601String(),
            'created_at' => $w->created_at?->toIso8601String(),
        ];
    }
}
