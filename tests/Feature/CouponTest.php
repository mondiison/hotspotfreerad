<?php

namespace Tests\Feature;

use App\Livewire\Admin\CouponsManager;
use App\Models\BillingPlan;
use App\Models\Coupon;
use App\Models\CouponRedemption;
use App\Models\PlatformBillingPayment;
use App\Models\PlatformSetting;
use App\Models\Tenant;
use App\Models\TenantBillingSubscription;
use App\Models\User;
use App\Services\CouponService;
use App\Services\PlatformBillingConfirmationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

/**
 * 2026-12-11, direct request: "build coupon module and connect it to the
 * billing system" -- scoped (via direct question) to platform billing
 * only. See CouponService's own docblock for the full mechanism this
 * exercises: admin CRUD, checkout-time validation/discounting, and
 * redemption recorded only once a payment is actually confirmed.
 */
class CouponTest extends TestCase
{
    use RefreshDatabase;

    public function test_super_admin_can_create_a_percentage_coupon_restricted_to_one_plan(): void
    {
        $superAdmin = User::factory()->create(['role' => 'super_admin', 'tenant_id' => null, 'is_active' => true]);
        $plan = BillingPlan::where('slug', 'growth')->firstOrFail();

        Livewire::actingAs($superAdmin)
            ->test(CouponsManager::class)
            ->call('create')
            ->set('code', 'welcome20')
            ->set('discount_type', 'percentage')
            ->set('discount_value', '20')
            ->set('billing_plan_ids', [$plan->id])
            ->call('save')
            ->assertHasNoErrors()
            ->assertSee('Coupon created.');

        $coupon = Coupon::where('code', 'WELCOME20')->firstOrFail();
        $this->assertSame('percentage', $coupon->discount_type);
        $this->assertSame('20.00', (string) $coupon->discount_value);
        $this->assertTrue($coupon->is_active);
        $this->assertSame([$plan->id], $coupon->billingPlans()->pluck('billing_plans.id')->all());
    }

    public function test_super_admin_can_create_a_free_period_coupon_valid_for_every_plan(): void
    {
        $superAdmin = User::factory()->create(['role' => 'super_admin', 'tenant_id' => null, 'is_active' => true]);

        Livewire::actingAs($superAdmin)
            ->test(CouponsManager::class)
            ->call('create')
            ->set('code', 'twofree')
            ->set('discount_type', 'free_period')
            ->set('discount_value', '2')
            ->call('save')
            ->assertHasNoErrors();

        $coupon = Coupon::where('code', 'TWOFREE')->firstOrFail();
        $this->assertSame('free_period', $coupon->discount_type);
        $this->assertTrue($coupon->appliesToEveryPlan());
    }

    public function test_a_percentage_coupon_cannot_exceed_100(): void
    {
        $superAdmin = User::factory()->create(['role' => 'super_admin', 'tenant_id' => null, 'is_active' => true]);

        Livewire::actingAs($superAdmin)
            ->test(CouponsManager::class)
            ->call('create')
            ->set('code', 'toobig')
            ->set('discount_type', 'percentage')
            ->set('discount_value', '150')
            ->call('save')
            ->assertHasErrors('discount_value');

        $this->assertDatabaseMissing('coupons', ['code' => 'TOOBIG']);
    }

    public function test_tenant_admin_cannot_manage_coupons(): void
    {
        $tenant = Tenant::create(['company_name' => 'Not Yours', 'owner_email' => 'notyours@example.com']);
        $tenantAdmin = User::factory()->create(['tenant_id' => $tenant->id, 'role' => 'tenant_admin', 'is_active' => true]);

        $this->expectException(HttpException::class);

        app(CouponService::class)->create([
            'code' => 'SNEAKY',
            'discount_type' => 'percentage',
            'discount_value' => 10,
            'billing_plan_ids' => [],
        ], $tenantAdmin);
    }

    public function test_deleting_a_redeemed_coupon_is_blocked(): void
    {
        $superAdmin = User::factory()->create(['role' => 'super_admin', 'tenant_id' => null, 'is_active' => true]);
        $tenant = Tenant::create(['company_name' => 'Redeemer', 'owner_email' => 'redeemer@example.com']);
        $coupon = Coupon::create(['code' => 'USEDCODE', 'discount_type' => 'percentage', 'discount_value' => 10, 'is_active' => true]);
        CouponRedemption::create(['coupon_id' => $coupon->id, 'tenant_id' => $tenant->id, 'discount_amount' => 500]);

        Livewire::actingAs($superAdmin)
            ->test(CouponsManager::class)
            ->call('confirmDelete', $coupon->id)
            ->call('delete')
            ->assertSee('deactivate it instead');

        $this->assertDatabaseHas('coupons', ['id' => $coupon->id]);
    }

    public function test_a_percentage_coupon_reduces_the_amount_sent_to_the_gateway(): void
    {
        $this->configurePlatformPaystack();
        Http::fake(['api.paystack.co/transaction/initialize' => fn ($request) => Http::response([
            'status' => true,
            'data' => ['reference' => $request['reference'], 'authorization_url' => 'https://checkout.paystack.com/x'],
        ])]);
        $plan = BillingPlan::where('slug', 'growth')->firstOrFail();
        $coupon = Coupon::create(['code' => 'SAVE20', 'discount_type' => 'percentage', 'discount_value' => 20, 'is_active' => true]);
        [$tenant, $user] = $this->tenantAndAdmin();

        $this->actingAs($user)
            ->post(route('admin.billing.payments.checkout'), [
                'billing_plan_id' => $plan->id,
                'coupon_code' => 'save20',
            ])
            ->assertRedirect('https://checkout.paystack.com/x');

        $payment = PlatformBillingPayment::where('tenant_id', $tenant->id)->firstOrFail();
        $this->assertSame($coupon->id, $payment->coupon_id);
        $this->assertEquals(round($plan->monthly_price * 0.8, 2), (float) $payment->amount);
    }

    public function test_a_fixed_coupon_is_clamped_to_zero_rather_than_going_negative(): void
    {
        $this->configurePlatformPaystack();
        Http::fake(['api.paystack.co/transaction/initialize' => fn () => Http::response(['status' => true, 'data' => ['authorization_url' => 'https://checkout.paystack.com/x']])]);
        $plan = BillingPlan::where('slug', 'starter')->firstOrFail();
        Coupon::create(['code' => 'HUGEFIXED', 'discount_type' => 'fixed', 'discount_value' => 999999, 'currency' => 'NGN', 'is_active' => true]);
        [, $user] = $this->tenantAndAdmin();

        $this->actingAs($user)->post(route('admin.billing.payments.checkout'), [
            'billing_plan_id' => $plan->id,
            'coupon_code' => 'HUGEFIXED',
        ]);

        $payment = PlatformBillingPayment::firstOrFail();
        $this->assertEquals(0.0, (float) $payment->amount);
    }

    public function test_an_unknown_coupon_code_is_rejected_and_no_payment_is_created(): void
    {
        $plan = BillingPlan::where('slug', 'growth')->firstOrFail();
        [, $user] = $this->tenantAndAdmin();

        $this->actingAs($user)
            ->post(route('admin.billing.payments.checkout'), [
                'billing_plan_id' => $plan->id,
                'coupon_code' => 'NOPE',
            ])
            ->assertSessionHasErrors('coupon_code');

        $this->assertDatabaseMissing('platform_billing_payments', ['billing_plan_id' => $plan->id]);
    }

    public function test_a_coupon_restricted_to_another_plan_is_rejected(): void
    {
        $plan = BillingPlan::where('slug', 'growth')->firstOrFail();
        $otherPlan = BillingPlan::where('slug', 'scale')->firstOrFail();
        $coupon = Coupon::create(['code' => 'SCALEONLY', 'discount_type' => 'percentage', 'discount_value' => 10, 'is_active' => true]);
        $coupon->billingPlans()->sync([$otherPlan->id]);
        [, $user] = $this->tenantAndAdmin();

        $this->actingAs($user)
            ->post(route('admin.billing.payments.checkout'), [
                'billing_plan_id' => $plan->id,
                'coupon_code' => 'SCALEONLY',
            ])
            ->assertSessionHasErrors(['coupon_code' => 'This coupon is not valid for the selected plan.']);
    }

    public function test_a_coupon_already_redeemed_by_this_tenant_cannot_be_reused(): void
    {
        $plan = BillingPlan::where('slug', 'growth')->firstOrFail();
        $coupon = Coupon::create(['code' => 'ONCEONLY', 'discount_type' => 'percentage', 'discount_value' => 10, 'is_active' => true]);
        [$tenant, $user] = $this->tenantAndAdmin();
        CouponRedemption::create(['coupon_id' => $coupon->id, 'tenant_id' => $tenant->id, 'discount_amount' => 100]);

        $this->actingAs($user)
            ->post(route('admin.billing.payments.checkout'), [
                'billing_plan_id' => $plan->id,
                'coupon_code' => 'ONCEONLY',
            ])
            ->assertSessionHasErrors(['coupon_code' => 'This coupon has already been used on this account.']);
    }

    public function test_a_coupon_at_its_max_redemptions_is_rejected_for_a_different_tenant(): void
    {
        $plan = BillingPlan::where('slug', 'growth')->firstOrFail();
        $coupon = Coupon::create(['code' => 'MAXEDOUT', 'discount_type' => 'percentage', 'discount_value' => 10, 'max_uses' => 1, 'is_active' => true]);
        $otherTenant = Tenant::create(['company_name' => 'Already Used It', 'owner_email' => 'already@example.com']);
        CouponRedemption::create(['coupon_id' => $coupon->id, 'tenant_id' => $otherTenant->id, 'discount_amount' => 100]);
        [, $user] = $this->tenantAndAdmin();

        $this->actingAs($user)
            ->post(route('admin.billing.payments.checkout'), [
                'billing_plan_id' => $plan->id,
                'coupon_code' => 'MAXEDOUT',
            ])
            ->assertSessionHasErrors(['coupon_code' => 'This coupon has already reached its redemption limit.']);
    }

    public function test_an_expired_coupon_is_rejected(): void
    {
        $plan = BillingPlan::where('slug', 'growth')->firstOrFail();
        Coupon::create(['code' => 'EXPIRED', 'discount_type' => 'percentage', 'discount_value' => 10, 'expires_at' => now()->subDay(), 'is_active' => true]);
        [, $user] = $this->tenantAndAdmin();

        $this->actingAs($user)
            ->post(route('admin.billing.payments.checkout'), [
                'billing_plan_id' => $plan->id,
                'coupon_code' => 'EXPIRED',
            ])
            ->assertSessionHasErrors(['coupon_code' => 'This coupon has expired.']);
    }

    public function test_a_disabled_coupon_is_rejected(): void
    {
        $plan = BillingPlan::where('slug', 'growth')->firstOrFail();
        Coupon::create(['code' => 'DISABLEDCODE', 'discount_type' => 'percentage', 'discount_value' => 10, 'is_active' => false]);
        [, $user] = $this->tenantAndAdmin();

        $this->actingAs($user)
            ->post(route('admin.billing.payments.checkout'), [
                'billing_plan_id' => $plan->id,
                'coupon_code' => 'DISABLEDCODE',
            ])
            ->assertSessionHasErrors(['coupon_code' => 'This coupon is no longer active.']);
    }

    /**
     * A 100%-off coupon needs no gateway at all -- confirmed here by
     * faking Http with zero stubs and asserting nothing was sent, not
     * just by checking the resulting status.
     */
    public function test_a_full_percentage_coupon_skips_the_gateway_and_activates_immediately(): void
    {
        Http::fake();
        $plan = BillingPlan::where('slug', 'starter')->firstOrFail();
        $coupon = Coupon::create(['code' => 'FREEONME', 'discount_type' => 'percentage', 'discount_value' => 100, 'is_active' => true]);
        [$tenant, $user] = $this->tenantAndAdmin();

        $this->actingAs($user)
            ->post(route('admin.billing.payments.checkout'), [
                'billing_plan_id' => $plan->id,
                'coupon_code' => 'FREEONME',
            ])
            ->assertRedirect(route('admin.billing.index'));

        Http::assertNothingSent();

        $payment = PlatformBillingPayment::where('tenant_id', $tenant->id)->firstOrFail();
        $this->assertSame('successful', $payment->status);
        $this->assertEquals(0.0, (float) $payment->amount);
        $this->assertNotNull($payment->tenant_billing_subscription_id);

        $subscription = TenantBillingSubscription::findOrFail($payment->tenant_billing_subscription_id);
        $this->assertSame('active', $subscription->status);

        $this->assertDatabaseHas('coupon_redemptions', [
            'coupon_id' => $coupon->id,
            'tenant_id' => $tenant->id,
        ]);
    }

    /**
     * A free_period coupon never reduces the charge -- it extends the
     * resulting subscription's period instead, applied directly against
     * PlatformBillingConfirmationService::activateSubscription() (the
     * exact unit this feature changed), bypassing the gateway entirely
     * since that part is already covered by PlatformBillingTest's own
     * per-gateway callback tests.
     */
    public function test_a_free_period_coupon_extends_the_subscriptions_period_once_confirmed(): void
    {
        $plan = BillingPlan::where('slug', 'growth')->firstOrFail();
        $coupon = Coupon::create(['code' => 'TWOMONTHS', 'discount_type' => 'free_period', 'discount_value' => 2, 'is_active' => true]);
        [$tenant] = $this->tenantAndAdmin();
        $payment = PlatformBillingPayment::create([
            'tenant_id' => $tenant->id,
            'billing_plan_id' => $plan->id,
            'coupon_id' => $coupon->id,
            'coupon_free_months' => 2,
            'provider' => 'paystack',
            'tx_ref' => 'PBF-FREEPERIOD-TEST',
            'amount' => $plan->monthly_price,
            'currency' => $plan->currency,
            'status' => 'pending',
        ]);

        app(PlatformBillingConfirmationService::class)->activateSubscription($payment, []);

        $subscription = TenantBillingSubscription::where('tenant_id', $tenant->id)->firstOrFail();
        $this->assertTrue($subscription->current_period_ends_at->isAfter(now()->addMonths(2)->subMinute()));
        $this->assertTrue($subscription->current_period_ends_at->isBefore(now()->addMonths(3)->addMinute()));

        $redemption = CouponRedemption::where('coupon_id', $coupon->id)->firstOrFail();
        $this->assertSame(2, $redemption->free_months_granted);
        $this->assertEquals(0.0, (float) $redemption->discount_amount);
    }

    public function test_redemption_is_not_recorded_until_the_payment_is_actually_confirmed(): void
    {
        $this->configurePlatformPaystack();
        Http::fake(['api.paystack.co/transaction/initialize' => fn () => Http::response(['status' => true, 'data' => ['authorization_url' => 'https://checkout.paystack.com/x']])]);
        $plan = BillingPlan::where('slug', 'growth')->firstOrFail();
        $coupon = Coupon::create(['code' => 'PENDINGONLY', 'discount_type' => 'percentage', 'discount_value' => 10, 'is_active' => true]);
        [, $user] = $this->tenantAndAdmin();

        $this->actingAs($user)->post(route('admin.billing.payments.checkout'), [
            'billing_plan_id' => $plan->id,
            'coupon_code' => 'PENDINGONLY',
        ]);

        $this->assertDatabaseHas('platform_billing_payments', ['status' => 'pending', 'coupon_id' => $coupon->id]);
        $this->assertDatabaseMissing('coupon_redemptions', ['coupon_id' => $coupon->id]);
    }

    /**
     * @return array{0: Tenant, 1: User}
     */
    private function tenantAndAdmin(): array
    {
        $tenant = Tenant::create(['company_name' => 'Coupon Tenant '.fake()->unique()->numberBetween(1, 1000000), 'owner_email' => fake()->unique()->safeEmail()]);
        $user = User::factory()->create(['tenant_id' => $tenant->id, 'role' => 'tenant_admin', 'is_active' => true]);

        return [$tenant, $user];
    }

    private function configurePlatformPaystack(): void
    {
        PlatformSetting::query()->updateOrCreate(
            ['key' => 'payments.platform.general'],
            ['value' => ['active_gateway' => 'paystack']]
        );

        PlatformSetting::query()->updateOrCreate(
            ['key' => 'payments.platform.gateway.paystack'],
            ['value' => [
                'public_key' => Crypt::encryptString('pk_test_platform'),
                'secret_key' => Crypt::encryptString('sk_test_platform'),
                'environment' => Crypt::encryptString('test'),
            ]]
        );

        Cache::flush();
    }
}
