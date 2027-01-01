<?php

namespace Tests\Feature\Api;

use App\Models\Customer;
use App\Models\Shop;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * "Customer/subscription management" mobile gap (2026-12-12) -- mirrors
 * SubscriptionApiTest's own shape for the Customer Contacts directory
 * sibling of this app's mobile API coverage. CustomerContactDirectoryService
 * itself is already fully covered elsewhere; this only confirms the thin
 * API wrapper's scoping/permission gate.
 */
class CustomerContactApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_tenant_admin_can_list_unique_contacts(): void
    {
        $tenant = Tenant::create(['company_name' => 'Demo Tenant', 'owner_email' => fake()->unique()->safeEmail()]);
        $shop = Shop::create(['tenant_id' => $tenant->id, 'name' => 'Demo Shop']);
        Customer::create([
            'shop_id' => $shop->id, 'mac_address' => 'AA:BB:CC:DD:EE:01', 'phone' => '+2348012345678',
        ]);
        $user = User::factory()->create(['tenant_id' => $tenant->id, 'role' => 'tenant_admin', 'is_active' => true]);
        $token = $user->createToken('Test Device')->plainTextToken;

        $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson('/api/customer-contacts')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.phone', '+2348012345678');
    }

    public function test_a_tenant_admin_cannot_see_another_tenants_contacts(): void
    {
        $tenantOne = Tenant::create(['company_name' => 'Tenant One', 'owner_email' => fake()->unique()->safeEmail()]);
        $shopOne = Shop::create(['tenant_id' => $tenantOne->id, 'name' => 'Shop One']);
        Customer::create(['shop_id' => $shopOne->id, 'mac_address' => 'AA:BB:CC:DD:EE:02', 'phone' => '+2348011112222']);

        $tenantTwo = Tenant::create(['company_name' => 'Tenant Two', 'owner_email' => fake()->unique()->safeEmail()]);
        $user = User::factory()->create(['tenant_id' => $tenantTwo->id, 'role' => 'tenant_admin', 'is_active' => true]);
        $token = $user->createToken('Test Device')->plainTextToken;

        $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson('/api/customer-contacts')
            ->assertOk()
            ->assertJsonCount(0, 'data');
    }

    public function test_staff_without_customers_permission_cannot_reach_the_api(): void
    {
        $tenant = Tenant::create(['company_name' => 'Demo Tenant', 'owner_email' => fake()->unique()->safeEmail()]);
        $staff = User::factory()->create([
            'tenant_id' => $tenant->id, 'role' => 'tenant_staff', 'is_active' => true, 'permissions' => ['vouchers'],
        ]);
        $token = $staff->createToken('Test Device')->plainTextToken;

        $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson('/api/customer-contacts')
            ->assertForbidden();
    }
}
