<?php

namespace Tests\Feature;

use App\Livewire\Admin\CouponsManager;
use App\Models\BillingPlan;
use App\Models\Coupon;
use App\Models\PlatformBillingPayment;
use App\Models\Tenant;
use App\Models\TenantBillingSubscription;
use App\Models\User;
use App\Notifications\EventNotification;
use App\Services\BillingReminderService;
use App\Services\RenewalCouponService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use Tests\TestCase;

/** Renewal coupons: one for all tenants, or one per tenant (2026-12-28). */
class RenewalCouponTest extends TestCase
{
    use RefreshDatabase;

    private function fixture(): array
    {
        $tenant = Tenant::create(['company_name' => 'Renew ISP', 'owner_email' => 'renew@example.com', 'is_active' => true]);
        $plan = BillingPlan::create(['name' => 'Starter', 'slug' => 'starter-renew', 'monthly_price' => 10000, 'currency' => 'NGN', 'is_active' => true]);
        $sub = TenantBillingSubscription::create(['tenant_id' => $tenant->id, 'billing_plan_id' => $plan->id, 'status' => 'active', 'amount' => 10000, 'currency' => 'NGN', 'current_period_ends_at' => now()->addDays(3)->endOfDay()]);
        $owner = User::factory()->create(['tenant_id' => $tenant->id, 'role' => 'tenant_admin', 'is_active' => true, 'notify_by_email' => true, 'new_ui' => true]);
        $super = User::factory()->create(['role' => 'super_admin', 'is_active' => true]);

        return [$tenant, $plan, $sub, $owner, $super];
    }

    private function coupon(string $code, string $type = 'percentage', float $value = 20): Coupon
    {
        return Coupon::create(['code' => $code, 'discount_type' => $type, 'discount_value' => $value, 'currency' => 'NGN', 'is_active' => true]);
    }

    public function test_the_coupon_for_all_tenants_goes_in_the_reminder_and_is_emailed(): void
    {
        Notification::fake();
        [, , , $owner, $super] = $this->fixture();
        $coupon = $this->coupon('RENEW20');
        app(RenewalCouponService::class)->setGlobal($coupon->id, $super);

        app(BillingReminderService::class)->run();

        Notification::assertSentTo($owner, EventNotification::class, function (EventNotification $n) use ($owner): bool {
            return str_contains($n->bodyText(), 'Use code RENEW20 for 20% off')
                && str_contains((string) $n->url, 'coupon=RENEW20')
                && in_array('mail', $n->via($owner), true);
        });
    }

    public function test_a_tenants_own_coupon_wins_and_a_used_coupon_is_not_offered(): void
    {
        [$tenant, , , , $super] = $this->fixture();
        $renewal = app(RenewalCouponService::class);
        $renewal->setGlobal($this->coupon('ALL10', 'percentage', 10)->id, $super);
        $mine = $this->coupon('JUSTYOU', 'fixed', 3000);
        $renewal->setForTenant($tenant, $mine->id, $super);

        $this->assertSame(['code' => 'JUSTYOU', 'summary' => 'NGN 3,000 off'], $renewal->offerFor($tenant->refresh()));

        // Once they've used their own, the one for all tenants takes over.
        $mine->redemptions()->create(['tenant_id' => $tenant->id, 'discount_amount' => 3000, 'free_months_granted' => 0]);
        $this->assertSame('ALL10', $renewal->offerFor($tenant)['code']);
    }

    public function test_an_offline_payment_with_a_coupon_is_discounted_and_counted(): void
    {
        [$tenant, $plan, , , $super] = $this->fixture();
        $this->coupon('HALF', 'percentage', 50);
        $token = $super->createToken('Phone')->plainTextToken;
        $body = ['billing_plan_id' => $plan->id, 'months' => 3, 'method' => 'bank_transfer', 'coupon_code' => 'half'];

        $this->withToken($token)->postJson("/api/tenants/{$tenant->id}/payments", $body)->assertOk();

        $payment = PlatformBillingPayment::query()->where('tenant_id', $tenant->id)->firstOrFail();
        $this->assertSame(15000.0, (float) $payment->amount);
        $this->assertNotNull($payment->coupon_id);
        $this->assertDatabaseHas('coupon_redemptions', ['tenant_id' => $tenant->id, 'discount_amount' => 15000]);

        // Used once already: the same code is refused the second time.
        $this->withToken($token)->postJson("/api/tenants/{$tenant->id}/payments", $body)
            ->assertStatus(422)
            ->assertJsonValidationErrors('coupon_code');
    }

    public function test_a_free_months_coupon_extends_an_offline_payment(): void
    {
        [$tenant, $plan, $sub, , $super] = $this->fixture();
        $this->coupon('BONUS', 'free_period', 1);

        $this->withToken($super->createToken('Phone')->plainTextToken)
            ->postJson("/api/tenants/{$tenant->id}/payments", ['billing_plan_id' => $plan->id, 'months' => 1, 'method' => 'cash', 'coupon_code' => 'BONUS'])
            ->assertOk();

        $payment = PlatformBillingPayment::query()->where('tenant_id', $tenant->id)->firstOrFail();
        $this->assertSame(10000.0, (float) $payment->amount);
        $this->assertSame($sub->current_period_ends_at->copy()->addMonths(2)->toDateString(), $payment->tenantBillingSubscription->current_period_ends_at->toDateString());
    }

    public function test_the_tenant_sees_the_offer_in_the_app_and_on_billing(): void
    {
        [$tenant, , , $owner, $super] = $this->fixture();
        app(RenewalCouponService::class)->setForTenant($tenant, $this->coupon('APP15', 'percentage', 15)->id, $super);

        $this->withToken($owner->createToken('Phone')->plainTextToken)->getJson('/api/platform-billing')
            ->assertOk()
            ->assertJsonPath('renewal_coupon.code', 'APP15');

        $this->actingAs($owner)->get(route('admin.billing.index'))
            ->assertOk()
            ->assertSee('Renewal offer')
            ->assertSee('APP15');
    }

    public function test_only_super_admins_set_renewal_coupons(): void
    {
        [$tenant, , , $owner, $super] = $this->fixture();
        $coupon = $this->coupon('SECRET');

        $this->withToken($owner->createToken('Phone')->plainTextToken)
            ->postJson("/api/tenants/{$tenant->id}/renewal-coupon", ['coupon_id' => $coupon->id])
            ->assertForbidden();
        $this->app['auth']->forgetGuards();

        $this->withToken($super->createToken('Phone')->plainTextToken)
            ->postJson("/api/tenants/{$tenant->id}/renewal-coupon", ['coupon_id' => $coupon->id])
            ->assertOk()
            ->assertJsonPath('renewal_coupon.offer.code', 'SECRET');

        Livewire::actingAs($super)->test(CouponsManager::class)
            ->set('renewal_coupon_id', (string) $coupon->id)
            ->call('saveRenewalCoupon')
            ->assertHasNoErrors();
        $this->assertSame($coupon->id, app(RenewalCouponService::class)->globalCouponId());
    }

    public function test_super_admin_sets_the_all_tenants_coupon_from_the_app(): void
    {
        [, , , $owner, $super] = $this->fixture();
        $coupon = $this->coupon('APPALL', 'percentage', 25);
        $token = $super->createToken('Phone')->plainTextToken;

        $this->withToken($token)->putJson('/api/platform/renewal-coupon', ['coupon_id' => $coupon->id])
            ->assertOk()
            ->assertJsonPath('coupon_id', $coupon->id)
            ->assertJsonPath('coupons.0.summary', '25% off');
        $this->assertSame($coupon->id, app(RenewalCouponService::class)->globalCouponId());

        $this->withToken($token)->putJson('/api/platform/renewal-coupon', ['coupon_id' => null])->assertOk()->assertJsonPath('coupon_id', null);
        $this->app['auth']->forgetGuards();

        $this->withToken($owner->createToken('Phone')->plainTextToken)->getJson('/api/platform/renewal-coupon')->assertForbidden();
    }

    public function test_super_admin_sends_one_tenant_a_reminder_now_with_its_coupon(): void
    {
        Notification::fake();
        [$tenant, , , $owner, $super] = $this->fixture();
        app(RenewalCouponService::class)->setForTenant($tenant, $this->coupon('NOW10', 'percentage', 10)->id, $super);

        $this->withToken($super->createToken('Phone')->plainTextToken)
            ->postJson("/api/tenants/{$tenant->id}/remind")
            ->assertOk()
            ->assertJsonPath('message', 'Reminder sent to 1 admin.');

        Notification::assertSentTo($owner, EventNotification::class, fn (EventNotification $n): bool => str_contains($n->bodyText(), 'Use code NOW10 for 10% off'));
        $this->assertDatabaseHas('security_activities', ['action' => 'tenant_renewal_reminder_sent']);
        $this->app['auth']->forgetGuards();

        $this->withToken($owner->createToken('Phone')->plainTextToken)
            ->postJson("/api/tenants/{$tenant->id}/remind")
            ->assertForbidden();
    }

    public function test_a_tenant_with_no_admin_cannot_be_reminded(): void
    {
        [, , , , $super] = $this->fixture();
        $lonely = Tenant::create(['company_name' => 'No Admin ISP', 'owner_email' => 'none@example.com', 'is_active' => true]);

        $this->withToken($super->createToken('Phone')->plainTextToken)
            ->postJson("/api/tenants/{$lonely->id}/remind")
            ->assertStatus(422)
            ->assertJsonValidationErrors('reminder');
    }
}
