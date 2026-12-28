<?php

namespace Tests\Feature\Api;

use App\Models\BillingPlan;
use App\Models\Expense;
use App\Models\Shop;
use App\Models\Tenant;
use App\Models\TenantBillingSubscription;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** A super admin adds shops, users and expenses for a chosen tenant from the app (2026-12-28). */
class SuperAdminActsForTenantApiTest extends TestCase
{
    use RefreshDatabase;

    private function fixture(): array
    {
        $plan = BillingPlan::create(['name' => 'Pro', 'slug' => 'pro-act', 'monthly_price' => 1, 'currency' => 'NGN', 'is_active' => true, 'shop_limit' => 10]);
        $a = Tenant::create(['company_name' => 'Alpha ISP', 'owner_email' => 'alpha@example.com', 'is_active' => true]);
        $b = Tenant::create(['company_name' => 'Beta ISP', 'owner_email' => 'beta@example.com', 'is_active' => true]);
        foreach ([$a, $b] as $tenant) {
            TenantBillingSubscription::create(['tenant_id' => $tenant->id, 'billing_plan_id' => $plan->id, 'status' => 'active', 'amount' => 1, 'currency' => 'NGN', 'current_period_ends_at' => now()->addMonth()]);
        }
        $shopA = Shop::create(['tenant_id' => $a->id, 'name' => 'Alpha Main', 'is_active' => true]);
        $shopB = Shop::create(['tenant_id' => $b->id, 'name' => 'Beta Main', 'is_active' => true]);
        $super = User::factory()->create(['role' => 'super_admin', 'is_active' => true]);

        return [$a, $b, $shopA, $shopB, $super->createToken('Phone')->plainTextToken];
    }

    public function test_shops_can_be_listed_and_added_for_one_tenant(): void
    {
        [$a, , , , $token] = $this->fixture();

        $this->withToken($token)->getJson("/api/shops?tenant_id={$a->id}")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.tenant_name', 'Alpha ISP');

        $this->withToken($token)->postJson('/api/shops', ['tenant_id' => $a->id, 'name' => 'Alpha Branch', 'is_active' => true])
            ->assertCreated();

        $this->assertDatabaseHas('shops', ['tenant_id' => $a->id, 'name' => 'Alpha Branch']);
    }

    public function test_users_are_added_to_a_tenant_and_cannot_use_another_tenants_shop(): void
    {
        [$a, , $shopA, $shopB, $token] = $this->fixture();
        $base = ['name' => 'Ola', 'role' => 'tenant_staff', 'password' => 'secret-pass-1', 'tenant_id' => $a->id, 'permissions' => ['vouchers'], 'is_active' => true];

        $this->withToken($token)->postJson('/api/users', $base + ['email' => 'ola@example.com', 'shop_id' => $shopB->id])
            ->assertStatus(422)
            ->assertJsonValidationErrors('shop_id');

        $this->withToken($token)->postJson('/api/users', $base + ['email' => 'ola@example.com', 'shop_id' => $shopA->id])
            ->assertCreated()
            ->assertJsonPath('data.tenant_name', 'Alpha ISP');

        $this->withToken($token)->getJson("/api/users?tenant_id={$a->id}")
            ->assertOk()
            ->assertJsonCount(1, 'data');

        $this->withToken($token)->postJson('/api/users', ['name' => 'No Tenant', 'email' => 'nt@example.com', 'role' => 'tenant_admin', 'password' => 'secret-pass-1'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('tenant_id');
    }

    public function test_expenses_are_recorded_and_listed_for_one_tenant(): void
    {
        [$a, $b, , , $token] = $this->fixture();
        Expense::create(['tenant_id' => $b->id, 'title' => 'Beta rent', 'amount' => 900, 'currency' => 'NGN', 'incurred_on' => now()]);

        $this->withToken($token)->postJson('/api/expenses', ['tenant_id' => $a->id, 'title' => 'Alpha fuel', 'amount' => 500, 'currency' => 'NGN', 'incurred_on' => now()->toDateString()])
            ->assertCreated();

        $this->withToken($token)->getJson("/api/expenses?tenant_id={$a->id}")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.title', 'Alpha fuel');

        $this->withToken($token)->getJson("/api/expenses/summary?tenant_id={$a->id}")
            ->assertOk()
            ->assertJsonPath('total', 500);
    }
}
