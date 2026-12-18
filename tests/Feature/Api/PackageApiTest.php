<?php

namespace Tests\Feature\Api;

use App\Models\BillingPlan;
use App\Models\Package;
use App\Models\Shop;
use App\Models\Tenant;
use App\Models\TenantBillingSubscription;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Plans for tenant admins and operators on mobile (2026-12-18, Phase 1).
 */
class PackageApiTest extends TestCase
{
    use RefreshDatabase;

    private function fixture(): array
    {
        $tenant = Tenant::create(['company_name' => 'Demo Tenant', 'owner_email' => fake()->unique()->safeEmail()]);
        $shop = Shop::create(['tenant_id' => $tenant->id, 'name' => 'Main Shop']);
        $otherShop = Shop::create(['tenant_id' => $tenant->id, 'name' => 'Branch Shop']);
        $plan = BillingPlan::create([
            'name' => 'Growth', 'slug' => 'growth-'.$tenant->id, 'monthly_price' => 10000,
            'currency' => 'NGN', 'is_active' => true,
        ]);
        TenantBillingSubscription::create([
            'tenant_id' => $tenant->id, 'billing_plan_id' => $plan->id, 'status' => 'active',
            'amount' => $plan->monthly_price, 'currency' => $plan->currency,
            'current_period_starts_at' => now(), 'current_period_ends_at' => now()->addMonth(),
        ]);

        return [$tenant, $shop, $otherShop];
    }

    private function plan(Shop $shop, string $name, string $type = 'hotspot'): Package
    {
        return Package::create([
            'shop_id' => $shop->id, 'name' => $name, 'service_type' => $type,
            'price' => 500, 'currency' => 'NGN', 'limit_uptime_seconds' => 3600,
            'speed_limit_profile' => '5M/5M', 'is_active' => true,
        ]);
    }

    private function token(User $user): string
    {
        return $user->createToken('Test Device')->plainTextToken;
    }

    public function test_tenant_admin_can_create_list_update_and_delete_a_plan(): void
    {
        [$tenant, $shop] = $this->fixture();
        $token = $this->token(User::factory()->create(['tenant_id' => $tenant->id, 'role' => 'tenant_admin', 'is_active' => true]));

        $id = $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson('/api/packages', [
                'shop_id' => $shop->id, 'name' => '1 Hour', 'price' => 200, 'currency' => 'NGN',
                'limit_uptime_seconds' => 3600, 'speed_limit_profile' => '5M/5M',
                'fup_data_threshold_bytes' => 1073741824, 'fup_speed_limit_profile' => '1M/1M',
            ])
            ->assertStatus(201)
            ->assertJsonPath('data.fup_data_threshold_bytes', 1073741824)
            ->assertJsonPath('data.fup_speed_limit_profile', '1M/1M')
            ->assertJsonPath('data.name', '1 Hour')
            ->assertJsonPath('data.service_type', 'hotspot')
            ->assertJsonPath('data.is_active', true)
            ->json('data.id');

        $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson('/api/packages')
            ->assertOk()
            ->assertJsonCount(1, 'data');

        $this->withHeader('Authorization', "Bearer {$token}")
            ->putJson("/api/packages/{$id}", [
                'shop_id' => $shop->id, 'name' => '1 Hour Plus', 'price' => 250, 'currency' => 'NGN',
                'limit_uptime_seconds' => 3600, 'speed_limit_profile' => '5M/5M', 'is_active' => true,
            ])
            ->assertOk()
            ->assertJsonPath('data.name', '1 Hour Plus');

        $this->withHeader('Authorization', "Bearer {$token}")
            ->deleteJson("/api/packages/{$id}")
            ->assertOk();

        $this->assertDatabaseMissing('packages', ['id' => $id]);
    }

    public function test_plans_can_be_filtered_by_service_type(): void
    {
        [$tenant, $shop] = $this->fixture();
        $this->plan($shop, 'Hotspot Day');
        $this->plan($shop, 'Home Fibre', 'pppoe');
        $token = $this->token(User::factory()->create(['tenant_id' => $tenant->id, 'role' => 'tenant_admin', 'is_active' => true]));

        $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson('/api/packages?service_type=pppoe')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.name', 'Home Fibre');
    }

    public function test_an_operator_with_the_plans_permission_only_sees_and_manages_their_own_shop(): void
    {
        [$tenant, $shop, $otherShop] = $this->fixture();
        $this->plan($shop, 'Own Plan');
        $otherPlan = $this->plan($otherShop, 'Other Plan');
        $token = $this->token(User::factory()->create([
            'tenant_id' => $tenant->id, 'role' => 'tenant_staff', 'is_active' => true,
            'shop_id' => $shop->id, 'permissions' => ['packages'],
        ]));

        $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson('/api/packages')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.name', 'Own Plan');

        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson('/api/packages', [
                'shop_id' => $otherShop->id, 'name' => 'Sneaky', 'price' => 200, 'currency' => 'NGN',
                'limit_uptime_seconds' => 3600, 'speed_limit_profile' => '5M/5M',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('shop_id');

        $this->withHeader('Authorization', "Bearer {$token}")
            ->deleteJson("/api/packages/{$otherPlan->id}")
            ->assertForbidden();
    }

    public function test_an_operator_without_the_plans_permission_is_forbidden(): void
    {
        [$tenant, $shop] = $this->fixture();
        $token = $this->token(User::factory()->create([
            'tenant_id' => $tenant->id, 'role' => 'tenant_staff', 'is_active' => true,
            'shop_id' => $shop->id, 'permissions' => ['vouchers'],
        ]));

        $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson('/api/packages')
            ->assertForbidden();
    }
}
