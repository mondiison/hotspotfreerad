<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\ExpenseCategoryResource;
use App\Http\Resources\Api\ExpenseResource;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Services\ExpenseManagementService;
use App\Support\TenantAccess;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;

/**
 * "Tenant should be able to track expenses and see/export report"
 * (2026-12-11, direct request). A thin JSON wrapper over
 * ExpenseManagementService/TenantAccess::scopeExpenses() -- the exact same
 * service and scope Admin\ExpenseController already uses on the web, so an
 * expense recorded from the app is indistinguishable from one recorded on
 * the web admin panel. Deliberately no receipt-photo upload in this first
 * mobile pass (the web form's own receipt field stays web-only) and no
 * server-side CSV export -- "export" on mobile is a client-built PDF
 * report shared via the native share sheet (the exact same
 * pdf+printing-package pattern the voucher batch screen's own PDF sheet
 * already uses), built from this controller's summary()/index() data
 * rather than a new download endpoint.
 */
class ExpenseController extends Controller
{
    public function index(Request $request): AnonymousResourceCollection
    {
        [, , , $query] = $this->filteredQuery($request);

        $expenses = $query->with('category')
            ->orderByDesc('incurred_on')
            ->orderByDesc('id')
            ->paginate(30);

        return ExpenseResource::collection($expenses);
    }

    public function summary(Request $request): JsonResponse
    {
        [, $from, $to, $query] = $this->filteredQuery($request);

        $expenses = $query->with('category')->get();

        $categoryRows = $expenses
            ->groupBy(fn (Expense $expense) => $expense->expense_category_id ? 'category-'.$expense->expense_category_id : 'uncategorized')
            ->map(function ($group) use ($from, $to): array {
                $expense = $group->first();
                $amount = $group->sum(fn (Expense $expense) => (float) $expense->amount);
                $budget = $expense?->category?->monthly_budget
                    ? $this->proratedBudget((float) $expense->category->monthly_budget, $from, $to)
                    : null;

                return [
                    'category' => $expense?->category?->name ?? 'Uncategorized',
                    'count' => $group->count(),
                    'amount' => $amount,
                    'budget' => $budget,
                    'variance' => is_null($budget) ? null : $budget - $amount,
                    'usage' => $budget && $budget > 0 ? round(($amount / $budget) * 100, 1) : null,
                ];
            })
            ->sortByDesc('amount')
            ->values();

        $budgetTotal = $categoryRows->sum(fn (array $row) => (float) ($row['budget'] ?? 0));
        $expenseTotal = $expenses->sum(fn (Expense $expense) => (float) $expense->amount);
        $budgetVariance = $budgetTotal > 0 ? $budgetTotal - $expenseTotal : null;

        return response()->json([
            'from' => $from->toDateString(),
            'to' => $to->toDateString(),
            'count' => $expenses->count(),
            'total' => $expenseTotal,
            'recurring' => $expenses->where('is_recurring', true)->sum(fn (Expense $expense) => (float) $expense->amount),
            'budget' => $budgetTotal,
            'budget_variance' => $budgetVariance,
            'budget_usage' => $budgetTotal > 0 ? round(($expenseTotal / $budgetTotal) * 100, 1) : null,
            'overdue_count' => TenantAccess::scopeExpenses(Expense::query(), $request->user())
                ->when($request->user()->isSuperAdmin() && $request->integer('tenant_id') > 0, fn ($query) => $query->where('tenant_id', $request->integer('tenant_id')))
                ->where('is_recurring', true)
                ->whereDate('next_due_on', '<', now()->toDateString())
                ->count(),
            'category_rows' => $categoryRows,
        ]);
    }

    public function categories(Request $request): AnonymousResourceCollection
    {
        // A super admin picks the tenant (2026-12-28); everyone else uses their own.
        $tenantId = $request->user()->isSuperAdmin() ? $request->integer('tenant_id') : $request->user()->tenant_id;

        $categories = ExpenseCategory::query()
            ->where('is_active', true)
            ->where(function ($query) use ($tenantId): void {
                $query->whereNull('tenant_id');

                if ($tenantId) {
                    $query->orWhere('tenant_id', $tenantId);
                }
            })
            ->orderBy('tenant_id')
            ->orderBy('name')
            ->get();

        return ExpenseCategoryResource::collection($categories);
    }

    public function store(Request $request, ExpenseManagementService $expenses): JsonResponse
    {
        $expense = $expenses->create($expenses->validated($request), $request->user());

        return (new ExpenseResource($expense->load('category')))
            ->response()
            ->setStatusCode(201);
    }

    /**
     * "We should be able to cancel recurring payment" (2026-12-11) -- the
     * mobile sibling of ExpensesIndex::cancelRecurring() on the web.
     */
    public function cancelRecurring(Request $request, Expense $expense, ExpenseManagementService $expenses): JsonResponse
    {
        $expense = $expenses->cancelRecurring($expense, $request->user());

        return (new ExpenseResource($expense->load('category')))->response();
    }

    /**
     * @return array{0: array<string, mixed>, 1: Carbon, 2: Carbon, 3: Builder}
     */
    private function filteredQuery(Request $request): array
    {
        $data = $request->validate([
            'preset' => ['nullable', Rule::in(['today', 'last_7_days', 'this_month', 'last_month', 'this_year'])],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date', 'after_or_equal:from'],
            'category' => ['nullable', 'integer', 'exists:expense_categories,id'],
            'search' => ['nullable', 'string', 'max:255'],
            'schedule' => ['nullable', Rule::in(['recurring', 'due_soon', 'overdue'])],
            'tenant_id' => ['nullable', 'integer', 'exists:tenants,id'],
        ]);

        if (filled($data['preset'] ?? null)) {
            [$from, $to] = $this->presetRange($data['preset']);
        } else {
            $from = filled($data['from'] ?? null) ? Carbon::parse($data['from'])->startOfDay() : now()->startOfMonth();
            $to = filled($data['to'] ?? null) ? Carbon::parse($data['to'])->endOfDay() : now()->endOfDay();
        }

        $query = TenantAccess::scopeExpenses(Expense::query(), $request->user())
            // A super admin acting for one tenant (2026-12-28).
            ->when($request->user()->isSuperAdmin() && filled($data['tenant_id'] ?? null), fn ($query) => $query->where('tenant_id', (int) $data['tenant_id']))
            ->when(
                filled($data['schedule'] ?? null),
                function ($query) use ($data): void {
                    $query
                        ->where('is_recurring', true)
                        ->whereNotNull('next_due_on')
                        ->when(
                            $data['schedule'] === 'due_soon',
                            fn ($query) => $query
                                ->whereDate('next_due_on', '>=', now()->toDateString())
                                ->whereDate('next_due_on', '<=', now()->addDays(30)->toDateString())
                        )
                        ->when(
                            $data['schedule'] === 'overdue',
                            fn ($query) => $query->whereDate('next_due_on', '<', now()->toDateString())
                        );
                },
                // whereDate() (not whereBetween() with plain date strings) --
                // SQLite's "date" cast preserves the midnight time component
                // as literal text ("2026-12-11 00:00:00"), which sorts AFTER
                // a bare "2026-12-11" upper bound in a lexicographic
                // whereBetween comparison and silently excludes same-day
                // rows under the test suite's SQLite DB even though the
                // identical comparison works fine against a real MySQL DATE
                // column (which strips the time part on write). whereDate()
                // truncates to the date part at the SQL level on both
                // engines, so it can't hit this discrepancy either way.
                fn ($query) => $query
                    ->whereDate('incurred_on', '>=', $from->toDateString())
                    ->whereDate('incurred_on', '<=', $to->toDateString())
            )
            ->when($request->filled('category'), fn ($query) => $query->where('expense_category_id', $request->integer('category')))
            ->when($request->filled('search'), function ($query) use ($request): void {
                $search = $request->string('search')->toString();

                $query->where(function ($query) use ($search): void {
                    $query
                        ->where('title', 'like', "%{$search}%")
                        ->orWhere('vendor', 'like', "%{$search}%")
                        ->orWhere('notes', 'like', "%{$search}%");
                });
            });

        return [$data, $from, $to, $query];
    }

    private function presetRange(string $preset): array
    {
        $today = now();

        return match ($preset) {
            'today' => [$today->copy()->startOfDay(), $today->copy()->endOfDay()],
            'last_7_days' => [$today->copy()->subDays(6)->startOfDay(), $today->copy()->endOfDay()],
            'last_month' => [$today->copy()->subMonthNoOverflow()->startOfMonth(), $today->copy()->subMonthNoOverflow()->endOfMonth()],
            'this_year' => [$today->copy()->startOfYear(), $today->copy()->endOfDay()],
            default => [$today->copy()->startOfMonth(), $today->copy()->endOfDay()],
        };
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
}
