<?php

namespace App\Services;

use App\Models\Payment;
use App\Models\PosDevice;
use App\Models\PppoeSubscriber;
use App\Models\Router;
use App\Models\Shop;
use App\Models\Subscription;
use App\Models\User;
use App\Models\Voucher;
use App\Support\RadiusAccountingStats;
use App\Support\TenantAccess;

/**
 * "the kpi and stats on the mobile app have not change" (2026-12-12) --
 * the web admin dashboard's own "Needs Your Attention" section (see
 * DashboardController's own docblocks for the full reasoning behind each
 * figure's window) was built web-only and never reached the mobile app's
 * Home screen at all. This is the shared, self-contained extraction of
 * those exact figures (minus the web-only sparkline and the full renewal
 * queues, which a compact mobile card doesn't need) -- a plain User in,
 * so it's callable from both the mobile Api\DashboardController and,
 * later, DashboardController itself without either side re-deriving the
 * numbers a second, possibly-drifting way.
 *
 * PPPoE/POS "due soon" deliberately duplicate just the small
 * whereBetween() query DashboardController::pppoeSummary()/posSummary()
 * already compute, rather than calling those methods directly -- those
 * two also compute several other fields (total/active/expired/disabled/
 * unsynced/online/renewal_queue) for the web dashboard's separate "POS/
 * PPPoE Service Desk" accordion sections, which this summary has no need
 * of and shouldn't risk coupling to.
 */
class DashboardAttentionService
{
    public function __construct(private readonly RadiusAccountingStats $radiusStats) {}

    /**
     * The shops the figures cover: everything the user can see, optionally
     * narrowed to one tenant and/or one shop (the super admin's Home filter,
     * 2027-01-02). Narrowing only ever happens inside what TenantAccess
     * already allows, so an id outside the user's reach just returns nothing.
     */
    public function shopIds(User $user, ?int $tenantId = null, ?int $shopId = null)
    {
        return TenantAccess::scopeShops(Shop::query(), $user)
            ->when($tenantId, fn ($query) => $query->where('tenant_id', $tenantId))
            ->when($shopId, fn ($query) => $query->whereKey($shopId))
            ->pluck('id');
    }

    public function summary(User $user, ?int $tenantId = null, ?int $shopId = null): array
    {
        $shopIds = $this->shopIds($user, $tenantId, $shopId);
        $routers = TenantAccess::scopeRouters(Router::query(), $user)->whereIn('shop_id', $shopIds)->get();
        $this->radiusStats->refreshRouterHealth($routers);

        $awaitingRedemption = $this->awaitingRedemption($shopIds);
        $paymentHealth = $this->paymentHealth24h($shopIds);

        return [
            'hotspot_due_soon' => Subscription::query()
                ->whereIn('shop_id', $shopIds)
                ->where('expires_at', '>', now())
                ->where('expires_at', '<=', now()->addHours(24))
                ->count(),
            'pppoe_due_soon' => PppoeSubscriber::query()
                ->whereIn('shop_id', $shopIds)
                ->where('is_active', true)
                ->whereBetween('expires_at', [now(), now()->addDays(7)])
                ->count(),
            'pos_due_soon' => PosDevice::query()
                ->whereIn('shop_id', $shopIds)
                ->where('is_active', true)
                ->whereBetween('expires_at', [now(), now()->addDays(7)])
                ->count(),
            'vouchers_awaiting_redemption' => $awaitingRedemption['count'],
            'vouchers_awaiting_redemption_value' => $awaitingRedemption['total_value'],
            'payment_attention_count' => $paymentHealth['attention_count'],
            'payment_attention_rate' => $paymentHealth['attention_rate'],
            'router_count' => $routers->count(),
            'offline_router_count' => $routers->count() - $routers->where('detected_status', 'Online')->count(),
        ];
    }

    /**
     * Mirrors VouchersIndex::scopeAwaitingRedemption()'s exact query shape
     * -- a genuinely paid-for voucher is still DB status 'unused' right up
     * until redeemed, so this is a payment-join check, not a new status
     * value (see that method's own docblock).
     */
    private function awaitingRedemption($shopIds): array
    {
        $vouchers = Voucher::query()
            ->whereIn('shop_id', $shopIds)
            ->where('status', 'unused')
            ->whereHas('payment', fn ($payment) => $payment->where('status', 'successful'))
            ->with('payment')
            ->get();

        return [
            'count' => $vouchers->count(),
            'total_value' => (float) $vouchers->sum(fn (Voucher $voucher) => (float) ($voucher->payment?->amount ?? 0)),
        ];
    }

    private function paymentHealth24h($shopIds): array
    {
        $payments = Payment::query()
            ->whereIn('shop_id', $shopIds)
            ->whereBetween('created_at', [now()->subHours(24), now()])
            ->get();

        $pending = $payments->where('status', 'pending');
        $failed = $payments->filter(fn (Payment $payment) => in_array($payment->status, ['failed', 'verification_failed'], true));
        $totalAttempts = $payments->count();
        $attentionCount = $pending->count() + $failed->count();

        return [
            'attention_count' => $attentionCount,
            'attention_rate' => $totalAttempts > 0 ? round(($attentionCount / $totalAttempts) * 100, 1) : null,
        ];
    }
}
