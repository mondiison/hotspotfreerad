<?php

namespace Tests\Feature\Api;

use App\Models\BillingPlan;
use App\Models\PlatformBillingPayment;
use App\Models\Tenant;
use App\Models\TenantBillingSubscription;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/** Super admins manage tenants from the app (2026-12-27). */
class TenantApiTest extends TestCase
{
    use RefreshDatabase;

    private function fixture(): array
    {
        $tenant = Tenant::create(['company_name' => 'Long Trial ISP', 'owner_email' => 'owner@example.com', 'is_active' => true]);
        $plan = BillingPlan::create(['name' => 'Starter', 'slug' => 'starter-'.$tenant->id, 'monthly_price' => 15000, 'currency' => 'NGN', 'is_active' => true]);
        $sub = TenantBillingSubscription::create(['tenant_id' => $tenant->id, 'billing_plan_id' => $plan->id, 'status' => 'trialing', 'amount' => 15000, 'currency' => 'NGN', 'trial_ends_at' => now()->addDays(60)]);
        $super = User::factory()->create(['role' => 'super_admin', 'is_active' => true]);
        $owner = User::factory()->create(['tenant_id' => $tenant->id, 'email' => 'owner@example.com', 'role' => 'tenant_admin', 'is_active' => true]);

        return [$tenant, $sub, $super, $owner];
    }

    public function test_super_admin_lists_and_shortens_a_trial(): void
    {
        [$tenant, $sub, $super] = $this->fixture();
        $token = $super->createToken('Phone')->plainTextToken;

        $this->withToken($token)->getJson('/api/tenants?state=trial')
            ->assertOk()
            ->assertJsonPath('data.0.company_name', 'Long Trial ISP')
            ->assertJsonPath('data.0.subscription.days_left', 60);

        $this->withToken($token)->postJson("/api/tenants/{$tenant->id}/end-date", ['ends_on' => now()->addDays(14)->toDateString()])
            ->assertOk()
            ->assertJsonPath('data.subscription.days_left', 14);

        $this->assertSame(now()->addDays(14)->toDateString(), $sub->refresh()->trial_ends_at->toDateString());
    }

    public function test_super_admin_deactivates_a_tenant_and_its_owner(): void
    {
        [$tenant, , $super, $owner] = $this->fixture();

        $this->withToken($super->createToken('Phone')->plainTextToken)
            ->postJson("/api/tenants/{$tenant->id}/active", ['is_active' => false])
            ->assertOk()
            ->assertJsonPath('data.is_active', false);

        $this->assertFalse((bool) $owner->refresh()->is_active);
    }

    public function test_tenant_admins_cannot_manage_tenants(): void
    {
        [$tenant, , , $owner] = $this->fixture();

        $this->withToken($owner->createToken('Phone')->plainTextToken)->getJson('/api/tenants')->assertForbidden();
        $this->app['auth']->forgetGuards();
        $this->withToken($owner->createToken('Phone2')->plainTextToken)->postJson("/api/tenants/{$tenant->id}/end-date", ['ends_on' => now()->toDateString()])->assertForbidden();
    }

    public function test_super_admin_creates_a_tenant_with_a_trial(): void
    {
        Notification::fake();
        [, , $super] = $this->fixture();
        $plan = BillingPlan::create(['name' => 'Growth', 'slug' => 'growth-new', 'monthly_price' => 25000, 'currency' => 'NGN', 'is_active' => true]);

        $this->withToken($super->createToken('Phone')->plainTextToken)->postJson('/api/tenants', [
            'company_name' => 'Fresh ISP',
            'owner_email' => 'fresh@example.com',
            'contact_phone' => '08012345678',
            'billing_plan_id' => $plan->id,
            'trial_days' => 7,
        ])->assertCreated()
            ->assertJsonPath('data.company_name', 'Fresh ISP')
            ->assertJsonPath('data.subscription.is_trial', true)
            ->assertJsonPath('data.subscription.days_left', 7);

        $this->assertDatabaseHas('users', ['email' => 'fresh@example.com', 'role' => 'tenant_admin']);
    }

    public function test_offline_payment_extends_from_the_current_end_and_records_revenue(): void
    {
        [$tenant, $sub, $super] = $this->fixture();
        $token = $super->createToken('Phone')->plainTextToken;

        // Trial has 60 days left, so 1 paid month runs on from there.
        $this->withToken($token)->postJson("/api/tenants/{$tenant->id}/payments", [
            'billing_plan_id' => $sub->billing_plan_id,
            'months' => 1,
            'method' => 'bank_transfer',
            'reference' => 'GTB-889',
        ])->assertOk()
            ->assertJsonPath('data.subscription.is_trial', false)
            ->assertJsonPath('data.subscription.status', 'active')
            ->assertJsonPath('payments.0.method', 'bank_transfer');

        $payment = PlatformBillingPayment::query()->where('tenant_id', $tenant->id)->firstOrFail();
        $this->assertSame('successful', $payment->status);
        $this->assertSame(15000.0, (float) $payment->amount);
        $this->assertSame('offline', $payment->provider);
        $this->assertSame(now()->addDays(60)->addMonth()->toDateString(), $payment->tenantBillingSubscription->current_period_ends_at->toDateString());
    }

    public function test_offline_payment_for_a_lapsed_tenant_starts_today(): void
    {
        [$tenant, $sub, $super] = $this->fixture();
        $sub->update(['status' => 'past_due', 'trial_ends_at' => now()->subDays(5)]);

        $this->withToken($super->createToken('Phone')->plainTextToken)->postJson("/api/tenants/{$tenant->id}/payments", [
            'billing_plan_id' => $sub->billing_plan_id,
            'months' => 3,
            'amount' => 40000,
            'method' => 'cash',
        ])->assertOk();

        $payment = PlatformBillingPayment::query()->where('tenant_id', $tenant->id)->firstOrFail();
        $this->assertSame(40000.0, (float) $payment->amount);
        $this->assertSame(now()->addMonths(3)->toDateString(), $payment->tenantBillingSubscription->current_period_ends_at->toDateString());
    }
}
