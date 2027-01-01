<?php

namespace App\Services;

use App\Models\Payment;
use App\Models\Shop;
use App\Models\User;
use App\Support\DisplayTime;
use App\Support\PaymentGatewayCatalog;
use App\Support\TenantAccess;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

class PaymentReportService
{
    public function presets(): array
    {
        return [
            'today' => 'Today',
            'last_7_days' => '7 days',
            'this_month' => 'This month',
            'last_month' => 'Last month',
            'this_year' => 'This year',
        ];
    }

    public function filters(array $input): array
    {
        $data = Validator::make($input, [
            'preset' => ['nullable', 'in:today,last_7_days,this_month,last_month,this_year'],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date', 'after_or_equal:from'],
            'search' => ['nullable', 'string', 'max:255'],
            'status' => ['nullable', 'in:attention,pending,successful,failed,verification_failed'],
            'provider' => ['nullable', 'in:'.implode(',', array_keys(PaymentGatewayCatalog::paymentMethods()))],
            'channel' => ['nullable', 'in:online,offline'],
            'shop_id' => ['nullable', 'integer'],
        ])->validate();

        $preset = $data['preset'] ?? null;

        if ($preset) {
            [$from, $to] = $this->presetRange($preset);
        } else {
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
            'search' => $data['search'] ?? null,
            'status' => $data['status'] ?? null,
            'provider' => $data['provider'] ?? null,
            'channel' => $data['channel'] ?? null,
            'shop_id' => filled($data['shop_id'] ?? null) ? (int) $data['shop_id'] : null,
        ];
    }

    public function query(User $user, array $filters)
    {
        // 2026-12-14, direct request ("If tenant has more than one shop we
        // should have Filter for shop in... transaction"): resolved against
        // TenantAccess::scopeShops() rather than trusted as-submitted, the
        // same safety SalesReportService::build() already established for
        // its own shop_id filter -- a shop_id belonging to another tenant
        // silently falls back to "every shop this user can see" instead of
        // leaking or erroring.
        $shops = TenantAccess::scopeShops(Shop::query(), $user)->pluck('id');
        $shopId = $filters['shop_id'] && $shops->contains($filters['shop_id']) ? $filters['shop_id'] : null;

        return TenantAccess::scopePayments(
            Payment::query()->with(['shop.tenant', 'package', 'customer', 'subscription', 'voucher', 'pppoeSubscriber']),
            $user
        )
            ->when($shopId, fn ($query) => $query->where('shop_id', $shopId))
            ->whereBetween('created_at', [$filters['from_date'], $filters['to_date']])
            ->when(filled($filters['search']), function ($query) use ($filters): void {
                $search = $filters['search'];

                $query->where(function ($query) use ($search): void {
                    $query
                        ->where('tx_ref', 'like', "%{$search}%")
                        ->orWhere('provider_reference', 'like', "%{$search}%")
                        ->orWhereHas('customer', fn ($customer) => $customer
                            ->where('email', 'like', "%{$search}%")
                            ->orWhere('phone', 'like', "%{$search}%")
                            ->orWhere('mac_address', 'like', "%{$search}%"))
                        ->orWhereHas('shop', fn ($shop) => $shop->where('name', 'like', "%{$search}%"))
                        ->orWhereHas('package', fn ($package) => $package->where('name', 'like', "%{$search}%"))
                        ->orWhereHas('voucher', fn ($voucher) => $voucher->where('code', 'like', "%{$search}%"));
                });
            })
            ->when($filters['status'] === 'attention', fn ($query) => $query->whereIn('status', ['pending', 'failed', 'verification_failed']))
            ->when(filled($filters['status']) && $filters['status'] !== 'attention', fn ($query) => $query->where('status', $filters['status']))
            ->when(filled($filters['provider']), fn ($query) => $query->where('provider', $filters['provider']))
            ->when($filters['channel'] === 'online', fn ($query) => $query->whereIn('provider', PaymentGatewayCatalog::onlineProviderKeys()))
            ->when($filters['channel'] === 'offline', fn ($query) => $query->whereNotIn('provider', PaymentGatewayCatalog::onlineProviderKeys()));
    }

    public function summary($query): array
    {
        $summaryQuery = clone $query;
        $successfulQuery = (clone $summaryQuery)->where('status', 'successful');
        $pendingQuery = (clone $summaryQuery)->where('status', 'pending');
        $failedQuery = (clone $summaryQuery)->whereIn('status', ['failed', 'verification_failed']);

        return [
            'count' => (clone $summaryQuery)->count(),
            'successful_count' => (clone $summaryQuery)->where('status', 'successful')->count(),
            'pending_count' => (clone $summaryQuery)->where('status', 'pending')->count(),
            'failed_count' => (clone $summaryQuery)->whereIn('status', ['failed', 'verification_failed'])->count(),
            'successful_revenue' => (clone $successfulQuery)->sum(DB::raw('coalesce(nullif(gross_amount, 0), amount)')),
            'pending_value' => (clone $pendingQuery)->sum(DB::raw('coalesce(nullif(gross_amount, 0), amount)')),
            'failed_value' => (clone $failedQuery)->sum(DB::raw('coalesce(nullif(gross_amount, 0), amount)')),
            'platform_fee' => (clone $successfulQuery)->sum('platform_fee_amount'),
            'tenant_net' => (clone $successfulQuery)->sum(DB::raw('coalesce(nullif(tenant_net_amount, 0), coalesce(nullif(gross_amount, 0), amount) - platform_fee_amount)')),
        ];
    }

    public function statusLabel(?string $status): string
    {
        return match ($status) {
            'attention' => 'Needs attention',
            'verification_failed' => 'Verification failed',
            'successful' => 'Successful',
            'pending' => 'Pending',
            'failed' => 'Failed',
            'abandoned' => 'Abandoned',
            default => 'All',
        };
    }

    public function providerLabel(?string $provider): string
    {
        return $provider ? PaymentGatewayCatalog::providerLabel($provider) : 'All';
    }

    public function channelLabel(?string $channel): string
    {
        return match ($channel) {
            'online' => 'Online',
            'offline' => 'Offline',
            default => 'All',
        };
    }

    public function queryParams(array $filters): array
    {
        return array_filter([
            'preset' => $filters['preset'],
            'from' => $filters['preset'] ? null : $filters['from'],
            'to' => $filters['preset'] ? null : $filters['to'],
            'search' => $filters['search'],
            'status' => $filters['status'],
            'provider' => $filters['provider'],
            'channel' => $filters['channel'],
            'shop_id' => $filters['shop_id'],
        ], fn ($value) => filled($value));
    }

    private function presetRange(string $preset): array
    {
        $today = DisplayTime::now();

        return match ($preset) {
            'today' => [
                $today->copy()->startOfDay(),
                $today->copy()->endOfDay(),
            ],
            'last_7_days' => [
                $today->copy()->subDays(6)->startOfDay(),
                $today->copy()->endOfDay(),
            ],
            'last_month' => [
                $today->copy()->subMonthNoOverflow()->startOfMonth(),
                $today->copy()->subMonthNoOverflow()->endOfMonth(),
            ],
            'this_year' => [
                $today->copy()->startOfYear(),
                $today->copy()->endOfDay(),
            ],
            default => [
                $today->copy()->startOfMonth(),
                $today->copy()->endOfDay(),
            ],
        };
    }
}
