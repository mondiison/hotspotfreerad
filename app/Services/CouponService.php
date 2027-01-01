<?php

namespace App\Services;

use App\Models\BillingPlan;
use App\Models\Coupon;
use App\Models\CouponRedemption;
use App\Models\Tenant;
use App\Models\TenantBillingSubscription;
use App\Models\User;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * 2026-12-11, direct request: "build coupon module and connect it to the
 * billing system" -- scoped (via direct question) to platform billing
 * only (tenant pays HotspotFreeRAD), not the customer-facing hotspot
 * checkout or the Client-tier billing, both of which have their own
 * separate discount/pricing concepts already.
 *
 * Builds on a `coupons` table + bare `Coupon` model that already existed
 * (2026-06-27, confirmed zero references anywhere -- original skeleton
 * scaffolding, never wired to anything) rather than a fresh table.
 *
 * Checkout flow (BillingController::checkout()): resolveForCheckout()
 * validates a submitted code (exists, active, not expired, not
 * globally maxed, not already used by this tenant, valid for the
 * chosen plan); previewDiscount() turns the coupon into either a
 * reduced charge amount (percentage/fixed) or a free-months count
 * (free_period) with the charge amount unchanged. The reduced amount is
 * what actually gets sent to the gateway as PlatformBillingPayment::amount
 * -- recordRedemption() is deliberately called later, from
 * PlatformBillingConfirmationService::activateSubscription() once the
 * payment is CONFIRMED successful, never at checkout time, so an
 * abandoned/failed checkout never consumes a redemption slot.
 */
class CouponService
{
    public const TYPES = ['percentage', 'fixed', 'free_period'];

    public function rules(?Coupon $coupon = null): array
    {
        return [
            'code' => [
                'required', 'string', 'max:50', 'alpha_dash:ascii',
                Rule::unique('coupons', 'code')->ignore($coupon?->id),
            ],
            'discount_type' => ['required', Rule::in(self::TYPES)],
            'discount_value' => ['required', 'numeric', 'min:0.01'],
            'currency' => ['nullable', 'string', 'size:3'],
            'max_uses' => ['nullable', 'integer', 'min:1'],
            'expires_at' => ['nullable', 'date'],
            'is_active' => ['nullable', 'boolean'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'billing_plan_ids' => ['nullable', 'array'],
            'billing_plan_ids.*' => ['integer', 'exists:billing_plans,id'],
        ];
    }

    public function create(array $data, User $user): Coupon
    {
        $this->assertSuperAdmin($user);

        $normalized = $this->normalize($data);
        $planIds = $normalized['billing_plan_ids'];
        unset($normalized['billing_plan_ids']);

        $coupon = Coupon::create($normalized);
        $coupon->billingPlans()->sync($planIds);

        return $coupon;
    }

    public function update(Coupon $coupon, array $data, User $user): Coupon
    {
        $this->assertSuperAdmin($user);

        $normalized = $this->normalize($data);
        $planIds = $normalized['billing_plan_ids'];
        unset($normalized['billing_plan_ids']);

        $coupon->update($normalized);
        $coupon->billingPlans()->sync($planIds);

        return $coupon;
    }

    public function delete(Coupon $coupon, User $user): void
    {
        $this->assertSuperAdmin($user);

        if ($coupon->redemptions()->exists()) {
            throw ValidationException::withMessages([
                'coupon' => 'This coupon has already been redeemed -- deactivate it instead of deleting it, to keep the redemption history intact.',
            ]);
        }

        $coupon->delete();
    }

    private function normalize(array $data): array
    {
        $type = $data['discount_type'];
        $value = (float) $data['discount_value'];

        if ($type === 'percentage' && $value > 100) {
            throw ValidationException::withMessages([
                'discount_value' => 'A percentage discount cannot exceed 100.',
            ]);
        }

        if ($type === 'free_period' && $value != (int) $value) {
            throw ValidationException::withMessages([
                'discount_value' => 'A free-period coupon\'s value must be a whole number of months.',
            ]);
        }

        return [
            'code' => Str::upper(trim($data['code'])),
            'discount_type' => $type,
            'discount_value' => $value,
            // Currency only means anything for a `fixed` coupon -- stored
            // as null for the other two types so a mismatched currency
            // can never silently apply to the wrong plan's charge.
            'currency' => $type === 'fixed' ? Str::upper($data['currency'] ?? 'NGN') : null,
            'max_uses' => filled($data['max_uses'] ?? null) ? (int) $data['max_uses'] : null,
            'expires_at' => $data['expires_at'] ?? null,
            'is_active' => (bool) ($data['is_active'] ?? false),
            'notes' => filled($data['notes'] ?? null) ? (string) $data['notes'] : null,
            'billing_plan_ids' => collect($data['billing_plan_ids'] ?? [])
                ->map(fn ($id) => (int) $id)
                ->all(),
        ];
    }

    /**
     * The real validation gate a submitted code has to pass before a
     * checkout can use it -- every failure throws under the same
     * `coupon_code` key the tenant-facing checkout form's error slot
     * already expects.
     */
    public function resolveForCheckout(string $code, BillingPlan $plan, Tenant $tenant): Coupon
    {
        $coupon = Coupon::where('code', Str::upper(trim($code)))->first();

        if (! $coupon) {
            throw ValidationException::withMessages([
                'coupon_code' => 'This coupon code was not found.',
            ]);
        }

        if (! $coupon->is_active) {
            throw ValidationException::withMessages([
                'coupon_code' => 'This coupon is no longer active.',
            ]);
        }

        if ($coupon->expires_at && $coupon->expires_at->isPast()) {
            throw ValidationException::withMessages([
                'coupon_code' => 'This coupon has expired.',
            ]);
        }

        if ($coupon->max_uses !== null && $coupon->redemptions()->count() >= $coupon->max_uses) {
            throw ValidationException::withMessages([
                'coupon_code' => 'This coupon has already reached its redemption limit.',
            ]);
        }

        if ($coupon->redemptions()->where('tenant_id', $tenant->id)->exists()) {
            throw ValidationException::withMessages([
                'coupon_code' => 'This coupon has already been used on this account.',
            ]);
        }

        if (! $coupon->appliesToEveryPlan() && ! $coupon->billingPlans()->where('billing_plans.id', $plan->id)->exists()) {
            throw ValidationException::withMessages([
                'coupon_code' => 'This coupon is not valid for the selected plan.',
            ]);
        }

        return $coupon;
    }

    /**
     * A fixed-amount coupon is an amount of money in one currency, so it
     * can only come off a payment in that currency (regional pricing,
     * 2027-01-01). Percentage and free-month coupons work in any currency.
     * A fixed coupon saved without a currency is treated as NGN, the only
     * currency plans were priced in before regional pricing.
     */
    public function usableInCurrency(Coupon $coupon, string $currency): bool
    {
        if ($coupon->discount_type !== 'fixed') {
            return true;
        }

        return strtoupper((string) ($coupon->currency ?: 'NGN')) === strtoupper($currency);
    }

    /**
     * @return array{charge_amount: float, discount_amount: float, free_months: int}
     */
    public function previewDiscount(Coupon $coupon, float $planAmount): array
    {
        return match ($coupon->discount_type) {
            'percentage' => [
                'charge_amount' => round($planAmount * (1 - (min(100.0, (float) $coupon->discount_value) / 100)), 2),
                'discount_amount' => round($planAmount * (min(100.0, (float) $coupon->discount_value) / 100), 2),
                'free_months' => 0,
            ],
            'fixed' => [
                'charge_amount' => max(0.0, round($planAmount - (float) $coupon->discount_value, 2)),
                'discount_amount' => min($planAmount, (float) $coupon->discount_value),
                'free_months' => 0,
            ],
            'free_period' => [
                'charge_amount' => $planAmount,
                'discount_amount' => 0.0,
                'free_months' => (int) $coupon->discount_value,
            ],
            default => [
                'charge_amount' => $planAmount,
                'discount_amount' => 0.0,
                'free_months' => 0,
            ],
        };
    }

    /**
     * Called only once a payment is confirmed successful -- see this
     * class's own docblock for why redemption is never recorded at
     * checkout time.
     */
    public function recordRedemption(
        Coupon $coupon,
        Tenant $tenant,
        ?TenantBillingSubscription $subscription,
        float $discountAmount,
        int $freeMonths,
    ): CouponRedemption {
        $redemption = CouponRedemption::create([
            'coupon_id' => $coupon->id,
            'tenant_id' => $tenant->id,
            'tenant_billing_subscription_id' => $subscription?->id,
            'discount_amount' => $discountAmount,
            'free_months_granted' => $freeMonths,
            'payload' => [
                'code' => $coupon->code,
                'discount_type' => $coupon->discount_type,
                'discount_value' => (string) $coupon->discount_value,
            ],
        ]);

        // A maintained display cache, never the real enforcement -- every
        // redemption-limit check above queries redemptions() directly,
        // so this can never silently drift into an incorrect block/allow.
        $coupon->increment('used_count');

        return $redemption;
    }

    public function assertSuperAdmin(User $user): void
    {
        abort_unless($user->isSuperAdmin(), 403);
    }
}
