<?php

namespace App\Services;

use App\Models\BillingPlan;
use App\Models\PlatformBillingPayment;
use App\Models\Tenant;
use App\Models\TenantBillingSubscription;
use App\Models\User;
use App\Notifications\TenantAdminTemporaryPassword;
use App\Services\Payments\GatewayCredentials;
use App\Services\Payments\Gateways\PaystackGateway;
use App\Support\BillingPlanLimits;
use App\Support\SubscriptionTimeline;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;

class TenantManagementService
{
    public function rules(?Tenant $tenant = null): array
    {
        $ownerUserId = $tenant
            ? $this->ownerUserFor($tenant)?->id
            : null;

        return [
            'company_name' => ['required', 'string', 'max:255'],
            'slug' => [
                'nullable',
                'string',
                'max:255',
                'alpha_dash:ascii',
                Rule::notIn(['admin', 'api', 'hotspot', 'login', 'logout', 'storage', 'build']),
                Rule::unique('tenants', 'slug')->ignore($tenant?->id),
            ],
            'owner_email' => [
                'required',
                'email',
                'max:255',
                Rule::unique('tenants', 'owner_email')->ignore($tenant?->id),
                Rule::unique('users', 'email')->ignore($ownerUserId),
            ],
            'subscription_plan' => ['required', 'string', 'max:50'],
            'billing_model' => ['nullable', 'string', Rule::in(['subscription', 'commission'])],
            'commission_rate' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'client_commission_rate' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'default_client_trial_days' => ['nullable', 'integer', 'min:0', 'max:365'],
            'auto_void_unused_vouchers_every_cycle' => ['nullable', 'boolean'],
            'trial_ends_at' => ['nullable', 'date'],
            'is_active' => ['nullable', 'boolean'],
            'require_two_factor' => ['nullable', 'boolean'],
            'online_payments_enabled' => ['nullable', 'boolean'],
            'public_site_enabled' => ['nullable', 'boolean'],
            'brand_color' => ['required', 'string', 'regex:/^#[0-9A-Fa-f]{6}$/'],
            'public_site_tagline' => ['nullable', 'string', 'max:255'],
            'public_site_about' => ['nullable', 'string', 'max:2000'],
            'contact_phone' => ['nullable', 'string', 'max:255'],
            'contact_email' => ['nullable', 'email', 'max:255'],
            'contact_address' => ['nullable', 'string', 'max:1000'],
            ...app(TenantLocaleService::class)->rules(),
        ];
    }

    public function validated(Request $request, ?Tenant $tenant = null): array
    {
        $this->assertSuperAdmin($request->user());

        return $this->normalize($request->validate($this->rules($tenant)) + [
            'is_active' => false,
            'require_two_factor' => false,
            // Default true to match the online_payments_enabled column's
            // own default -- this plain-form path has no checkbox for it,
            // and a new tenant should keep today's behavior (online
            // payments available) unless a super admin explicitly turns
            // it off afterward via TenantsIndex.
            'online_payments_enabled' => true,
            'public_site_enabled' => false,
            'brand_color' => '#0f766e',
            'billing_model' => 'subscription',
            'commission_rate' => 0,
            'auto_void_unused_vouchers_every_cycle' => false,
        ]);
    }

    public function create(array $data, User $actor): Tenant
    {
        $this->assertSuperAdmin($actor);
        $password = Str::random(16);

        $tenantAdmin = DB::transaction(function () use ($data, $password): User {
            $tenant = Tenant::create(array_merge($this->normalize($data), app(TenantLocaleService::class)->attributes($data)));

            return User::create([
                'tenant_id' => $tenant->id,
                'name' => $tenant->company_name.' Admin',
                'email' => $tenant->owner_email,
                'role' => 'tenant_admin',
                'is_active' => $tenant->is_active,
                'must_change_password' => true,
                'password' => $password,
            ]);
        });

        $tenantAdmin->notify(new TenantAdminTemporaryPassword($tenantAdmin->tenant, $password));

        return $tenantAdmin->tenant;
    }

    public function update(Tenant $tenant, array $data, User $actor): Tenant
    {
        $this->assertSuperAdmin($actor);
        $normalized = array_merge($this->normalize($data), app(TenantLocaleService::class)->attributes($data, $tenant));
        $previousCurrency = $tenant->currencyCode();
        $previousRequireTwoFactor = (bool) $tenant->require_two_factor;

        $previousTrialEnd = $tenant->trial_ends_at?->toIso8601String();

        DB::transaction(function () use ($tenant, $normalized, $previousCurrency): void {
            $ownerUser = $this->ownerUserFor($tenant);

            $tenant->update($normalized);
            app(TenantLocaleService::class)->syncCurrency($tenant, $previousCurrency);

            if ($ownerUser) {
                $ownerUser->update([
                    'email' => $tenant->owner_email,
                    'is_active' => $tenant->is_active,
                ]);
            }
        });

        // 2026-12-27: "Trial ends at" on the tenant form used to be saved
        // but never used (access follows the subscription's own trial date).
        // A changed value now moves the trial subscription's end too.
        $newTrialEnd = $tenant->trial_ends_at?->toIso8601String();
        $subscription = $tenant->loadMissing('currentBillingSubscription')->currentBillingSubscription;
        if ($newTrialEnd && $newTrialEnd !== $previousTrialEnd && $subscription?->status === 'trialing') {
            $this->setSubscriptionEndDate($tenant, $tenant->trial_ends_at->toDateString(), $actor);
        }

        if ($previousRequireTwoFactor !== (bool) $tenant->require_two_factor) {
            app(SecurityActivityService::class)->log(
                $actor,
                'tenant_two_factor_policy_updated',
                'Tenant two-factor policy updated.',
                [
                    'tenant_id' => $tenant->id,
                    'tenant' => $tenant->company_name,
                    'owner_email' => $tenant->owner_email,
                    'required' => (bool) $tenant->require_two_factor,
                ]
            );
        }

        return $tenant;
    }

    /**
     * 2026-10-10: separate from update()/normalize()'s general tenant-edit
     * form deliberately -- this is a super-admin-only pilot control for
     * automated subaccount settlement (see Shop::paymentGateway()), not a
     * field a tenant would ever see or set themselves, and bundling it
     * into the shared create/update data array would also need teaching
     * that array about a brand-new tenant never having one yet. Only
     * Paystack has a real integration today (GatewayCredentialResolver/
     * PaystackGateway), so that's the only accepted non-null value for
     * now -- deliberately not just "any wallet-capable gateway," since
     * picking one with no actual subaccount code path would silently do
     * nothing at charge time.
     */
    /**
     * 2026-12-11, direct request after a live report that the Tenants
     * page's own "Subscription plan" field (a plain free-text input,
     * `subscription_plan` -- only ever used for a cosmetic badge on the
     * tenant's own public site, see public-site.blade.php) was being
     * mistaken for the tenant's REAL platform billing plan, which until
     * now only ever lived on admin/billing's own separate manual-
     * assignment form (BillingController::storeSubscription()). This is
     * the sibling of that form, reachable directly from the Tenants edit
     * page -- same "create a new TenantBillingSubscription row, which
     * `currentBillingSubscription()`'s `latestOfMany()` immediately makes
     * current" mechanism, just a single plan picker rather than the full
     * status/date form (trialing/past_due/custom dates still need
     * admin/billing's own, more deliberate form).
     *
     * $billingPlanId === null is a deliberate no-op, never a cancellation
     * -- a quick-edit dropdown is the wrong place to retire a tenant's
     * subscription; that stays an explicit action on admin/billing. Re-
     * picking the SAME plan the tenant is already usably on is also a
     * no-op (via BillingPlanLimits::tenantHasUsableBillingAccess(), the
     * same check voucher creation/redemption now gate on) -- but picking
     * the same plan while LAPSED (past_due/expired period/expired trial)
     * creates a fresh, active subscription, which is exactly "renew."
     */
    /**
     * Change when the tenant's current subscription ends (2026-12-27), from
     * the Tenants edit panel: the trial end for a trial, otherwise the paid
     * period end. Moving a lapsed subscription's end into the future makes
     * it active again. Every change is kept in the row's payload and the
     * security log.
     */
    public function setSubscriptionEndDate(Tenant $tenant, string $date, User $actor): Tenant
    {
        $this->assertSuperAdmin($actor);

        $subscription = $tenant->loadMissing('currentBillingSubscription')->currentBillingSubscription;
        if (! $subscription) {
            throw ValidationException::withMessages(['subscription_ends_at' => 'This tenant has no subscription yet. Assign a plan first.']);
        }

        $endsAt = Carbon::parse($date)->endOfDay();
        $isTrial = $subscription->status === 'trialing';
        $before = [
            'status' => $subscription->status,
            'trial_ends_at' => $subscription->trial_ends_at?->toIso8601String(),
            'current_period_ends_at' => $subscription->current_period_ends_at?->toIso8601String(),
        ];

        $changes = $isTrial ? ['trial_ends_at' => $endsAt] : ['current_period_ends_at' => $endsAt];
        if (! $isTrial && $endsAt->isFuture() && in_array($subscription->status, ['past_due', 'expired', 'canceled', 'cancelled'], true)) {
            $changes['status'] = 'active';
        }

        $payload = (array) ($subscription->payload ?? []);
        $payload['edits'][] = ['by' => $actor->email, 'at' => now()->toIso8601String(), 'from' => $before, 'note' => 'End date changed from the Tenants page.'];
        $subscription->forceFill($changes + ['payload' => $payload])->save();
        if ($isTrial) {
            $tenant->forceFill(['trial_ends_at' => $endsAt])->saveQuietly();
        }

        app(SecurityActivityService::class)->log(
            $actor,
            'tenant_subscription_end_changed',
            'Tenant subscription end date changed.',
            ['tenant_id' => $tenant->id, 'subscription_id' => $subscription->id, 'ends_at' => $endsAt->toIso8601String()],
        );

        return $tenant->refresh();
    }

    public function setBillingPlan(Tenant $tenant, ?int $billingPlanId, User $actor): Tenant
    {
        $this->assertSuperAdmin($actor);

        if ($billingPlanId === null) {
            return $tenant;
        }

        $tenant->loadMissing('currentBillingSubscription');
        $currentSubscription = $tenant->currentBillingSubscription;

        $alreadyOnThisPlanAndUsable = $currentSubscription
            && (int) $currentSubscription->billing_plan_id === $billingPlanId
            && BillingPlanLimits::tenantHasUsableBillingAccess($tenant);

        if ($alreadyOnThisPlanAndUsable) {
            return $tenant;
        }

        $plan = BillingPlan::findOrFail($billingPlanId);

        TenantBillingSubscription::create([
            'tenant_id' => $tenant->id,
            'billing_plan_id' => $plan->id,
            'status' => 'active',
            'amount' => $plan->chargeFor($tenant)['amount'],
            'currency' => $plan->chargeFor($tenant)['currency'],
            'current_period_starts_at' => now(),
            'current_period_ends_at' => now()->addMonth(),
            'payload' => [
                'created_by' => $actor->email,
                'note' => 'Assigned from the Tenants edit page.',
            ],
        ]);

        app(SecurityActivityService::class)->log(
            $actor,
            'tenant_billing_plan_assigned',
            'Tenant platform billing plan assigned.',
            [
                'tenant_id' => $tenant->id,
                'tenant' => $tenant->company_name,
                'previous_billing_plan_id' => $currentSubscription?->billing_plan_id,
                'billing_plan_id' => $plan->id,
                'billing_plan' => $plan->name,
            ]
        );

        return $tenant->refresh();
    }

    /**
     * Start a free trial on a plan for a tenant that has no subscription yet
     * (2026-12-28, used when a super admin creates a tenant from the app).
     */
    public function startTrial(Tenant $tenant, int $billingPlanId, int $days, User $actor): Tenant
    {
        $this->assertSuperAdmin($actor);
        $plan = BillingPlan::findOrFail($billingPlanId);
        $endsAt = now()->addDays(max(1, $days))->endOfDay();

        TenantBillingSubscription::create([
            'tenant_id' => $tenant->id,
            'billing_plan_id' => $plan->id,
            'status' => 'trialing',
            'amount' => $plan->chargeFor($tenant)['amount'],
            'currency' => $plan->chargeFor($tenant)['currency'],
            'trial_ends_at' => $endsAt,
            'current_period_starts_at' => now(),
            'current_period_ends_at' => $endsAt,
            'payload' => ['created_by' => $actor->email, 'note' => 'Trial started when the tenant was created.'],
        ]);
        $tenant->forceFill(['trial_ends_at' => $endsAt])->saveQuietly();

        return $tenant->refresh();
    }

    /**
     * Record a renewal the tenant paid outside the app -- cash, a bank
     * transfer straight to the platform's account, etc. (2026-12-28).
     *
     * Writes a successful PlatformBillingPayment (so it shows in platform
     * revenue and payment history like a gateway payment) and a new active
     * subscription row. A tenant still inside a paid period or trial is
     * extended from its current end date, so paying early never loses
     * days; a lapsed tenant starts from today.
     *
     * @param  array{billing_plan_id: int, months: int, amount?: float|null, method: string, reference?: string|null, note?: string|null}  $data
     */
    public function recordOfflinePayment(Tenant $tenant, array $data, User $actor): PlatformBillingPayment
    {
        $this->assertSuperAdmin($actor);
        $plan = BillingPlan::findOrFail($data['billing_plan_id']);
        $months = max(1, (int) $data['months']);
        $charge = $plan->chargeFor($tenant);
        $fullPrice = round($charge['amount'] * $months, 2);

        // A coupon (2026-12-28) is checked exactly like online checkout, so
        // its limits hold either way. Percentage off applies to the whole
        // payment, a fixed amount comes off once, free months are added.
        $coupon = null;
        $discount = ['charge_amount' => $fullPrice, 'discount_amount' => 0.0, 'free_months' => 0];
        if (filled($data['coupon_code'] ?? null)) {
            $coupons = app(CouponService::class);
            $coupon = $coupons->resolveForCheckout((string) $data['coupon_code'], $plan, $tenant);
            if (! $coupons->usableInCurrency($coupon, $charge['currency'])) {
                throw ValidationException::withMessages(['coupon_code' => 'This coupon is for '.strtoupper((string) $coupon->currency).' payments and can\'t be used for a '.$charge['currency'].' payment.']);
            }
            $discount = $coupons->previewDiscount($coupon, $fullPrice);
        }

        $amount = isset($data['amount']) && $data['amount'] !== null
            ? round((float) $data['amount'], 2)
            : (float) $discount['charge_amount'];

        return DB::transaction(function () use ($tenant, $plan, $months, $amount, $data, $actor, $coupon, $discount, $fullPrice, $charge): PlatformBillingPayment {
            $current = $tenant->loadMissing('currentBillingSubscription')->currentBillingSubscription;
            $currentEnd = SubscriptionTimeline::endsAt($current);
            $startsAt = ($currentEnd && $currentEnd->isFuture() && ! SubscriptionTimeline::isLapsed($current))
                ? Carbon::parse($currentEnd)
                : now();
            $endsAt = $startsAt->copy()->addMonths($months + (int) $discount['free_months'])->endOfDay();
            $reference = filled($data['reference'] ?? null) ? $data['reference'] : null;
            $txRef = 'OFF-'.$tenant->id.'-'.now()->format('YmdHis').'-'.Str::upper(Str::random(4));

            $subscription = TenantBillingSubscription::create([
                'tenant_id' => $tenant->id,
                'billing_plan_id' => $plan->id,
                'status' => 'active',
                'amount' => $amount,
                'currency' => $charge['currency'],
                'current_period_starts_at' => $startsAt,
                'current_period_ends_at' => $endsAt,
                'provider' => 'offline',
                'provider_reference' => $reference ?? $txRef,
                'payload' => [
                    'created_by' => $actor->email,
                    'note' => 'Offline payment recorded.',
                    'method' => $data['method'],
                    'months' => $months,
                    'admin_note' => $data['note'] ?? null,
                ],
            ]);

            $payment = PlatformBillingPayment::create([
                'tenant_id' => $tenant->id,
                'billing_plan_id' => $plan->id,
                'tenant_billing_subscription_id' => $subscription->id,
                'provider' => 'offline',
                'tx_ref' => $txRef,
                'provider_reference' => $reference,
                'amount' => $amount,
                'currency' => $charge['currency'],
                'status' => 'successful',
                'paid_at' => now(),
                'coupon_id' => $coupon?->id,
                'coupon_free_months' => (int) $discount['free_months'],
                'payload' => [
                    'method' => $data['method'],
                    'months' => $months,
                    'recorded_by' => $actor->email,
                    'note' => $data['note'] ?? null,
                    'coupon_code' => $coupon?->code,
                    'coupon_discount_amount' => $coupon ? (float) $discount['discount_amount'] : null,
                ],
            ]);

            if ($coupon) {
                app(CouponService::class)->recordRedemption($coupon, $tenant, $subscription, max(0.0, $fullPrice - $amount), (int) $discount['free_months']);
            }

            app(SecurityActivityService::class)->log(
                $actor,
                'tenant_offline_payment_recorded',
                'Offline subscription payment recorded.',
                ['tenant_id' => $tenant->id, 'payment_id' => $payment->id, 'amount' => $amount, 'months' => $months, 'ends_at' => $endsAt->toIso8601String()],
            );

            return $payment;
        });
    }

    public function setSubaccountGateway(Tenant $tenant, ?string $gateway, User $actor): Tenant
    {
        $this->assertSuperAdmin($actor);

        if ($gateway !== null && $gateway !== 'paystack') {
            throw ValidationException::withMessages([
                'subaccount_settlement_gateway' => 'Only Paystack has automated subaccount settlement implemented right now.',
            ]);
        }

        $previousGateway = $tenant->subaccount_settlement_gateway;

        if ($previousGateway === $gateway) {
            return $tenant;
        }

        // A subaccount already created on the OLD gateway is meaningless
        // once the override points somewhere else (or is cleared) -- the
        // next createSubaccount() call starts fresh rather than leaving a
        // stale code lying around that no longer matches this field.
        $tenant->forceFill([
            'subaccount_settlement_gateway' => $gateway,
            'subaccount_code' => null,
            'subaccount_created_at' => null,
        ])->save();

        app(SecurityActivityService::class)->log(
            $actor,
            'tenant_subaccount_gateway_updated',
            'Tenant subaccount settlement gateway updated.',
            [
                'tenant_id' => $tenant->id,
                'tenant' => $tenant->company_name,
                'previous_gateway' => $previousGateway,
                'gateway' => $gateway,
            ]
        );

        return $tenant;
    }

    /**
     * 2026-10-10: calls Paystack's real subaccount-creation endpoint
     * using this tenant's already-verified settlement bank account
     * (WalletIndex's existing "Settlement account" flow) and the
     * tenant's own commission_rate as the platform's percentage_charge.
     * Deliberately a SEPARATE action from setSubaccountGateway() -- the
     * same "save vs. provision" split this codebase already uses
     * elsewhere (e.g. a router's saved settings vs. its own "Provision
     * via API" button) -- so a super admin can pick the gateway without
     * necessarily firing a live API call in the same step, and can retry
     * just the API call if it fails without re-picking the gateway.
     *
     * @throws RequestException
     */
    public function createSubaccount(Tenant $tenant, User $actor): Tenant
    {
        $this->assertSuperAdmin($actor);

        if ($tenant->subaccount_settlement_gateway !== 'paystack') {
            throw ValidationException::withMessages([
                'subaccount_settlement_gateway' => 'Set the subaccount settlement gateway to Paystack before creating a subaccount.',
            ]);
        }

        if (! $tenant->hasVerifiedSettlementAccount()) {
            throw ValidationException::withMessages([
                'subaccount_settlement_gateway' => 'This tenant has no verified settlement bank account yet.',
            ]);
        }

        $credentials = new GatewayCredentials(
            app(PlatformPaymentSettingsService::class)->gatewaySettings('paystack')
        );

        $result = app(PaystackGateway::class)->createSubaccount(
            $credentials,
            $tenant->company_name,
            (string) $tenant->settlement_bank_code,
            (string) $tenant->settlement_account_number,
            (float) $tenant->commission_rate
        );

        if (blank($result['subaccount_code'] ?? null)) {
            Log::warning('Paystack subaccount creation returned no subaccount_code', [
                'tenant_id' => $tenant->id,
                'response' => $result['response'] ?? null,
            ]);

            throw ValidationException::withMessages([
                'subaccount_settlement_gateway' => 'Paystack did not return a subaccount code -- check the platform Paystack credentials and try again.',
            ]);
        }

        $tenant->forceFill([
            'subaccount_code' => $result['subaccount_code'],
            'subaccount_created_at' => now(),
        ])->save();

        app(SecurityActivityService::class)->log(
            $actor,
            'tenant_subaccount_created',
            'Tenant Paystack subaccount created.',
            [
                'tenant_id' => $tenant->id,
                'tenant' => $tenant->company_name,
                'subaccount_code' => $tenant->subaccount_code,
            ]
        );

        return $tenant;
    }

    /**
     * 2026-10-10: the MIRROR IMAGE of createSubaccount() above. That one
     * has the platform as the main gateway account and the tenant as a
     * subaccount on it (wallet mode). This has the TENANT as their own
     * main account (their own stored Paystack credentials, already on
     * file for any non-wallet tenant using Paystack) and the PLATFORM
     * registered as a subaccount ON it instead -- so a tenant on their
     * own gateway can still have the platform automatically collect its
     * commission_rate cut, settling straight to the platform's own bank
     * on Paystack's own schedule, with the rest landing in the tenant's
     * account exactly as it always has.
     *
     * Two things invert relative to createSubaccount() above, both easy
     * to get backwards: (1) the subaccount is created with the TENANT's
     * own secret key, not the platform's; (2) Paystack's percentage_charge
     * is defined as "the percentage the MAIN account receives" -- since
     * the tenant is the main account here, that's `100 - commission_rate`
     * (the tenant's own share), not commission_rate directly. The
     * platform (the subaccount) automatically gets the remainder.
     *
     * @throws RequestException
     */
    public function createCommissionSubaccount(Tenant $tenant, User $actor): Tenant
    {
        $this->assertSuperAdmin($actor);

        if ($tenant->billing_model !== 'commission' || (float) $tenant->commission_rate <= 0) {
            throw ValidationException::withMessages([
                'commission_subaccount_gateway' => 'Set this tenant to commission billing with a commission rate above zero first.',
            ]);
        }

        $tenantSecretKey = (string) ($tenant->paymentGatewaySettings()['paystack']['secret_key'] ?? '');

        if (blank($tenantSecretKey)) {
            throw ValidationException::withMessages([
                'commission_subaccount_gateway' => 'This tenant has no saved Paystack secret key yet.',
            ]);
        }

        $platformSettings = app(PlatformPaymentSettingsService::class);

        if (! $platformSettings->hasVerifiedSettlementAccount()) {
            throw ValidationException::withMessages([
                'commission_subaccount_gateway' => "Set and verify the platform's own settlement account first.",
            ]);
        }

        $platformAccount = $platformSettings->settlementAccount();

        $result = app(PaystackGateway::class)->createSubaccount(
            new GatewayCredentials(['secret_key' => $tenantSecretKey]),
            (string) config('app.name'),
            (string) $platformAccount['bank_code'],
            (string) $platformAccount['account_number'],
            round(100 - (float) $tenant->commission_rate, 2)
        );

        if (blank($result['subaccount_code'] ?? null)) {
            Log::warning('Paystack commission-subaccount creation returned no subaccount_code', [
                'tenant_id' => $tenant->id,
                'response' => $result['response'] ?? null,
            ]);

            throw ValidationException::withMessages([
                'commission_subaccount_gateway' => 'Paystack did not return a subaccount code -- check this tenant\'s Paystack secret key and try again.',
            ]);
        }

        $tenant->forceFill([
            'commission_subaccount_gateway' => 'paystack',
            'commission_subaccount_code' => $result['subaccount_code'],
            'commission_subaccount_created_at' => now(),
        ])->save();

        app(SecurityActivityService::class)->log(
            $actor,
            'tenant_commission_subaccount_created',
            'Platform registered as a Paystack subaccount on tenant\'s own account.',
            [
                'tenant_id' => $tenant->id,
                'tenant' => $tenant->company_name,
                'subaccount_code' => $tenant->commission_subaccount_code,
                'commission_rate' => (float) $tenant->commission_rate,
            ]
        );

        return $tenant;
    }

    /**
     * 2026-11-12: the mirror image of createCommissionSubaccount() above,
     * one layer deeper -- that one collects the platform's cut of a
     * tenant's OWN hotspot customers; this collects it from what a Client
     * pays THIS tenant instead. Same two inversions apply: the subaccount
     * is created with the TENANT's own secret key (never the platform's),
     * and percentage_charge is `100 - client_commission_rate` (the
     * tenant's own share, since Paystack's percentage_charge is always
     * "what the MAIN account keeps," and the tenant is the main account
     * here too). Stored in its own, distinctly-named column pair -- a
     * tenant can run both pilots at once, at two different rates, needing
     * two independent Paystack subaccounts on the same tenant account.
     *
     * @throws RequestException
     */
    public function createClientCommissionSubaccount(Tenant $tenant, User $actor): Tenant
    {
        $this->assertSuperAdmin($actor);

        if (! $tenant->client_reselling_enabled || (float) $tenant->client_commission_rate <= 0) {
            throw ValidationException::withMessages([
                'client_commission_subaccount_gateway' => 'Enable client reselling for this tenant with a commission rate above zero first.',
            ]);
        }

        $tenantSecretKey = (string) ($tenant->paymentGatewaySettings()['paystack']['secret_key'] ?? '');

        if (blank($tenantSecretKey)) {
            throw ValidationException::withMessages([
                'client_commission_subaccount_gateway' => 'This tenant has no saved Paystack secret key yet.',
            ]);
        }

        $platformSettings = app(PlatformPaymentSettingsService::class);

        if (! $platformSettings->hasVerifiedSettlementAccount()) {
            throw ValidationException::withMessages([
                'client_commission_subaccount_gateway' => "Set and verify the platform's own settlement account first.",
            ]);
        }

        $platformAccount = $platformSettings->settlementAccount();

        $result = app(PaystackGateway::class)->createSubaccount(
            new GatewayCredentials(['secret_key' => $tenantSecretKey]),
            (string) config('app.name'),
            (string) $platformAccount['bank_code'],
            (string) $platformAccount['account_number'],
            round(100 - (float) $tenant->client_commission_rate, 2)
        );

        if (blank($result['subaccount_code'] ?? null)) {
            Log::warning('Paystack client-commission-subaccount creation returned no subaccount_code', [
                'tenant_id' => $tenant->id,
                'response' => $result['response'] ?? null,
            ]);

            throw ValidationException::withMessages([
                'client_commission_subaccount_gateway' => 'Paystack did not return a subaccount code -- check this tenant\'s Paystack secret key and try again.',
            ]);
        }

        $tenant->forceFill([
            'client_commission_subaccount_gateway' => 'paystack',
            'client_commission_subaccount_code' => $result['subaccount_code'],
            'client_commission_subaccount_created_at' => now(),
        ])->save();

        app(SecurityActivityService::class)->log(
            $actor,
            'tenant_client_commission_subaccount_created',
            'Platform registered as a Paystack subaccount on tenant\'s own account for Client payments.',
            [
                'tenant_id' => $tenant->id,
                'tenant' => $tenant->company_name,
                'subaccount_code' => $tenant->client_commission_subaccount_code,
                'client_commission_rate' => (float) $tenant->client_commission_rate,
            ]
        );

        return $tenant;
    }

    public function delete(Tenant $tenant, User $actor): void
    {
        $this->assertSuperAdmin($actor);

        $tenant->delete();
    }

    public function sendOwnerResetLink(Tenant $tenant, User $actor): string
    {
        $this->assertSuperAdmin($actor);

        $tenantAdmin = $this->ownerUserFor($tenant)
            ?? User::create([
                'tenant_id' => $tenant->id,
                'name' => $tenant->company_name.' Admin',
                'email' => $tenant->owner_email,
                'role' => 'tenant_admin',
                'is_active' => $tenant->is_active,
                'must_change_password' => true,
                'password' => Str::random(32),
            ]);

        if (! $tenantAdmin->is_active || ! $tenant->is_active) {
            throw ValidationException::withMessages([
                'owner_email' => 'The tenant owner login is inactive. Activate the tenant before sending a reset link.',
            ]);
        }

        // Confirmed live 2026-12-12: an SMTP auth failure makes
        // Password::sendResetLink() throw a genuine TransportException
        // rather than returning a status string -- uncaught, this
        // crashed the whole Livewire request with a raw 500. Converted to
        // the same ValidationException shape every other failure in this
        // method already throws, so TenantsIndex::sendResetLink()'s
        // existing catch (ValidationException $exception) block handles
        // it with no further changes there.
        try {
            $status = Password::sendResetLink(['email' => $tenantAdmin->email]);
        } catch (TransportExceptionInterface $exception) {
            Log::error('Tenant owner reset link could not be sent (mail transport failure).', [
                'tenant_id' => $tenant->id,
                'owner_email' => $tenantAdmin->email,
                'exception' => $exception->getMessage(),
            ]);

            throw ValidationException::withMessages([
                'owner_email' => 'Could not send the reset email right now -- please try again shortly.',
            ]);
        }

        if ($status !== Password::RESET_LINK_SENT) {
            throw ValidationException::withMessages([
                'owner_email' => __($status),
            ]);
        }

        return 'Password reset link sent to '.$tenantAdmin->email.'.';
    }

    public function ownerUserFor(Tenant $tenant): ?User
    {
        return User::query()
            ->where('tenant_id', $tenant->id)
            ->where('role', 'tenant_admin')
            ->where('email', $tenant->owner_email)
            ->first();
    }

    public function normalize(array $data): array
    {
        $data['slug'] = filled($data['slug'] ?? null) ? Str::slug($data['slug']) : null;
        $data['billing_model'] = $data['billing_model'] ?? 'subscription';
        $data['commission_rate'] = ($data['billing_model'] ?? 'subscription') === 'commission'
            ? round((float) ($data['commission_rate'] ?? 0), 2)
            : 0;
        $data['client_commission_rate'] = round((float) ($data['client_commission_rate'] ?? 0), 2);
        $data['default_client_trial_days'] = (int) ($data['default_client_trial_days'] ?? 14);
        $data['auto_void_unused_vouchers_every_cycle'] = (bool) ($data['auto_void_unused_vouchers_every_cycle'] ?? false);
        $data['is_active'] = (bool) ($data['is_active'] ?? false);
        $data['require_two_factor'] = (bool) ($data['require_two_factor'] ?? false);
        // Defaults true (not false, unlike every other boolean here) --
        // this is an opt-OUT toggle, matching the column's own default,
        // so a caller that never mentions it (an older, unrelated save
        // path) never silently switches a tenant's online payments off.
        $data['online_payments_enabled'] = (bool) ($data['online_payments_enabled'] ?? true);
        $data['public_site_enabled'] = (bool) ($data['public_site_enabled'] ?? false);
        $data['brand_color'] = $data['brand_color'] ?? '#0f766e';

        foreach (['public_site_tagline', 'public_site_about', 'contact_phone', 'contact_email', 'contact_address', 'trial_ends_at'] as $field) {
            $data[$field] = filled($data[$field] ?? null) ? $data[$field] : null;
        }

        return $data;
    }

    public function assertSuperAdmin(User $user): void
    {
        abort_unless($user->isSuperAdmin(), 403);
    }
}
