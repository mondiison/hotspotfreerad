<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Tenant;
use App\Services\OfflineBillingPaymentService;
use App\Services\RenewalCouponService;
use App\Support\SubscriptionTimeline;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The tenant's own platform subscription, for the operator app's Home and
 * More cards (2026-12-27): plan, trial or period end, days left, and where
 * to renew. Tenant admins only (not in StaffPermissions, so operators are
 * denied by default); a super admin has no tenant, so gets "none".
 */
class PlatformBillingController extends Controller
{
    public function status(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_unless($user->isTenantAdmin() || $user->isSuperAdmin(), 403);

        $tenant = $user->tenant_id ? Tenant::with('currentBillingSubscription.billingPlan')->find($user->tenant_id) : null;
        $subscription = $tenant?->currentBillingSubscription;

        return response()->json([
            'data' => SubscriptionTimeline::summary($subscription, $subscription?->billingPlan?->name, route('admin.billing.index')),
            // A coupon the super admin is offering on renewal (2026-12-28).
            'renewal_coupon' => $tenant ? app(RenewalCouponService::class)->offerFor($tenant) : null,
            // Pay by bank transfer (2026-12-28); null when not set up.
            'offline_payment' => $tenant ? app(OfflineBillingPaymentService::class)->detailsFor($tenant, $subscription?->billingPlan?->name, $subscription?->billingPlan ? (float) $subscription->billingPlan->monthly_price : null) : null,
        ]);
    }
}
