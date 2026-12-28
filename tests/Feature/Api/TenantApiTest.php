<?php

namespace Tests\Feature\Api;

use App\Models\BillingPlan;
use App\Models\Tenant;
use App\Models\TenantBillingSubscription;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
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
}
