<?php

namespace App\Support;

use App\Models\BillingPlan;
use App\Models\Shop;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Validation\ValidationException;

class BillingPlanLimits
{
    public static function assertCanCreateShop(User $user): void
    {
        self::assertWithinLimit($user, 'shop_limit', 'shops', 'shops');
    }

    public static function assertCanCreateRouter(User $user): void
    {
        self::assertWithinLimit($user, 'router_limit', 'routers', 'routers');
    }

    public static function assertCanCreatePackage(User $user): void
    {
        self::assertWithinLimit($user, 'package_limit', 'packages', 'packages');
    }

    public static function assertCanEnableWallet(User $user): void
    {
        if ($user->isSuperAdmin()) {
            return;
        }

        $tenant = Tenant::query()->with('currentBillingSubscription.billingPlan')->findOrFail($user->tenant_id);
        $subscription = $tenant->currentBillingSubscription;
        $plan = $subscription?->billingPlan;

        if (! $subscription || ! $plan || ! in_array($subscription->status, ['active', 'trialing'], true)) {
            throw ValidationException::withMessages([
                'billing' => 'Your tenant needs an active platform billing subscription before enabling the wallet.',
            ]);
        }

        $periodEnded = $subscription->current_period_ends_at && $subscription->current_period_ends_at->isPast();
        $trialEnded = $subscription->status === 'trialing' && $subscription->trial_ends_at && $subscription->trial_ends_at->isPast();

        if ($periodEnded || $trialEnded) {
            throw ValidationException::withMessages([
                'billing' => 'Your platform billing subscription has expired. Renew it before enabling the wallet.',
            ]);
        }

        if (! $plan->supports_wallet) {
            throw ValidationException::withMessages([
                'billing' => "Your {$plan->name} plan does not include the wallet feature. Upgrade your platform billing plan to enable it.",
            ]);
        }
    }

    /**
     * Mirrors assertCanEnableWallet() exactly, one layer deeper --
     * ClientResellingService::enable() must call this first.
     */
    public static function assertCanEnableClientReselling(User $user): void
    {
        if ($user->isSuperAdmin()) {
            return;
        }

        $tenant = Tenant::query()->with('currentBillingSubscription.billingPlan')->findOrFail($user->tenant_id);
        $subscription = $tenant->currentBillingSubscription;
        $plan = $subscription?->billingPlan;

        if (! $subscription || ! $plan || ! in_array($subscription->status, ['active', 'trialing'], true)) {
            throw ValidationException::withMessages([
                'billing' => 'Your tenant needs an active platform billing subscription before enabling client reselling.',
            ]);
        }

        $periodEnded = $subscription->current_period_ends_at && $subscription->current_period_ends_at->isPast();
        $trialEnded = $subscription->status === 'trialing' && $subscription->trial_ends_at && $subscription->trial_ends_at->isPast();

        if ($periodEnded || $trialEnded) {
            throw ValidationException::withMessages([
                'billing' => 'Your platform billing subscription has expired. Renew it before enabling client reselling.',
            ]);
        }

        if (! $plan->supports_client_reselling) {
            throw ValidationException::withMessages([
                'billing' => "Your {$plan->name} plan does not include client reselling. Upgrade your platform billing plan to enable it.",
            ]);
        }
    }

    /**
     * 2026-12-11, direct follow-up once a real gap was spotted in the
     * tenant-level platform billing story: unlike the Client-tier lapse
     * enforcement (hotspot:enforce-client-billing, which hard-locks a
     * lapsed Client out of the app and voids its unused vouchers), a
     * tenant whose own platform subscription lapses was never actually
     * stopped from doing the one thing that keeps real money flowing --
     * selling and redeeming vouchers through routers they'd already
     * provisioned. assertWithinLimit()/assertCanEnableWallet()/
     * assertCanEnableClientReselling() above only ever gate NEW shops/
     * routers/packages/features, never voucher redemption.
     *
     * Deliberately NOT modeled on the Client-tier's own void-on-lapse
     * design -- direct user pushback: "instead of voiding unused voucher
     * which already cost to print why not restrict them from activating
     * unused voucher." Voiding destroys a sunk printing cost permanently;
     * this instead withholds just the service the voucher ultimately
     * grants (hotspot access) for as long as the tenant stays lapsed,
     * and self-heals the moment they renew -- VoucherManagementService::
     * redeem() checks this directly, right alongside its existing void/
     * already-used/package-inactive checks. `createBatch()`/`markSold()`
     * were initially left deliberately ungated ("a tenant can keep
     * printing while sorting out payment") -- widened the same day on
     * direct follow-up ("Creating new voucher batches and markSold()
     * should also be gated") via the sibling assertCanManageVouchers()
     * below, since an unlimited supply of fresh, still-sellable vouchers
     * removes the exact renewal pressure this feature exists to create.
     *
     * Takes a Tenant, not a User, since redeem()'s one caller (an
     * anonymous hotspot customer redeeming a code on the captive portal)
     * has no acting user at all -- no super_admin bypass needed either,
     * since this is purely "does THIS tenant's own subscription
     * currently cover this," independent of who's asking.
     */
    public static function tenantHasUsableBillingAccess(Tenant $tenant): bool
    {
        $subscription = $tenant->currentBillingSubscription;

        if (! $subscription || ! in_array($subscription->status, ['active', 'trialing'], true)) {
            return false;
        }

        $periodEnded = $subscription->current_period_ends_at && $subscription->current_period_ends_at->isPast();
        $trialEnded = $subscription->status === 'trialing' && $subscription->trial_ends_at && $subscription->trial_ends_at->isPast();

        return ! ($periodEnded || $trialEnded);
    }

    /**
     * Combines the tenant's own platform billing check with -- when the
     * shop belongs to a reseller's Client (the Reseller model's own
     * sub-customer tier, see Client::hasUsableBillingAccess()) -- that
     * Client's own billing too. Direct live report, 2026-12-15: "I was
     * able to generate voucher and redeem it while the subscription is
     * expired" surfaced that a Client's OWN lapsed subscription previously
     * had zero effect on voucher creation/sale/redemption for that
     * Client's own shops at all, since every call site only ever checked
     * the overarching tenant's (the reseller's own) platform subscription.
     * A shop not owned by any Client (shop->client_id null, the common
     * case for every tenant that isn't reselling) is unaffected -- only
     * the tenant check applies, exactly as before.
     */
    public static function shopHasUsableBillingAccess(Shop $shop): bool
    {
        if (! self::tenantHasUsableBillingAccess($shop->tenant)) {
            return false;
        }

        return $shop->client === null || $shop->client->hasUsableBillingAccess();
    }

    /**
     * 2026-12-11, direct follow-up: the assertion sibling of
     * tenantHasUsableBillingAccess() above, for the two call sites that
     * DO have a real acting User -- VoucherManagementService::createBatch()
     * (a brand-new batch of still-sellable vouchers) and markSold() (an
     * unused voucher being converted into a recorded cash sale). Both are
     * genuinely "putting more sellable inventory into play" the same way
     * creating a new shop/router/package already is, so this mirrors
     * assertWithinLimit()'s own super_admin-bypass shape rather than
     * tenantHasUsableBillingAccess()'s no-user one.
     *
     * Widened 2026-12-15 from `Tenant $tenant` to `Shop $shop` so this can
     * also check the owning Client's own lapse (see
     * shopHasUsableBillingAccess() above) -- kept as two separate checks
     * with distinct messages (rather than one bare
     * shopHasUsableBillingAccess() call) so the acting user, almost always
     * the reseller's own tenant_admin/tenant_staff creating this on a
     * Client's behalf, gets told which of the two subscriptions actually
     * lapsed.
     */
    public static function assertCanManageVouchers(User $user, Shop $shop, string $action): void
    {
        if ($user->isSuperAdmin()) {
            return;
        }

        if (! self::tenantHasUsableBillingAccess($shop->tenant)) {
            throw ValidationException::withMessages([
                'billing' => "Your platform billing subscription has expired. Renew it before {$action}.",
            ]);
        }

        if ($shop->client !== null && ! $shop->client->hasUsableBillingAccess()) {
            throw ValidationException::withMessages([
                'billing' => "This shop's Client subscription has expired. Renew it before {$action}.",
            ]);
        }
    }

    /**
     * 2026-12-11, direct request: "the feature hotspot, lan, staff, pos,
     * pppoe, can be based on plan, so not every tenant could be able to
     * check the options when provisioning a router." Scoped to just these
     * four (hotspot has no enable toggle anywhere in this codebase at all
     * -- it's always on -- so there's nothing to gate there without a much
     * bigger change than this request asked for). A boolean check, not an
     * assertion, since the router wizard needs to know whether to even
     * *show* a toggle, not just whether to block saving one -- super_admin
     * always sees every feature regardless of any tenant's own plan.
     */
    public static function planSupportsFeature(User $user, string $feature): bool
    {
        if ($user->isSuperAdmin()) {
            return true;
        }

        $plan = self::activePlanFor($user);

        if (! $plan) {
            return false;
        }

        return (bool) ($plan->{"supports_{$feature}"} ?? true);
    }

    /**
     * The server-side enforcement sibling of planSupportsFeature() above --
     * RouterManagementService::rules()/normalize() calls this before
     * saving a router with one of these four networks enabled, so a
     * direct POST can't bypass a hidden-but-not-actually-blocked UI toggle.
     */
    public static function assertCanEnableFeature(User $user, string $feature, string $label): void
    {
        if (self::planSupportsFeature($user, $feature)) {
            return;
        }

        throw ValidationException::withMessages([
            'billing' => "Your current platform billing plan does not include {$label}. Upgrade your plan to enable it.",
        ]);
    }

    private static function activePlanFor(User $user): ?BillingPlan
    {
        $tenant = Tenant::query()->with('currentBillingSubscription.billingPlan')->find($user->tenant_id);

        return $tenant ? self::activePlanForTenant($tenant) : null;
    }

    /**
     * The tenant-based sibling of activePlanFor() above -- needed for any
     * caller with no acting User at all, e.g. an anonymous hotspot
     * customer's own portal page (PortalController::renderForMac()),
     * which still has to know whether the shop's tenant is on a plan
     * that unlocks a premium feature like a hotspot template.
     */
    public static function activePlanForTenant(Tenant $tenant): ?BillingPlan
    {
        $subscription = $tenant->currentBillingSubscription;
        $plan = $subscription?->billingPlan;

        if (! $subscription || ! $plan || ! in_array($subscription->status, ['active', 'trialing'], true)) {
            return null;
        }

        $periodEnded = $subscription->current_period_ends_at && $subscription->current_period_ends_at->isPast();
        $trialEnded = $subscription->status === 'trialing' && $subscription->trial_ends_at && $subscription->trial_ends_at->isPast();

        if ($periodEnded || $trialEnded) {
            return null;
        }

        return $plan;
    }

    /**
     * The tenant-based sibling of planSupportsFeature() below -- same
     * generic supports_{$feature} column read, just resolved from a
     * Tenant directly rather than through an acting User (and with no
     * super_admin bypass, since there's no acting admin in this context
     * at all).
     */
    public static function tenantSupportsFeature(Tenant $tenant, string $feature): bool
    {
        $plan = self::activePlanForTenant($tenant);

        return $plan ? (bool) ($plan->{"supports_{$feature}"} ?? false) : false;
    }

    public static function usageSummary(User $user, string $resource): ?array
    {
        if ($user->isSuperAdmin()) {
            return null;
        }

        $tenant = self::tenantWithBillingCounts($user);
        $subscription = $tenant->currentBillingSubscription;
        $plan = $subscription?->billingPlan;

        $resources = [
            'shops' => ['label' => 'locations', 'count' => (int) $tenant->shops_count, 'limit' => $plan?->shop_limit],
            'routers' => ['label' => 'routers', 'count' => (int) $tenant->routers_count, 'limit' => $plan?->router_limit],
            'packages' => ['label' => 'packages', 'count' => (int) $tenant->packages_count, 'limit' => $plan?->package_limit],
        ];

        $selected = $resources[$resource] ?? null;

        if (! $selected) {
            return null;
        }

        $limit = $selected['limit'];
        $remaining = $limit === null ? null : max(0, $limit - $selected['count']);
        $canCreate = $subscription
            && $plan
            && in_array($subscription->status, ['active', 'trialing'], true)
            && ! ($subscription->current_period_ends_at && $subscription->current_period_ends_at->isPast())
            && ! ($subscription->status === 'trialing' && $subscription->trial_ends_at && $subscription->trial_ends_at->isPast())
            && ($limit === null || $selected['count'] < $limit);

        return [
            'plan_name' => $plan?->name ?? 'No platform plan',
            'status' => $subscription ? str($subscription->status)->replace('_', ' ')->title()->toString() : 'Not subscribed',
            'resource_label' => $selected['label'],
            'used' => $selected['count'],
            'limit' => $limit,
            'limit_label' => $limit === null ? 'Unlimited' : number_format($limit),
            'remaining_label' => $remaining === null ? 'Unlimited' : number_format($remaining),
            'can_create' => $canCreate,
            'message' => $canCreate
                ? 'You can add this item under the current platform plan.'
                : 'Choose or renew a platform plan before adding more '.$selected['label'].'.',
        ];
    }

    private static function assertWithinLimit(User $user, string $limitColumn, string $countRelation, string $label): void
    {
        if ($user->isSuperAdmin()) {
            return;
        }

        $tenant = self::tenantWithBillingCounts($user);

        $subscription = $tenant->currentBillingSubscription;
        $plan = $subscription?->billingPlan;

        if (! $subscription || ! $plan || ! in_array($subscription->status, ['active', 'trialing'], true)) {
            throw ValidationException::withMessages([
                'billing' => 'Your tenant needs an active platform billing subscription before adding '.$label.'.',
            ]);
        }

        $periodEnded = $subscription->current_period_ends_at && $subscription->current_period_ends_at->isPast();
        $trialEnded = $subscription->trial_ends_at && $subscription->trial_ends_at->isPast();

        if ($periodEnded || ($subscription->status === 'trialing' && $trialEnded)) {
            throw ValidationException::withMessages([
                'billing' => 'Your platform billing subscription has expired. Renew it before adding '.$label.'.',
            ]);
        }

        $limit = $plan->{$limitColumn};

        if ($limit === null) {
            return;
        }

        $currentCount = (int) $tenant->{$countRelation.'_count'};

        if ($currentCount >= $limit) {
            throw ValidationException::withMessages([
                'billing' => "Your {$plan->name} plan allows {$limit} {$label}. Upgrade your platform billing plan to add more.",
            ]);
        }
    }

    private static function tenantWithBillingCounts(User $user): Tenant
    {
        return Tenant::query()
            ->with('currentBillingSubscription.billingPlan')
            ->withCount([
                'shops',
                'shops as routers_count' => fn ($query) => $query->join('routers', 'routers.shop_id', '=', 'shops.id')->whereNull('routers.deleted_at'),
                'shops as packages_count' => fn ($query) => $query->join('packages', 'packages.shop_id', '=', 'shops.id'),
            ])
            ->findOrFail($user->tenant_id);
    }
}
