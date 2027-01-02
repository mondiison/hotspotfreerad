<?php

namespace App\Services;

use App\Models\Expense;
use App\Models\Package;
use App\Models\Payment;
use App\Models\Shop;
use App\Models\Tenant;
use App\Models\User;
use App\Models\Voucher;
use App\Support\DisplayTime;
use App\Support\PaymentGatewayCatalog;
use App\Support\TenantAccess;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Validator;

class SalesReportService
{
    public function build(User $user, array $input): array
    {
        $filters = $this->filters($input);
        // Calendar math below is in the viewer's zone; queries convert back (step 2c).
        $from = DisplayTime::toDisplay($filters['from_date']);
        $to = DisplayTime::toDisplay($filters['to_date']);
        $group = $filters['group'];

        // 2026-12-11, direct request ("report section with statistic of
        // expenses, income per shop filter available"): resolved against
        // TenantAccess::scopeShops() rather than trusted as-submitted, so a
        // shop_id belonging to another tenant silently falls back to "every
        // shop this user can see" instead of leaking or erroring.
        // tenant_id (2027-01-02, the super admin's Home filter) only narrows what
        // TenantAccess already allows, so for anyone else it is a no-op or empty.
        $tenantId = $filters['tenant_id'];
        $shops = TenantAccess::scopeShops(Shop::query(), $user)
            ->when($tenantId, fn ($query) => $query->where('tenant_id', $tenantId))
            ->orderBy('name')
            ->get(['id', 'name', 'tenant_id']);
        $shopId = $filters['shop_id'] && $shops->contains('id', $filters['shop_id']) ? $filters['shop_id'] : null;

        // 2026-12-18 (Phase 1 reports): plan and operator filters. Both are
        // resolved against what this user can actually see, the same way
        // shop_id is, so a stale or foreign id silently means "all".
        $packages = TenantAccess::scopePackages(Package::query(), $user)
            ->where('is_system', false)
            ->when($shopId, fn ($query) => $query->where('shop_id', $shopId))
            ->orderBy('name')
            ->get(['id', 'name', 'shop_id']);
        $packageId = $filters['package_id'] && $packages->contains('id', $filters['package_id']) ? $filters['package_id'] : null;
        $operators = $this->operatorOptions($user);
        $operator = $this->resolveOperator($filters['operator'], $operators);

        $paymentsBetween = fn (Carbon $start, Carbon $end) => $this->filteredPayments($user, $shopId, $packageId, $operator, $tenantId)
            ->where(function ($query) use ($start, $end): void {
                $query
                    ->whereBetween('paid_at', [DisplayTime::toApp($start), DisplayTime::toApp($end)])
                    ->orWhere(function ($query) use ($start, $end): void {
                        $query
                            ->whereNull('paid_at')
                            ->whereBetween('created_at', [DisplayTime::toApp($start), DisplayTime::toApp($end)]);
                    });
            });

        $payments = $paymentsBetween($from, $to)
            ->with(['shop.tenant', 'package', 'voucher.soldBy'])
            ->oldest('paid_at')
            ->oldest()
            ->get();

        // The same-length window immediately before this one, for "vs
        // previous period" -- same shop/plan/operator filters.
        // Report ranges are always whole days, so compare whole days (a
        // seconds diff drifts by a day because endOfDay() carries
        // microseconds).
        $periodDays = (int) $from->copy()->startOfDay()->diffInDays($to->copy()->startOfDay()) + 1;
        $previousFrom = $from->copy()->subDays($periodDays)->startOfDay();
        $previousTo = $from->copy()->subDay()->endOfDay();
        $previousPayments = $paymentsBetween($previousFrom, $previousTo)->get();

        $grossRevenue = $payments->sum(fn (Payment $payment) => $this->grossAmount($payment));
        $shopRows = $payments
            ->groupBy(fn (Payment $payment) => $payment->shop?->name ?? 'Deleted shop')
            ->map(function ($groupedPayments, string $shopName) use ($grossRevenue): array {
                $revenue = $groupedPayments->sum(fn (Payment $payment) => $this->grossAmount($payment));

                return [
                    'shop' => $shopName,
                    'sales_count' => $groupedPayments->count(),
                    'revenue' => $revenue,
                    'share' => $grossRevenue > 0 ? round(($revenue / $grossRevenue) * 100, 1) : null,
                    'platform_fee' => $groupedPayments->sum(fn (Payment $payment) => $this->platformFee($payment)),
                    'tenant_net' => $groupedPayments->sum(fn (Payment $payment) => $this->tenantNet($payment)),
                ];
            })
            ->sortByDesc('revenue')
            ->values();
        $packageRows = $payments
            ->groupBy(fn (Payment $payment) => ($payment->package_id ?: 'deleted').'-'.($payment->shop_id ?: 'deleted'))
            ->map(function ($groupedPayments) use ($grossRevenue): array {
                $payment = $groupedPayments->first();
                $revenue = $groupedPayments->sum(fn (Payment $payment) => $this->grossAmount($payment));

                return [
                    'package' => $payment->package?->name ?? 'Deleted package',
                    'shop' => $payment->shop?->name ?? 'Deleted shop',
                    'sales_count' => $groupedPayments->count(),
                    'average_sale' => $groupedPayments->avg(fn (Payment $payment) => $this->grossAmount($payment)) ?? 0,
                    'revenue' => $revenue,
                    'share' => $grossRevenue > 0 ? round(($revenue / $grossRevenue) * 100, 1) : null,
                    'platform_fee' => $groupedPayments->sum(fn (Payment $payment) => $this->platformFee($payment)),
                    'tenant_net' => $groupedPayments->sum(fn (Payment $payment) => $this->tenantNet($payment)),
                ];
            })
            ->sortByDesc('revenue')
            ->values();

        // Expense belongs to Tenant only -- it has no shop_id at all (expenses
        // like rent/staff salaries aren't attributed to one specific hotspot
        // location in this app's data model), so a shop filter can only ever
        // narrow the income side below; the view surfaces this plainly
        // rather than silently implying a per-shop expense breakdown exists.
        $expenses = TenantAccess::scopeExpenses(
            Expense::query()->with('category'),
            $user
        )
            ->when($tenantId, fn ($query) => $query->where('tenant_id', $tenantId))
            ->whereBetween('incurred_on', [$from->toDateString(), $to->toDateString()])
            ->get();
        $expensePeriods = $expenses
            ->groupBy(fn (Expense $expense) => $this->periodKey($expense->incurred_on, $group))
            ->map(fn ($groupedExpenses) => $groupedExpenses->sum(fn (Expense $expense) => (float) $expense->amount));
        $rows = $payments
            ->groupBy(fn (Payment $payment) => $this->periodKey(($payment->paid_at ?? $payment->created_at)->displayTz(), $group))
            ->map(function ($groupedPayments, string $period) use ($expensePeriods): array {
                $tenantNet = $groupedPayments->sum(fn (Payment $payment) => $this->tenantNet($payment));
                $expenses = (float) ($expensePeriods->get($period) ?? 0);
                $profit = $tenantNet - $expenses;

                return [
                    'period' => $period,
                    'sales_count' => $groupedPayments->count(),
                    'revenue' => $groupedPayments->sum(fn (Payment $payment) => $this->grossAmount($payment)),
                    'platform_fee' => $groupedPayments->sum(fn (Payment $payment) => $this->platformFee($payment)),
                    'tenant_net' => $tenantNet,
                    'expenses' => $expenses,
                    'estimated_profit' => $profit,
                    'profit_margin' => $tenantNet > 0 ? round(($profit / $tenantNet) * 100, 1) : null,
                    'average_sale' => $groupedPayments->avg(fn (Payment $payment) => $this->grossAmount($payment)) ?? 0,
                ];
            })
            ->values();
        $expenseRows = $expenses
            ->groupBy(fn (Expense $expense) => $expense->expense_category_id ? 'category-'.$expense->expense_category_id : 'uncategorized')
            ->map(function ($groupedExpenses) use ($from, $to): array {
                $expense = $groupedExpenses->first();
                $amount = $groupedExpenses->sum(fn (Expense $expense) => (float) $expense->amount);
                $budget = $expense?->category?->monthly_budget
                    ? $this->proratedBudget((float) $expense->category->monthly_budget, $from, $to)
                    : null;

                return [
                    'category' => $expense?->category?->name ?? 'Uncategorized',
                    'count' => $groupedExpenses->count(),
                    'amount' => $amount,
                    'budget' => $budget,
                    'variance' => is_null($budget) ? null : $budget - $amount,
                    'usage' => $budget && $budget > 0 ? round(($amount / $budget) * 100, 1) : null,
                ];
            })
            ->sortByDesc('amount')
            ->values();
        $channelRows = $payments
            ->groupBy(fn (Payment $payment) => PaymentGatewayCatalog::isOnlineProvider($payment->provider) ? 'online' : 'offline')
            ->map(fn ($groupedPayments, string $channel): array => [
                'channel' => $channel,
                'label' => $channel === 'online' ? 'Online checkout' : 'Offline (vouchers, cash, manual)',
                'sales_count' => $groupedPayments->count(),
                'revenue' => $groupedPayments->sum(fn (Payment $payment) => $this->grossAmount($payment)),
            ])
            ->sortByDesc('revenue')
            ->values();
        $operatorRows = $payments
            ->groupBy(fn (Payment $payment) => $this->operatorKey($payment))
            ->map(function ($groupedPayments, string $key) use ($grossRevenue): array {
                $revenue = $groupedPayments->sum(fn (Payment $payment) => $this->grossAmount($payment));

                return [
                    'key' => $key,
                    'operator' => $this->operatorLabel($key, $groupedPayments->first()),
                    'sales_count' => $groupedPayments->count(),
                    'revenue' => $revenue,
                    'share' => $grossRevenue > 0 ? round(($revenue / $grossRevenue) * 100, 1) : null,
                ];
            })
            ->sortByDesc('revenue')
            ->values();
        $previousRevenue = $previousPayments->sum(fn (Payment $payment) => $this->grossAmount($payment));

        $expenseTotal = $expenses->sum(fn (Expense $expense) => (float) $expense->amount);
        $tenantNet = $payments->sum(fn (Payment $payment) => $this->tenantNet($payment));
        $estimatedProfit = $tenantNet - $expenseTotal;

        return [
            'filters' => [
                'preset' => $filters['preset'],
                'from' => $from->toDateString(),
                'to' => $to->toDateString(),
                'group' => $group,
                'tenant_id' => $tenantId,
                // Whose money this is: the chosen tenant, the chosen shop's tenant,
                // or the viewer's own (null for a super admin looking at everyone).
                'currency' => ($tenantId ? Tenant::find($tenantId) : ($shopId ? Shop::find($shopId)?->tenant : $user->tenant))?->currencyCode(),
                'shop_id' => $shopId,
                'package_id' => $packageId,
                'operator' => $operator,
            ],
            'presets' => $this->presets(),
            'shops' => $shops,
            'packages' => $packages->map(fn (Package $package): array => ['id' => $package->id, 'name' => $package->name])->values(),
            'operators' => $operators,
            'summary' => [
                'sales_count' => $payments->count(),
                'revenue' => $grossRevenue,
                'platform_fee' => $payments->sum(fn (Payment $payment) => $this->platformFee($payment)),
                'tenant_net' => $tenantNet,
                'expenses' => $expenseTotal,
                'estimated_profit' => $estimatedProfit,
                'profit_margin' => $tenantNet > 0 ? round(($estimatedProfit / $tenantNet) * 100, 1) : null,
                'average_sale' => $payments->avg(fn (Payment $payment) => $this->grossAmount($payment)) ?? 0,
                'period_count' => $rows->count(),
                'previous_revenue' => $previousRevenue,
                'previous_sales_count' => $previousPayments->count(),
                'revenue_change' => $previousRevenue > 0 ? round((($grossRevenue - $previousRevenue) / $previousRevenue) * 100, 1) : null,
                'previous_from' => $previousFrom->toDateString(),
                'previous_to' => $previousTo->toDateString(),
            ],
            'rows' => $rows,
            'shopRows' => $shopRows,
            'packageRows' => $packageRows,
            'expenseRows' => $expenseRows,
            'channelRows' => $channelRows,
            'operatorRows' => $operatorRows,
        ];
    }

    public function filters(array $input): array
    {
        $data = Validator::make($input, [
            'preset' => ['nullable', 'in:today,last_7_days,this_month,last_month,this_year'],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date', 'after_or_equal:from'],
            'group' => ['nullable', 'in:day,month,year'],
            'tenant_id' => ['nullable', 'integer'],
            'shop_id' => ['nullable', 'integer'],
            'package_id' => ['nullable', 'integer'],
            'operator' => ['nullable', 'string', 'max:20'],
        ])->validate();

        $preset = $data['preset'] ?? null;
        if ($preset) {
            [$from, $to, $defaultGroup] = $this->presetRange($preset);
            $group = $data['group'] ?? $defaultGroup;
        } else {
            $group = $data['group'] ?? 'day';
            $from = filled($data['from'] ?? null)
                ? Carbon::parse($data['from'], DisplayTime::zone())->startOfDay()
                : DisplayTime::now()->startOfMonth();
            $to = filled($data['to'] ?? null)
                ? Carbon::parse($data['to'], DisplayTime::zone())->endOfDay()
                : DisplayTime::now()->endOfDay();
        }

        return [
            'preset' => $preset,
            'from' => $from->toDateString(),
            'to' => $to->toDateString(),
            'from_date' => DisplayTime::toApp($from),
            'to_date' => DisplayTime::toApp($to),
            'group' => $group,
            'tenant_id' => filled($data['tenant_id'] ?? null) ? (int) $data['tenant_id'] : null,
            'shop_id' => filled($data['shop_id'] ?? null) ? (int) $data['shop_id'] : null,
            'package_id' => filled($data['package_id'] ?? null) ? (int) $data['package_id'] : null,
            'operator' => filled($data['operator'] ?? null) ? (string) $data['operator'] : null,
        ];
    }

    /** Operator filter values that aren't a user id. */
    public const OPERATOR_ONLINE = 'online';

    public const OPERATOR_UNATTRIBUTED = 'unattributed';

    /**
     * Who sold it: only voucher sales record a seller (vouchers.sold_by_user_id).
     * Online checkouts have no operator and get their own "Online
     * (self-serve)" bucket; anything else (a voucher redeemed without being
     * marked sold, POS/PPPoE manual entries) is "Unattributed".
     *
     * @return list<array{value: string, label: string}>
     */
    public function operatorOptions(User $user): array
    {
        $sellerIds = TenantAccess::scopeVouchers(Voucher::query(), $user)
            ->whereNotNull('sold_by_user_id')
            ->distinct()
            ->pluck('sold_by_user_id');

        $sellers = User::query()
            ->whereIn('id', $sellerIds)
            ->orderBy('name')
            ->get(['id', 'name'])
            ->map(fn (User $seller): array => ['value' => (string) $seller->id, 'label' => $seller->name]);

        return [
            ['value' => self::OPERATOR_ONLINE, 'label' => 'Online (self-serve)'],
            ...$sellers->all(),
            ['value' => self::OPERATOR_UNATTRIBUTED, 'label' => 'Unattributed (not marked sold)'],
        ];
    }

    private function resolveOperator(?string $operator, array $options): ?string
    {
        return $operator !== null && collect($options)->contains('value', $operator) ? $operator : null;
    }

    private function filteredPayments(User $user, ?int $shopId, ?int $packageId, ?string $operator, ?int $tenantId = null): Builder
    {
        $online = PaymentGatewayCatalog::onlineProviderKeys();

        return TenantAccess::scopePayments(Payment::query()->where('status', 'successful'), $user)
            ->when($tenantId, fn ($query) => $query->whereHas('shop', fn ($shop) => $shop->where('tenant_id', $tenantId)))
            ->when($shopId, fn ($query) => $query->where('shop_id', $shopId))
            ->when($packageId, fn ($query) => $query->where('package_id', $packageId))
            ->when($operator === self::OPERATOR_ONLINE, fn ($query) => $query->whereIn('provider', $online))
            ->when($operator === self::OPERATOR_UNATTRIBUTED, fn ($query) => $query
                ->whereNotIn('provider', $online)
                ->whereDoesntHave('voucher', fn ($voucher) => $voucher->whereNotNull('sold_by_user_id')))
            ->when($operator !== null && ctype_digit($operator), fn ($query) => $query
                ->whereHas('voucher', fn ($voucher) => $voucher->where('sold_by_user_id', (int) $operator)));
    }

    private function operatorKey(Payment $payment): string
    {
        if (PaymentGatewayCatalog::isOnlineProvider($payment->provider)) {
            return self::OPERATOR_ONLINE;
        }

        return $payment->voucher?->sold_by_user_id
            ? (string) $payment->voucher->sold_by_user_id
            : self::OPERATOR_UNATTRIBUTED;
    }

    private function operatorLabel(string $key, Payment $payment): string
    {
        return match ($key) {
            self::OPERATOR_ONLINE => 'Online (self-serve)',
            self::OPERATOR_UNATTRIBUTED => 'Unattributed (not marked sold)',
            default => $payment->voucher?->soldBy?->name ?? 'Former user',
        };
    }

    public function presets(): array
    {
        return [
            'today' => ['label' => 'Today', 'group' => 'day'],
            'last_7_days' => ['label' => '7 days', 'group' => 'day'],
            'this_month' => ['label' => 'This month', 'group' => 'day'],
            'last_month' => ['label' => 'Last month', 'group' => 'day'],
            'this_year' => ['label' => 'This year', 'group' => 'month'],
        ];
    }

    public function queryParams(array $filters): array
    {
        return array_filter([
            'preset' => $filters['preset'],
            'from' => $filters['preset'] ? null : $filters['from'],
            'to' => $filters['preset'] ? null : $filters['to'],
            'group' => $filters['group'],
            'tenant_id' => $filters['tenant_id'] ?? null,
            'shop_id' => $filters['shop_id'] ?? null,
            'package_id' => $filters['package_id'] ?? null,
            'operator' => $filters['operator'] ?? null,
        ], fn ($value) => filled($value));
    }

    public function formatMargin(?float $margin): string
    {
        return is_null($margin) ? 'No sales' : $margin.'%';
    }

    public function formatBudgetUsage(?float $usage): string
    {
        return is_null($usage) ? 'No budget' : $usage.'%';
    }

    private function presetRange(string $preset): array
    {
        $today = DisplayTime::now();

        return match ($preset) {
            'today' => [
                $today->copy()->startOfDay(),
                $today->copy()->endOfDay(),
                'day',
            ],
            'last_7_days' => [
                $today->copy()->subDays(6)->startOfDay(),
                $today->copy()->endOfDay(),
                'day',
            ],
            'last_month' => [
                $today->copy()->subMonthNoOverflow()->startOfMonth(),
                $today->copy()->subMonthNoOverflow()->endOfMonth(),
                'day',
            ],
            'this_year' => [
                $today->copy()->startOfYear(),
                $today->copy()->endOfDay(),
                'month',
            ],
            default => [
                $today->copy()->startOfMonth(),
                $today->copy()->endOfDay(),
                'day',
            ],
        };
    }

    private function periodKey(Carbon $date, string $group): string
    {
        return match ($group) {
            'year' => $date->format('Y'),
            'month' => $date->format('Y-m'),
            default => $date->format('Y-m-d'),
        };
    }

    private function grossAmount(Payment $payment): float
    {
        // A null gross_amount reads back as the string "0.00" (decimal cast),
        // which is truthy, so `?:` never fell back to amount.
        $gross = (float) $payment->gross_amount;

        return $gross > 0.0 ? $gross : (float) $payment->amount;
    }

    private function proratedBudget(float $monthlyBudget, Carbon $from, Carbon $to): float
    {
        $budget = 0.0;
        $cursor = $from->copy()->startOfMonth();

        while ($cursor->lte($to)) {
            $monthStart = $cursor->copy()->startOfMonth();
            $monthEnd = $cursor->copy()->endOfMonth();
            $overlapStart = $from->greaterThan($monthStart) ? $from->copy() : $monthStart;
            $overlapEnd = $to->lessThan($monthEnd) ? $to->copy() : $monthEnd;
            $daysInRange = $overlapStart->copy()->startOfDay()
                ->diffInDays($overlapEnd->copy()->startOfDay()) + 1;

            $budget += $monthlyBudget * ($daysInRange / $cursor->daysInMonth);
            $cursor->addMonthNoOverflow();
        }

        return round($budget, 2);
    }

    private function platformFee(Payment $payment): float
    {
        return (float) ($payment->platform_fee_amount ?? 0);
    }

    private function tenantNet(Payment $payment): float
    {
        if ($payment->tenant_net_amount !== null && (float) $payment->tenant_net_amount > 0) {
            return (float) $payment->tenant_net_amount;
        }

        return $this->grossAmount($payment) - $this->platformFee($payment);
    }
}
