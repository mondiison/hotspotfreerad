<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\BillingPlan;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\Package;
use App\Models\Payment;
use App\Models\PosDevice;
use App\Models\PppoeSubscriber;
use App\Models\Router;
use App\Models\Shop;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Models\TenantBillingSubscription;
use App\Models\User;
use App\Models\Voucher;
use App\Services\DashboardAttentionService;
use App\Services\SecurityActivityReportService;
use App\Support\DisplayTime;
use App\Support\RadiusAccountingStats;
use App\Support\SchedulerHealth;
use App\Support\TenantAccess;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class DashboardController extends Controller
{
    private ?int $filterTenantId = null;

    public function __invoke(Request $request, RadiusAccountingStats $radiusStats, SecurityActivityReportService $securityActivities, SchedulerHealth $schedulerHealth): View
    {
        $user = $request->user();
        $filter = $this->resolveFilter($request);
        $shopQuery = TenantAccess::scopeShops(Shop::query(), $user)
            ->when($filter['tenant_id'], fn ($query) => $query->where('tenant_id', $filter['tenant_id']))
            ->when($filter['shop_id'], fn ($query) => $query->whereKey($filter['shop_id']));
        $shopIds = (clone $shopQuery)->pluck('id');
        $routerQuery = TenantAccess::scopeRouters(Router::query(), $user)->whereIn('shop_id', $shopIds);
        $packageQuery = TenantAccess::scopePackages(Package::query(), $user)->whereIn('shop_id', $shopIds);
        $routers = (clone $routerQuery)->with('shop.tenant')->get();
        $routers = $radiusStats->refreshRouterHealth($routers);
        $radiusSummary = $radiusStats->summary($routers);
        $activeSubscriptionCount = Subscription::query()
            ->whereIn('shop_id', $shopIds)
            ->where('expires_at', '>', now())
            ->count();
        // "churn/at-risk signal... count of hotspot subscriptions expiring
        // in the next 24h" (2026-12-12 dashboard oversight pass) --
        // deliberately a shorter window than POS/PPPoE's own 7-day
        // "due_soon" below, since hotspot packages are typically hourly/
        // daily, where a 7-day window would trivially match nearly every
        // active subscription and stop being a useful early-warning
        // signal. Mirrors SubscriptionReportService's own identical
        // 'expiring_soon' status window so the dashboard tile and the
        // page it links to can never disagree.
        $hotspotDueSoonQuery = fn () => Subscription::query()
            ->whereIn('shop_id', $shopIds)
            ->where('expires_at', '>', now())
            ->where('expires_at', '<=', now()->addHours(24));
        $hotspotDueSoonCount = $hotspotDueSoonQuery()->count();
        $hotspotRenewalQueue = $hotspotDueSoonQuery()
            ->with(['shop.tenant', 'package'])
            ->orderBy('expires_at')
            ->take(5)
            ->get();
        $shops = (clone $shopQuery)->get();
        $paidRevenue = Payment::query()
            ->whereIn('shop_id', $shopIds)
            ->where('status', 'successful')
            ->sum(DB::raw('coalesce(nullif(gross_amount, 0), amount)'));
        $platformCommission = Payment::query()
            ->whereIn('shop_id', $shopIds)
            ->where('status', 'successful')
            ->sum('platform_fee_amount');
        $tenantNetRevenue = Payment::query()
            ->whereIn('shop_id', $shopIds)
            ->where('status', 'successful')
            ->sum(DB::raw('coalesce(nullif(tenant_net_amount, 0), coalesce(nullif(gross_amount, 0), amount) - platform_fee_amount)'));
        $totalExpenses = $this->scopeExpenses(Expense::query(), $user)->sum('amount');
        // Local calendar month for labels/expense dates; app-zone instants for queries (step 2c).
        $localMonthStart = DisplayTime::now()->startOfMonth();
        $localMonthEnd = DisplayTime::now()->endOfDay();
        $monthStart = DisplayTime::toApp($localMonthStart);
        $monthEnd = DisplayTime::toApp($localMonthEnd);
        $currentMonthPaymentQuery = Payment::query()
            ->whereIn('shop_id', $shopIds)
            ->where('status', 'successful')
            ->where(function ($query) use ($monthStart, $monthEnd): void {
                $query->whereBetween('paid_at', [$monthStart, $monthEnd])
                    ->orWhere(function ($query) use ($monthStart, $monthEnd): void {
                        $query->whereNull('paid_at')
                            ->whereBetween('created_at', [$monthStart, $monthEnd]);
                    });
            });
        $currentMonthGrossSales = (float) (clone $currentMonthPaymentQuery)
            ->sum(DB::raw('coalesce(nullif(gross_amount, 0), amount)'));
        $currentMonthPlatformCommission = (float) (clone $currentMonthPaymentQuery)
            ->sum('platform_fee_amount');
        $currentMonthTenantNet = (float) (clone $currentMonthPaymentQuery)
            ->sum(DB::raw('coalesce(nullif(tenant_net_amount, 0), coalesce(nullif(gross_amount, 0), amount) - platform_fee_amount)'));
        $currentMonthExpenses = (float) $this->scopeExpenses(Expense::query(), $user)
            ->whereDate('incurred_on', '>=', $localMonthStart->toDateString())
            ->whereDate('incurred_on', '<=', $localMonthEnd->toDateString())
            ->sum('amount');
        $currentMonthProfit = $currentMonthTenantNet - $currentMonthExpenses;
        $budgetCategoryCount = $this->scopeExpenseCategories(ExpenseCategory::query(), $user)
            ->whereNotNull('monthly_budget')
            ->where('monthly_budget', '>', 0)
            ->count();
        $budgetWatch = $this->scopeExpenses(
            Expense::query()->with(['category', 'tenant']),
            $user
        )
            ->whereDate('incurred_on', '>=', $localMonthStart->toDateString())
            ->whereDate('incurred_on', '<=', $localMonthEnd->toDateString())
            ->get()
            ->filter(fn (Expense $expense) => (float) ($expense->category?->monthly_budget ?? 0) > 0)
            ->groupBy(fn (Expense $expense) => $expense->expense_category_id)
            ->map(function ($expenses): array {
                $expense = $expenses->first();
                $budget = (float) $expense->category->monthly_budget;
                $spent = $expenses->sum(fn (Expense $expense) => (float) $expense->amount);
                $usage = round(($spent / $budget) * 100, 1);

                return [
                    'category_id' => $expense->category->id,
                    'category' => $expense->category->name,
                    'tenant' => $expense->tenant?->company_name,
                    'budget' => $budget,
                    'spent' => $spent,
                    'variance' => $budget - $spent,
                    'usage' => $usage,
                    'status' => $usage > 100 ? __('Over budget') : __('Near budget'),
                ];
            })
            ->filter(fn (array $row) => $row['usage'] >= 80)
            ->sortByDesc('usage')
            ->take(5)
            ->values();
        $upcomingRecurringExpenses = $this->scopeExpenses(
            Expense::query()->with(['tenant', 'category']),
            $user
        )
            ->where('is_recurring', true)
            ->whereNotNull('next_due_on')
            ->whereBetween('next_due_on', [now()->toDateString(), now()->addDays(30)->toDateString()])
            ->orderBy('next_due_on')
            ->take(6)
            ->get();
        $overdueRecurringExpenses = $this->scopeExpenses(
            Expense::query()->with(['tenant', 'category']),
            $user
        )
            ->where('is_recurring', true)
            ->whereNotNull('next_due_on')
            ->whereDate('next_due_on', '<', now()->toDateString())
            ->orderBy('next_due_on')
            ->take(6)
            ->get();

        // "Under router We should be able to see no of clients..." style
        // oversight pass (2026-12-12): routers currently needing attention
        // used to be buried wherever they happened to fall by last_seen_at
        // among the 6 shown -- since a dead router often has the OLDEST
        // last_seen_at, it was exactly the row most likely to fall off the
        // bottom of a 6-row table. Collection::sortBy()/sortByDesc() are
        // both stable sorts (PHP's uasort(), stable since 8.0), so sorting
        // by last_seen_at first and then by attention-priority second
        // keeps "most recently seen first" as the tiebreak *within* each
        // status bucket, while guaranteeing every non-Online router sorts
        // ahead of every Online one.
        $routerStatusPriority = ['Online' => 2, 'Recently seen' => 1];
        $routerHealth = $routers
            ->sortByDesc('last_seen_at')
            ->sortBy(fn (Router $router) => $routerStatusPriority[$router->detected_status] ?? 0)
            ->take(6);

        // Web redesign (2026-12-26): the new look has its own Home, built
        // from the same data plus the attention summary the mobile Home uses.
        // ?view=full keeps every classic section reachable in the new look.
        $newHome = $user->new_ui && request()->query('view') !== 'full';

        return view($newHome ? 'admin.dashboard-v2' : 'admin.dashboard', [
            'attention' => $newHome ? app(DashboardAttentionService::class)->summary($user, $filter['tenant_id'], $filter['shop_id']) : null,
            'dashboardFilter' => $filter,
            'dashboardCurrency' => ($filter['tenant'] ?? $user->tenant)?->currencyCode() ?? 'NGN',
            'tenantCount' => $user->isSuperAdmin() ? ($filter['tenant_id'] ? 1 : Tenant::count()) : 1,
            'shopCount' => $shopIds->count(),
            'routerCount' => $routers->count(),
            'onlineRouterCount' => $routers->where('detected_status', 'Online')->count(),
            'packageCount' => (clone $packageQuery)->count(),
            'activePackageCount' => (clone $packageQuery)->where('is_active', true)->count(),
            'tenantBillingSummary' => $this->tenantBillingSummary($user, $shopIds->count(), $routers->count(), (clone $packageQuery)->count()),
            'platformBillingSummary' => $this->platformBillingSummary($user),
            'tenantWorkspaceSummary' => $this->tenantWorkspaceSummary($user),
            'tenantLaunchChecklist' => $this->tenantLaunchChecklist(
                $user,
                $shops,
                $routers->count(),
                (clone $packageQuery)->where('is_active', true)->count()
            ),
            'activeSessionCount' => $radiusSummary['active_session_count'],
            'onlineUserCount' => $radiusSummary['online_user_count'],
            'totalUsageBytes' => $radiusSummary['total_bytes'],
            'todayUsageBytes' => $radiusSummary['today_bytes'],
            'radiusAccountingReady' => $radiusSummary['ready'],
            'activeSubscriptionCount' => $activeSubscriptionCount,
            'posSummary' => $this->posSummary($shopIds),
            'pppoeSummary' => $this->pppoeSummary($shopIds),
            'schedulerHealth' => $schedulerHealth->summary(),
            'paidRevenue' => $paidRevenue,
            'platformCommission' => $platformCommission,
            'tenantNetRevenue' => $tenantNetRevenue,
            'totalExpenses' => $totalExpenses,
            'estimatedProfit' => $tenantNetRevenue - $totalExpenses,
            'monthFinanceSummary' => [
                'period' => $localMonthStart->format('M Y'),
                'from' => $localMonthStart->toDateString(),
                'to' => $localMonthEnd->toDateString(),
                'gross_sales' => $currentMonthGrossSales,
                'platform_commission' => $currentMonthPlatformCommission,
                'tenant_net' => $currentMonthTenantNet,
                'expenses' => $currentMonthExpenses,
                'profit' => $currentMonthProfit,
                'margin' => $currentMonthTenantNet > 0 ? round(($currentMonthProfit / $currentMonthTenantNet) * 100, 1) : null,
            ],
            'topPackages' => $this->topPackages($shopIds, $monthStart, $monthEnd),
            'topShops' => $this->topShops($shopIds, $monthStart, $monthEnd),
            'paymentHealth' => $this->paymentHealth($shopIds, $monthStart, $monthEnd),
            'budgetCategoryCount' => $budgetCategoryCount,
            'budgetWatch' => $budgetWatch,
            'financeTrend' => $this->financeTrend($user, $shopIds),
            'upcomingRecurringExpenses' => $upcomingRecurringExpenses,
            'overdueRecurringExpenses' => $overdueRecurringExpenses,
            'onlineSessions' => $radiusStats->onlineSessions($routers),
            'recentSubscriptions' => Subscription::query()
                ->with(['shop.tenant', 'package'])
                ->whereIn('shop_id', $shopIds)
                ->latest()
                ->take(6)
                ->get(),
            'routerHealth' => $routerHealth,
            'offlineRouterCount' => $routers->count() - $routers->where('detected_status', 'Online')->count(),
            'securityAttention' => $this->securityAttention($user, $securityActivities),
            'hotspotDueSoonCount' => $hotspotDueSoonCount,
            'hotspotRenewalQueue' => $hotspotRenewalQueue,
            'dailySalesTrend' => $this->dailySalesTrend($shopIds),
            'paymentHealth24h' => $this->paymentHealth24h($shopIds),
            'awaitingRedemptionSummary' => $this->awaitingRedemptionSummary($shopIds),
            'setupSteps' => [
                [
                    'label' => __('Create tenant profile'),
                    'complete' => $user->isSuperAdmin() ? Tenant::exists() : true,
                    'route' => $user->isSuperAdmin() ? 'admin.tenants.create' : null,
                ],
                [
                    'label' => __('Add first shop'),
                    'complete' => $shopIds->isNotEmpty(),
                    'route' => 'admin.shops.create',
                ],
                [
                    'label' => __('Register MikroTik router'),
                    'complete' => (clone $routerQuery)->exists(),
                    'route' => 'admin.routers.create',
                ],
                [
                    'label' => __('Publish data packages'),
                    'complete' => (clone $packageQuery)->where('is_active', true)->exists(),
                    'route' => 'admin.packages.create',
                ],
            ],
        ]);
    }

    /**
     * The super admin's tenant/shop filter (2027-01-02), the web mirror of
     * the app's Home filter. Ignored for everyone else, and a foreign or
     * stale id just means "all".
     *
     * @return array{tenant_id: ?int, shop_id: ?int, tenant: ?Tenant, tenants: Collection, shops: Collection}
     */
    private function resolveFilter(Request $request): array
    {
        $empty = ['tenant_id' => null, 'shop_id' => null, 'tenant' => null, 'tenants' => collect(), 'shops' => collect()];
        if (! $request->user()->isSuperAdmin()) {
            return $empty;
        }

        $tenants = Tenant::query()->orderBy('company_name')->get(['id', 'company_name', 'currency']);
        $tenant = $tenants->firstWhere('id', $request->integer('tenant_id') ?: null);
        $shops = Shop::query()
            ->when($tenant, fn ($query) => $query->where('tenant_id', $tenant->id))
            ->orderBy('name')
            ->get(['id', 'name', 'tenant_id']);
        $shop = $shops->firstWhere('id', $request->integer('shop_id') ?: null);
        // A shop alone still narrows expenses and currency to its own tenant.
        $tenant ??= $shop ? $tenants->firstWhere('id', $shop->tenant_id) : null;
        $this->filterTenantId = $tenant?->id;

        return [
            'tenant_id' => $tenant?->id,
            'shop_id' => $shop?->id,
            'tenant' => $tenant,
            'tenants' => $tenants,
            'shops' => $shops,
        ];
    }

    /** Expenses belong to a tenant, not a shop, so only the tenant part of the filter applies. */
    private function scopeExpenses($query, User $user)
    {
        return TenantAccess::scopeExpenses($query, $user)
            ->when($this->filterTenantId, fn ($query) => $query->where('tenant_id', $this->filterTenantId));
    }

    private function scopeExpenseCategories($query, User $user)
    {
        return TenantAccess::scopeExpenseCategories($query, $user)
            ->when($this->filterTenantId, fn ($query) => $query->where('tenant_id', $this->filterTenantId));
    }

    private function securityAttention(User $user, SecurityActivityReportService $securityActivities): array
    {
        $filters = $securityActivities->filters([
            'attention' => '1',
            'date_preset' => '30',
        ]);
        $query = $securityActivities->query($user, $filters);

        return [
            'count' => (clone $query)->count(),
            'events' => (clone $query)
                ->latest()
                ->take(5)
                ->get(),
            'reasons' => (clone $query)
                ->select('action', DB::raw('count(*) as aggregate'))
                ->groupBy('action')
                ->pluck('aggregate', 'action')
                ->map(fn ($count, string $action): array => [
                    'action' => $action,
                    'label' => $securityActivities->actionLabel($action),
                    'count' => (int) $count,
                ])
                ->sortByDesc('count')
                ->values(),
        ];
    }

    private function pppoeSummary($shopIds): array
    {
        $query = PppoeSubscriber::query()
            ->with(['shop.tenant', 'package'])
            ->whereIn('shop_id', $shopIds);
        $dueSoonQuery = fn () => PppoeSubscriber::query()
            ->whereIn('shop_id', $shopIds)
            ->where('is_active', true)
            ->whereBetween('expires_at', [now(), now()->addDays(7)]);
        $pppoeUsernames = (clone $query)->pluck('username')->filter()->values();
        $onlineCount = null;

        if (Schema::hasTable('radacct') && $pppoeUsernames->isNotEmpty()) {
            $onlineCount = DB::table('radacct')
                ->whereNull('acctstoptime')
                ->whereIn('username', $pppoeUsernames)
                ->distinct('username')
                ->count('username');
        }

        return [
            'total' => (clone $query)->count(),
            'active' => (clone $query)
                ->where('is_active', true)
                ->where(fn ($query) => $query->whereNull('expires_at')->orWhere('expires_at', '>', now()))
                ->count(),
            'due_soon' => $dueSoonQuery()->count(),
            'expired' => (clone $query)
                ->whereNotNull('expires_at')
                ->where('expires_at', '<=', now())
                ->count(),
            'disabled' => (clone $query)->where('is_active', false)->count(),
            'unsynced' => (clone $query)->whereNull('last_provisioned_at')->count(),
            'online' => $onlineCount,
            'accounting_ready' => Schema::hasTable('radacct'),
            'renewal_queue' => $dueSoonQuery()
                ->with(['shop.tenant', 'package'])
                ->orderBy('expires_at')
                ->take(5)
                ->get(),
        ];
    }

    private function posSummary($shopIds): array
    {
        $query = PosDevice::query()
            ->with(['shop.tenant', 'package'])
            ->whereIn('shop_id', $shopIds);
        $dueSoonQuery = fn () => PosDevice::query()
            ->whereIn('shop_id', $shopIds)
            ->where('is_active', true)
            ->whereBetween('expires_at', [now(), now()->addDays(7)]);
        $macAddresses = (clone $query)->pluck('mac_address')->filter()->values();
        $onlineCount = null;

        if (Schema::hasTable('radacct') && $macAddresses->isNotEmpty()) {
            $onlineCount = DB::table('radacct')
                ->whereNull('acctstoptime')
                ->whereIn('username', $macAddresses)
                ->distinct('username')
                ->count('username');
        }

        return [
            'total' => (clone $query)->count(),
            'active' => (clone $query)
                ->where('is_active', true)
                ->where(fn ($query) => $query->whereNull('expires_at')->orWhere('expires_at', '>', now()))
                ->count(),
            'due_soon' => $dueSoonQuery()->count(),
            'expired' => (clone $query)
                ->whereNotNull('expires_at')
                ->where('expires_at', '<=', now())
                ->count(),
            'disabled' => (clone $query)->where('is_active', false)->count(),
            'unsynced' => (clone $query)->whereNull('last_provisioned_at')->count(),
            'online' => $onlineCount,
            'accounting_ready' => Schema::hasTable('radacct'),
            'renewal_queue' => $dueSoonQuery()
                ->with(['shop.tenant', 'package'])
                ->orderBy('expires_at')
                ->take(5)
                ->get(),
        ];
    }

    private function topShops($shopIds, $monthStart, $monthEnd): array
    {
        $payments = Payment::query()
            ->with('shop.tenant')
            ->whereIn('shop_id', $shopIds)
            ->where('status', 'successful')
            ->where(function ($query) use ($monthStart, $monthEnd): void {
                $query->whereBetween('paid_at', [$monthStart, $monthEnd])
                    ->orWhere(function ($query) use ($monthStart, $monthEnd): void {
                        $query->whereNull('paid_at')
                            ->whereBetween('created_at', [$monthStart, $monthEnd]);
                    });
            })
            ->get();
        $totalSales = $payments->sum(fn (Payment $payment) => (float) ($payment->gross_amount ?: $payment->amount));
        $activeAccessByShop = Subscription::query()
            ->whereIn('shop_id', $shopIds)
            ->where('expires_at', '>', now())
            ->select('shop_id', DB::raw('count(*) as active_access_count'))
            ->groupBy('shop_id')
            ->pluck('active_access_count', 'shop_id');

        return $payments
            ->groupBy('shop_id')
            ->map(function ($groupedPayments, int $shopId) use ($activeAccessByShop): array {
                $payment = $groupedPayments->first();
                $grossSales = $groupedPayments->sum(fn (Payment $payment) => (float) ($payment->gross_amount ?: $payment->amount));

                return [
                    'shop' => $payment->shop?->name ?? 'Deleted shop',
                    'tenant' => $payment->shop?->tenant?->company_name,
                    'sales_count' => $groupedPayments->count(),
                    'gross_sales' => $grossSales,
                    'tenant_net' => $groupedPayments->sum(fn (Payment $payment) => (float) ($payment->tenant_net_amount ?: (($payment->gross_amount ?: $payment->amount) - $payment->platform_fee_amount))),
                    'active_access_count' => (int) ($activeAccessByShop->get($shopId) ?? 0),
                ];
            })
            ->sortByDesc('gross_sales')
            ->take(5)
            ->values()
            ->map(function (array $row) use ($totalSales): array {
                return [
                    ...$row,
                    'share' => $totalSales > 0 ? round(($row['gross_sales'] / $totalSales) * 100, 1) : null,
                ];
            })
            ->all();
    }

    private function paymentHealth($shopIds, $monthStart, $monthEnd): array
    {
        $payments = Payment::query()
            ->whereIn('shop_id', $shopIds)
            ->whereBetween('created_at', [$monthStart, $monthEnd])
            ->get();

        $successful = $payments->where('status', 'successful');
        $pending = $payments->where('status', 'pending');
        $failed = $payments->filter(fn (Payment $payment) => in_array($payment->status, ['failed', 'verification_failed'], true));
        $totalAttempts = $payments->count();

        return [
            'period' => $monthStart->displayTz()->format('M Y'),
            'total_attempts' => $totalAttempts,
            'successful_count' => $successful->count(),
            'pending_count' => $pending->count(),
            'failed_count' => $failed->count(),
            'success_rate' => $totalAttempts > 0 ? round(($successful->count() / $totalAttempts) * 100, 1) : null,
            'successful_value' => $successful->sum(fn (Payment $payment) => (float) ($payment->gross_amount ?: $payment->amount)),
            'pending_value' => $pending->sum(fn (Payment $payment) => (float) ($payment->gross_amount ?: $payment->amount)),
            'failed_value' => $failed->sum(fn (Payment $payment) => (float) ($payment->gross_amount ?: $payment->amount)),
            'attention_count' => $pending->count() + $failed->count(),
            'attention_value' => $pending->sum(fn (Payment $payment) => (float) ($payment->gross_amount ?: $payment->amount))
                + $failed->sum(fn (Payment $payment) => (float) ($payment->gross_amount ?: $payment->amount)),
        ];
    }

    private function topPackages($shopIds, $monthStart, $monthEnd): array
    {
        $payments = Payment::query()
            ->with(['package.shop', 'shop'])
            ->whereIn('shop_id', $shopIds)
            ->where('status', 'successful')
            ->where(function ($query) use ($monthStart, $monthEnd): void {
                $query->whereBetween('paid_at', [$monthStart, $monthEnd])
                    ->orWhere(function ($query) use ($monthStart, $monthEnd): void {
                        $query->whereNull('paid_at')
                            ->whereBetween('created_at', [$monthStart, $monthEnd]);
                    });
            })
            ->get();
        $totalSales = $payments->sum(fn (Payment $payment) => (float) ($payment->gross_amount ?: $payment->amount));

        return $payments
            ->groupBy(fn (Payment $payment) => $payment->package_id ?: 'deleted')
            ->map(function ($groupedPayments): array {
                $payment = $groupedPayments->first();
                $grossSales = $groupedPayments->sum(fn (Payment $payment) => (float) ($payment->gross_amount ?: $payment->amount));

                return [
                    'package' => $payment->package?->name ?? 'Deleted package',
                    'shop' => $payment->package?->shop?->name ?? $payment->shop?->name ?? 'Deleted shop',
                    'sales_count' => $groupedPayments->count(),
                    'gross_sales' => $grossSales,
                    'tenant_net' => $groupedPayments->sum(fn (Payment $payment) => (float) ($payment->tenant_net_amount ?: (($payment->gross_amount ?: $payment->amount) - $payment->platform_fee_amount))),
                ];
            })
            ->sortByDesc('gross_sales')
            ->take(5)
            ->values()
            ->map(function (array $row) use ($totalSales): array {
                return [
                    ...$row,
                    'share' => $totalSales > 0 ? round(($row['gross_sales'] / $totalSales) * 100, 1) : null,
                ];
            })
            ->all();
    }

    /**
     * "revenue trend, not just a snapshot -- a 7-day sparkline next to
     * 'Gross Sales' so a tenant can see at a glance whether today's number
     * is a dip or normal" (2026-12-12 dashboard oversight pass). Daily
     * granularity, deliberately separate from financeTrend()'s own
     * 6-month view above -- that one answers "how's the business doing
     * this year," this one answers "is today/this week normal," a
     * genuinely different question needing a shorter window.
     *
     * @return list<array{date: string, total: float}>
     */
    private function dailySalesTrend($shopIds): array
    {
        $from = DisplayTime::toApp(DisplayTime::now()->subDays(6)->startOfDay());
        $to = DisplayTime::toApp(DisplayTime::now()->endOfDay());

        $dailyTotals = Payment::query()
            ->whereIn('shop_id', $shopIds)
            ->where('status', 'successful')
            ->where(function ($query) use ($from, $to): void {
                $query->whereBetween('paid_at', [$from, $to])
                    ->orWhere(function ($query) use ($from, $to): void {
                        $query->whereNull('paid_at')
                            ->whereBetween('created_at', [$from, $to]);
                    });
            })
            ->get()
            ->groupBy(fn (Payment $payment) => ($payment->paid_at ?? $payment->created_at)->displayTz()->toDateString())
            ->map(fn ($payments) => $payments->sum(fn (Payment $payment) => (float) ($payment->gross_amount ?: $payment->amount)));

        return collect(range(6, 0))
            ->map(function (int $daysAgo) use ($dailyTotals): array {
                $date = DisplayTime::now()->subDays($daysAgo)->toDateString();

                return [
                    'date' => $date,
                    'total' => (float) ($dailyTotals->get($date) ?? 0),
                ];
            })
            ->values()
            ->all();
    }

    /**
     * "failed/pending payment rate -- not just a count, but failed-as-a-
     * percentage-of-attempts over the last 24h, which is the earliest
     * signal of a broken gateway/walled-garden entry" (2026-12-12
     * dashboard oversight pass). Deliberately separate from
     * paymentHealth()'s own month-to-date figure below -- a rolling 24h
     * window is what actually catches "the gateway broke an hour ago,"
     * which a month-to-date rate would dilute into invisibility for days.
     */
    private function paymentHealth24h($shopIds): array
    {
        $payments = Payment::query()
            ->whereIn('shop_id', $shopIds)
            ->whereBetween('created_at', [now()->subHours(24), now()])
            ->get();

        $successful = $payments->where('status', 'successful');
        $pending = $payments->where('status', 'pending');
        $failed = $payments->filter(fn (Payment $payment) => in_array($payment->status, ['failed', 'verification_failed'], true));
        $totalAttempts = $payments->count();
        $attentionCount = $pending->count() + $failed->count();

        return [
            'total_attempts' => $totalAttempts,
            'successful_count' => $successful->count(),
            'pending_count' => $pending->count(),
            'failed_count' => $failed->count(),
            'attention_count' => $attentionCount,
            'attention_rate' => $totalAttempts > 0 ? round(($attentionCount / $totalAttempts) * 100, 1) : null,
        ];
    }

    /**
     * "voucher-sold-but-unredeemed aging -- how many vouchers were paid
     * for 48h+ ago and never redeemed" (2026-12-12 dashboard oversight
     * pass). Mirrors VouchersIndex::scopeAwaitingRedemption()'s exact
     * query shape (a genuinely paid-for voucher is still DB status
     * 'unused' right up until redeemed -- see that method's own docblock
     * for why this is a payment-join check, not a new status value) --
     * small, intentional duplication rather than extracting a shared
     * method a Livewire component and a plain controller would both have
     * to reach into, matching this codebase's own established precedent
     * for a query this short.
     */
    private function awaitingRedemptionSummary($shopIds): array
    {
        $vouchers = Voucher::query()
            ->with(['shop.tenant', 'package', 'payment'])
            ->whereIn('shop_id', $shopIds)
            ->where('status', 'unused')
            ->whereHas('payment', fn ($payment) => $payment->where('status', 'successful'))
            ->get()
            ->sortBy(fn (Voucher $voucher) => $voucher->payment?->paid_at ?? $voucher->payment?->created_at ?? $voucher->created_at);

        return [
            'count' => $vouchers->count(),
            'total_value' => (float) $vouchers->sum(fn (Voucher $voucher) => (float) ($voucher->payment?->amount ?? 0)),
            'queue' => $vouchers->take(5)->values(),
        ];
    }

    private function financeTrend(User $user, $shopIds): array
    {
        return collect(range(5, 0))
            ->map(function (int $monthsAgo) use ($user, $shopIds): array {
                $start = DisplayTime::now()->subMonthsNoOverflow($monthsAgo)->startOfMonth();
                $end = $monthsAgo === 0
                    ? DisplayTime::now()->endOfDay()
                    : $start->copy()->endOfMonth();

                $paymentQuery = Payment::query()
                    ->whereIn('shop_id', $shopIds)
                    ->where('status', 'successful')
                    ->where(function ($query) use ($start, $end): void {
                        $query->whereBetween('paid_at', [DisplayTime::toApp($start), DisplayTime::toApp($end)])
                            ->orWhere(function ($query) use ($start, $end): void {
                                $query->whereNull('paid_at')
                                    ->whereBetween('created_at', [DisplayTime::toApp($start), DisplayTime::toApp($end)]);
                            });
                    });

                $sales = (float) (clone $paymentQuery)
                    ->sum(DB::raw('coalesce(nullif(gross_amount, 0), amount)'));
                $net = (float) (clone $paymentQuery)
                    ->sum(DB::raw('coalesce(nullif(tenant_net_amount, 0), coalesce(nullif(gross_amount, 0), amount) - platform_fee_amount)'));
                $expenses = (float) $this->scopeExpenses(Expense::query(), $user)
                    ->whereDate('incurred_on', '>=', $start->toDateString())
                    ->whereDate('incurred_on', '<=', $end->toDateString())
                    ->sum('amount');
                $profit = $net - $expenses;

                return [
                    'label' => $start->format('M Y'),
                    'from' => $start->toDateString(),
                    'to' => $end->toDateString(),
                    'sales' => $sales,
                    'net' => $net,
                    'expenses' => $expenses,
                    'profit' => $profit,
                    'margin' => $net > 0 ? round(($profit / $net) * 100, 1) : null,
                ];
            })
            ->all();
    }

    private function tenantBillingSummary(User $user, int $shopCount, int $routerCount, int $packageCount): ?array
    {
        if ($user->isSuperAdmin() || ! $user->tenant_id) {
            return null;
        }

        $tenant = Tenant::query()
            ->with('currentBillingSubscription.billingPlan')
            ->find($user->tenant_id);

        $subscription = $tenant?->currentBillingSubscription;
        $plan = $subscription?->billingPlan;

        return [
            'plan_name' => $plan?->name ?? 'No platform plan',
            'price' => $plan ? $plan->chargeFor($tenant)['currency'].' '.number_format($plan->chargeFor($tenant)['amount'], 2).'/month' : 'Choose a plan to unlock tenant growth',
            'status' => $subscription ? str($subscription->status)->replace('_', ' ')->title()->toString() : __('Not subscribed'),
            'period_label' => $this->billingPeriodLabel($subscription),
            'usage' => [
                $this->limitUsage('Locations', $shopCount, $plan?->shop_limit),
                $this->limitUsage('Routers', $routerCount, $plan?->router_limit),
                $this->limitUsage('Packages', $packageCount, $plan?->package_limit),
            ],
        ];
    }

    private function tenantWorkspaceSummary(User $user): ?array
    {
        if ($user->isSuperAdmin() || ! $user->tenant_id) {
            return null;
        }

        $tenant = Tenant::find($user->tenant_id);

        if (! $tenant) {
            return null;
        }

        return [
            'company_name' => $tenant->company_name,
            'slug' => $tenant->slug,
            'owner_email' => $tenant->owner_email,
            'public_url' => $tenant->publicUrl(),
            'public_site_enabled' => $tenant->public_site_enabled,
            'security' => $this->tenantSecuritySummary($tenant, $user),
        ];
    }

    private function tenantSecuritySummary(Tenant $tenant, User $user): array
    {
        $twoFactorEnabled = $user->hasTwoFactorEnabled();

        if ($tenant->require_two_factor) {
            return [
                'label' => $twoFactorEnabled ? '2FA enforced' : '2FA required',
                'color' => $twoFactorEnabled ? 'green' : 'amber',
                'description' => $twoFactorEnabled
                    ? 'Tenant policy is active and your owner login has confirmed two-factor protection.'
                    : 'Tenant policy requires two-factor protection before dashboard access continues.',
                'action' => $twoFactorEnabled ? __('Review security') : __('Enable 2FA'),
            ];
        }

        return [
            'label' => $twoFactorEnabled ? '2FA enabled' : '2FA optional',
            'color' => $twoFactorEnabled ? 'green' : 'zinc',
            'description' => $twoFactorEnabled
                ? 'Your login is protected with two-factor authentication.'
                : 'Two-factor authentication is optional for this tenant, but enabling it protects owner access.',
            'action' => $twoFactorEnabled ? __('Review security') : __('Set up 2FA'),
        ];
    }

    private function tenantLaunchChecklist(User $user, $shops, int $routerCount, int $activePackageCount): ?array
    {
        if ($user->isSuperAdmin() || ! $user->tenant_id) {
            return null;
        }

        $tenant = Tenant::find($user->tenant_id);

        if (! $tenant) {
            return null;
        }

        $paymentReadyShopCount = $shops->filter(fn (Shop $shop) => $shop->hasCompleteFlutterwaveCredentials())->count();

        return [
            [
                'label' => __('Customize tenant brand'),
                'detail' => __('Logo, hero images, public copy, and brand color.'),
                'complete' => filled($tenant->brand_color) && ($tenant->logo_image_path || $tenant->hero_image_path || filled($tenant->public_site_tagline)),
                'route' => 'admin.brand.edit',
                'action' => __('Brand'),
                'status' => __('Brand assets and public copy make the tenant page credible.'),
            ],
            [
                'label' => __('Add hotspot location'),
                'detail' => __('Create the shop or coverage area customers will buy from.'),
                'complete' => $shops->isNotEmpty(),
                'route' => $shops->isNotEmpty() ? 'admin.shops.index' : 'admin.shops.create',
                'action' => $shops->isNotEmpty() ? __('Review shops') : __('Add shop'),
                'status' => $shops->isNotEmpty() ? trans_choice(':count location added.|:count locations added.', $shops->count()) : __('A shop is required before routers, packages, and payments are useful.'),
            ],
            [
                'label' => __('Register MikroTik router'),
                'detail' => __('Add NAS details and sync it to FreeRADIUS.'),
                'complete' => $routerCount > 0,
                'route' => $routerCount > 0 ? 'admin.routers.index' : 'admin.routers.create',
                'action' => $routerCount > 0 ? __('Review routers') : __('Add router'),
                'status' => $routerCount > 0 ? trans_choice(':count router registered.|:count routers registered.', $routerCount) : __('Router setup connects MikroTik to FreeRADIUS.'),
            ],
            [
                'label' => __('Publish customer package'),
                'detail' => __('Set data, speed, uptime, and pricing for the captive portal.'),
                'complete' => $activePackageCount > 0,
                'route' => $activePackageCount > 0 ? 'admin.packages.index' : 'admin.packages.create',
                'action' => $activePackageCount > 0 ? __('Review plans') : __('Add package'),
                'status' => $activePackageCount > 0 ? trans_choice(':count active package published.|:count active packages published.', $activePackageCount) : __('Customers need an active package before they can buy access.'),
            ],
            [
                'label' => __('Connect payment account'),
                'detail' => $shops->isEmpty()
                    ? __('Create a shop first, then add gateway credentials.')
                    : __('At least one shop should have complete default gateway credentials.'),
                'complete' => $paymentReadyShopCount > 0,
                'route' => $shops->isEmpty() ? 'admin.shops.create' : 'admin.payment-settings.index',
                'action' => $shops->isEmpty() ? __('Add shop') : __('Payment setup'),
                'status' => $paymentReadyShopCount > 0 ? trans_choice(':count shop ready for customer payments.|:count shops ready for customer payments.', $paymentReadyShopCount) : __('Payments can use tenant-owned credentials when configured.'),
            ],
        ];
    }

    private function platformBillingSummary(User $user): ?array
    {
        if (! $user->isSuperAdmin()) {
            return null;
        }

        return [
            'plan_count' => BillingPlan::count(),
            'active_subscription_count' => TenantBillingSubscription::whereIn('status', ['active', 'trialing'])->count(),
            'past_due_subscription_count' => TenantBillingSubscription::where('status', 'past_due')->count(),
            'monthly_recurring_revenue' => TenantBillingSubscription::whereIn('status', ['active', 'trialing'])->sum('amount'),
        ];
    }

    private function limitUsage(string $label, int $used, ?int $limit): array
    {
        return [
            'label' => $label,
            'used' => $used,
            'limit' => $limit,
            'limit_label' => $limit === null ? 'Unlimited' : number_format($limit),
            'percent' => $limit === null ? 100 : min(100, (int) round(($used / max(1, $limit)) * 100)),
            'is_limited' => $limit !== null,
        ];
    }

    private function billingPeriodLabel(?TenantBillingSubscription $subscription): string
    {
        if (! $subscription) {
            return 'No renewal date yet';
        }

        if ($subscription->status === 'trialing' && $subscription->trial_ends_at) {
            return 'Trial ends '.$subscription->trial_ends_at->toFormattedDateString();
        }

        if ($subscription->current_period_ends_at) {
            return ($subscription->current_period_ends_at->isPast() ? 'Expired ' : 'Renews ').$subscription->current_period_ends_at->toFormattedDateString();
        }

        return 'Billing period not set';
    }
}
