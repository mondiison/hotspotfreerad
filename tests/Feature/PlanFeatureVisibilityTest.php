<?php

namespace Tests\Feature;

use App\Models\BillingPlan;
use App\Models\Tenant;
use App\Models\TenantBillingSubscription;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** PPPoE and POS pages are hidden when the tenant's plan doesn't include them (2026-12-27). */
class PlanFeatureVisibilityTest extends TestCase
{
    use RefreshDatabase;

    private function admin(?bool $pppoe, ?bool $pos): User
    {
        $tenant = Tenant::create(['company_name' => 'Plan ISP', 'owner_email' => 'plan@example.com']);
        if ($pppoe !== null) {
            $plan = BillingPlan::create(['name' => 'Basic', 'slug' => 'basic-'.$tenant->id, 'monthly_price' => 5000, 'currency' => 'NGN', 'is_active' => true]);
            $plan->forceFill(['supports_pppoe' => $pppoe, 'supports_pos' => $pos])->save();
            TenantBillingSubscription::create(['tenant_id' => $tenant->id, 'billing_plan_id' => $plan->id, 'status' => 'active', 'amount' => 5000, 'currency' => 'NGN', 'current_period_starts_at' => now(), 'current_period_ends_at' => now()->addMonth()]);
        }

        return User::factory()->create(['tenant_id' => $tenant->id, 'role' => 'tenant_admin', 'is_active' => true]);
    }

    public function test_plan_without_pppoe_and_pos_hides_and_blocks_them(): void
    {
        $admin = $this->admin(false, false);

        $this->actingAs($admin)->get(route('admin.pppoe-subscribers.index'))->assertForbidden();
        $this->actingAs($admin)->get(route('admin.pos-devices.index'))->assertForbidden();
        $this->actingAs($admin)->get(route('admin.subscriptions.index'))
            ->assertOk()
            ->assertDontSee('href="'.route('admin.pppoe-subscribers.index').'"', false)
            ->assertDontSee('href="'.route('admin.pos-devices.index').'"', false);

        $this->app['auth']->forgetGuards();
        $this->withToken($admin->createToken('Phone')->plainTextToken)
            ->getJson('/api/me')
            ->assertJsonPath('data.features.pppoe', false)
            ->assertJsonPath('data.features.pos', false);
    }

    public function test_plan_with_pppoe_only_shows_pppoe(): void
    {
        $admin = $this->admin(true, false);

        $this->actingAs($admin)->get(route('admin.pppoe-subscribers.index'))->assertOk();
        $this->actingAs($admin)->get(route('admin.pos-devices.index'))->assertForbidden();
    }

    public function test_tenant_with_no_plan_still_sees_everything(): void
    {
        $admin = $this->admin(null, null);

        $this->actingAs($admin)->get(route('admin.pppoe-subscribers.index'))->assertOk();
        $this->actingAs($admin)->get(route('admin.pos-devices.index'))->assertOk();
    }
}
