<?php

namespace Tests\Feature\Api;

use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * 2026-12-11: "Tenant should be able to track expenses and see/export
 * report" -- the operator mobile app's Expenses feature. Every endpoint
 * here is a thin wrapper over ExpenseManagementService/TenantAccess::
 * scopeExpenses(), the exact same service/scope the web admin's
 * Admin\ExpenseController already uses, so these tests mirror the
 * existing web expense-reporting assertions rather than reinventing them.
 */
class ExpenseApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_tenant_admin_can_list_only_their_own_tenants_expenses(): void
    {
        $tenantOne = $this->tenant('Tenant One');
        $tenantTwo = $this->tenant('Tenant Two');
        Expense::create([
            'tenant_id' => $tenantOne->id,
            'title' => 'Router repair',
            'amount' => 15000,
            'currency' => 'NGN',
            'incurred_on' => now()->toDateString(),
        ]);
        Expense::create([
            'tenant_id' => $tenantTwo->id,
            'title' => 'Other tenant expense',
            'amount' => 5000,
            'currency' => 'NGN',
            'incurred_on' => now()->toDateString(),
        ]);
        $user = User::factory()->create(['tenant_id' => $tenantOne->id, 'role' => 'tenant_admin', 'is_active' => true]);
        $token = $user->createToken('Test Device')->plainTextToken;

        $response = $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson('/api/expenses?preset=this_month')
            ->assertOk();

        $titles = collect($response->json('data'))->pluck('title')->all();
        $this->assertSame(['Router repair'], $titles);
    }

    public function test_tenant_admin_can_create_an_expense(): void
    {
        $tenant = $this->tenant();
        $user = User::factory()->create(['tenant_id' => $tenant->id, 'role' => 'tenant_admin', 'is_active' => true]);
        $token = $user->createToken('Test Device')->plainTextToken;

        $response = $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson('/api/expenses', [
                'title' => 'Generator fuel',
                'amount' => 12500,
                'currency' => 'ngn',
                'incurred_on' => now()->toDateString(),
                'vendor' => 'Fuel Station',
            ])
            ->assertCreated()
            ->assertJsonPath('data.title', 'Generator fuel')
            ->assertJsonPath('data.currency', 'NGN');

        $this->assertDatabaseHas('expenses', [
            'tenant_id' => $tenant->id,
            'title' => 'Generator fuel',
        ]);
    }

    public function test_staff_without_expenses_permission_cannot_list_expenses(): void
    {
        $tenant = $this->tenant();
        $staff = User::factory()->create([
            'tenant_id' => $tenant->id,
            'role' => 'tenant_staff',
            'permissions' => ['vouchers'],
            'is_active' => true,
        ]);
        $token = $staff->createToken('Test Device')->plainTextToken;

        $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson('/api/expenses')
            ->assertForbidden();
    }

    public function test_staff_with_expenses_permission_can_list_expenses(): void
    {
        $tenant = $this->tenant();
        $staff = User::factory()->create([
            'tenant_id' => $tenant->id,
            'role' => 'tenant_staff',
            'permissions' => ['expenses'],
            'is_active' => true,
        ]);
        $token = $staff->createToken('Test Device')->plainTextToken;

        $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson('/api/expenses')
            ->assertOk();
    }

    public function test_summary_returns_totals_and_a_category_breakdown(): void
    {
        $tenant = $this->tenant();
        $category = ExpenseCategory::create([
            'tenant_id' => $tenant->id,
            'name' => 'Fuel',
            'is_active' => true,
            'monthly_budget' => 10000,
        ]);
        Expense::create([
            'tenant_id' => $tenant->id,
            'expense_category_id' => $category->id,
            'title' => 'Diesel',
            'amount' => 7000,
            'currency' => 'NGN',
            'incurred_on' => now()->startOfMonth()->toDateString(),
        ]);
        $user = User::factory()->create(['tenant_id' => $tenant->id, 'role' => 'tenant_admin', 'is_active' => true]);
        $token = $user->createToken('Test Device')->plainTextToken;

        $response = $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson('/api/expenses/summary?preset=this_month')
            ->assertOk();

        $this->assertSame(1, $response->json('count'));
        $this->assertEquals(7000.0, $response->json('total'));
        $this->assertSame('Fuel', $response->json('category_rows.0.category'));
    }

    public function test_categories_endpoint_returns_global_and_tenant_categories_only(): void
    {
        $tenantOne = $this->tenant('Tenant One');
        $tenantTwo = $this->tenant('Tenant Two');
        ExpenseCategory::create(['tenant_id' => $tenantTwo->id, 'name' => 'Other Tenant Category', 'is_active' => true]);
        $user = User::factory()->create(['tenant_id' => $tenantOne->id, 'role' => 'tenant_admin', 'is_active' => true]);
        $token = $user->createToken('Test Device')->plainTextToken;

        $response = $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson('/api/expense-categories')
            ->assertOk();

        $names = collect($response->json('data'))->pluck('name')->all();
        $this->assertContains('Subscription', $names);
        $this->assertNotContains('Other Tenant Category', $names);
    }

    public function test_tenant_admin_can_cancel_a_recurring_expenses_schedule(): void
    {
        $tenant = $this->tenant();
        $expense = Expense::create([
            'tenant_id' => $tenant->id,
            'title' => 'Monthly upstream internet',
            'amount' => 25000,
            'currency' => 'NGN',
            'incurred_on' => '2026-07-01',
            'is_recurring' => true,
            'recurring_frequency' => 'monthly',
            'next_due_on' => '2026-08-01',
        ]);
        $user = User::factory()->create(['tenant_id' => $tenant->id, 'role' => 'tenant_admin', 'is_active' => true]);
        $token = $user->createToken('Test Device')->plainTextToken;

        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson("/api/expenses/{$expense->id}/cancel-recurring")
            ->assertOk()
            ->assertJsonPath('data.is_recurring', false);

        $expense->refresh();
        $this->assertFalse($expense->is_recurring);
        $this->assertNull($expense->recurring_frequency);
    }

    public function test_tenant_admin_cannot_cancel_another_tenants_recurring_expense_via_api(): void
    {
        $ownTenant = $this->tenant('Own Tenant');
        $otherTenant = $this->tenant('Other Tenant');
        $expense = Expense::create([
            'tenant_id' => $otherTenant->id,
            'title' => 'Other recurring cost',
            'amount' => 15000,
            'currency' => 'NGN',
            'incurred_on' => '2026-07-01',
            'is_recurring' => true,
            'recurring_frequency' => 'monthly',
            'next_due_on' => '2026-08-01',
        ]);
        $user = User::factory()->create(['tenant_id' => $ownTenant->id, 'role' => 'tenant_admin', 'is_active' => true]);
        $token = $user->createToken('Test Device')->plainTextToken;

        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson("/api/expenses/{$expense->id}/cancel-recurring")
            ->assertForbidden();
    }

    private function tenant(string $name = 'Demo Tenant'): Tenant
    {
        return Tenant::create(['company_name' => $name, 'owner_email' => fake()->unique()->safeEmail()]);
    }
}
