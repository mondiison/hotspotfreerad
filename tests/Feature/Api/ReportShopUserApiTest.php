<?php

namespace Tests\Feature\Api;

use App\Models\BillingPlan;
use App\Models\Package;
use App\Models\Payment;
use App\Models\Router;
use App\Models\Shop;
use App\Models\Tenant;
use App\Models\TenantBillingSubscription;
use App\Models\User;
use App\Models\VoucherBatch;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * 2026-12-11, direct request: "i have not seen report module in the
 * mobile app, also tenant admin should be able to register shop, and add
 * register/assigned user to a shop the user only see the data of that
 * shop (voucher/transaction/router/expenses)." Covers the three new
 * operator API endpoints (GET /reports/sales, POST /shops, GET+POST
 * /users) end to end -- including that a staff member registered through
 * POST /users with a shop_id really does only see that one shop's
 * vouchers/payments/routers once logged in, which is the actual thing the
 * request was about, not just that the registration forms themselves
 * work.
 */
class ReportShopUserApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_tenant_admin_can_fetch_the_sales_report(): void
    {
        [$tenant, $shop, $package] = $this->fixture();
        $admin = $this->tenantAdmin($tenant);

        Payment::create([
            'shop_id' => $shop->id,
            'package_id' => $package->id,
            'provider' => 'voucher_cash', 'tx_ref' => 'TX-'.uniqid(),
            'status' => 'successful',
            'amount' => 500,
            // Known pre-existing gap, documented in SalesReportService::
            // grossAmount() -- a null gross_amount column casts to the
            // truthy STRING "0.00" via the decimal:2 cast, so `?:` never
            // falls through to `amount`. Every raw Payment::create() test
            // fixture has to set this explicitly until that's fixed.
            'gross_amount' => 500,
            'platform_fee_amount' => 0,
            'tenant_net_amount' => 500,
            'currency' => 'NGN',
            'paid_at' => now(),
        ]);

        $response = $this->asUser($admin)->getJson('/api/reports/sales?preset=this_month');

        $response->assertOk()
            ->assertJsonPath('summary.sales_count', 1)
            ->assertJsonPath('summary.revenue', 500);
    }

    public function test_staff_without_reports_permission_cannot_fetch_the_sales_report(): void
    {
        [$tenant] = $this->fixture();
        $staff = User::factory()->create([
            'tenant_id' => $tenant->id,
            'role' => 'tenant_staff',
            'permissions' => ['vouchers'],
            'is_active' => true,
        ]);

        $this->asUser($staff)->getJson('/api/reports/sales')->assertForbidden();
    }

    public function test_shop_restricted_staff_sees_only_their_own_shop_in_the_sales_report(): void
    {
        [$tenant, $ownShop, $package] = $this->fixture();
        $otherShop = Shop::create(['tenant_id' => $tenant->id, 'name' => 'Other Shop']);
        $otherPackage = Package::create([
            'shop_id' => $otherShop->id, 'name' => 'Other Plan', 'service_type' => 'hotspot', 'price' => 1000,
            'currency' => 'NGN', 'limit_uptime_seconds' => 3600, 'speed_limit_profile' => '5M/5M', 'is_active' => true,
        ]);

        Payment::create([
            'shop_id' => $ownShop->id, 'package_id' => $package->id, 'provider' => 'voucher_cash', 'tx_ref' => 'TX-'.uniqid(), 'status' => 'successful',
            'amount' => 500, 'gross_amount' => 500, 'platform_fee_amount' => 0, 'tenant_net_amount' => 500,
            'currency' => 'NGN', 'paid_at' => now(),
        ]);
        Payment::create([
            'shop_id' => $otherShop->id, 'package_id' => $otherPackage->id, 'provider' => 'voucher_cash', 'tx_ref' => 'TX-'.uniqid(), 'status' => 'successful',
            'amount' => 1000, 'gross_amount' => 1000, 'platform_fee_amount' => 0, 'tenant_net_amount' => 1000,
            'currency' => 'NGN', 'paid_at' => now(),
        ]);

        $staff = User::factory()->create([
            'tenant_id' => $tenant->id,
            'shop_id' => $ownShop->id,
            'role' => 'tenant_staff',
            'permissions' => ['reports'],
            'is_active' => true,
        ]);

        $response = $this->asUser($staff)->getJson('/api/reports/sales?preset=this_month');

        $response->assertOk()
            ->assertJsonPath('summary.sales_count', 1)
            ->assertJsonPath('summary.revenue', 500);
    }

    public function test_tenant_admin_can_register_a_shop(): void
    {
        [$tenant] = $this->fixture();
        $admin = $this->tenantAdmin($tenant);

        $response = $this->asUser($admin)->postJson('/api/shops', [
            'name' => 'New Branch',
            'location_city' => 'Lagos',
        ]);

        $response->assertCreated()->assertJsonPath('data.name', 'New Branch');

        $this->assertDatabaseHas('shops', [
            'name' => 'New Branch',
            'tenant_id' => $tenant->id,
        ]);
    }

    /**
     * "hope tenant admin can't create more than the number of shops in his
     * plan" (2026-12-11, direct follow-up after the feature shipped) --
     * confirms Api\ShopController::store() genuinely reuses
     * ShopManagementService::create()'s own BillingPlanLimits::
     * assertCanCreateShop() check rather than bypassing it, the same
     * plan-limit enforcement admin/shops already has on web.
     */
    public function test_tenant_admin_cannot_register_a_shop_beyond_their_plans_limit(): void
    {
        [$tenant, $shop] = $this->fixture();
        $tenant->currentBillingSubscription->billingPlan->update(['shop_limit' => 1]);
        $admin = $this->tenantAdmin($tenant);

        // The fixture's own shop already fills this tenant's shop_limit=1.
        $response = $this->asUser($admin)->postJson('/api/shops', [
            'name' => 'Over The Limit Branch',
        ]);

        $response->assertStatus(422);
        $this->assertStringContainsString(
            'plan allows 1',
            $response->json('errors.billing.0'),
        );
        $this->assertDatabaseMissing('shops', ['name' => 'Over The Limit Branch']);
        $this->assertSame(1, $tenant->shops()->count());
    }

    public function test_staff_cannot_register_a_shop(): void
    {
        [$tenant] = $this->fixture();
        $staff = User::factory()->create([
            'tenant_id' => $tenant->id,
            'role' => 'tenant_staff',
            'permissions' => ['vouchers'],
            'is_active' => true,
        ]);

        $this->asUser($staff)->postJson('/api/shops', ['name' => 'Sneaky Branch'])->assertForbidden();

        $this->assertDatabaseMissing('shops', ['name' => 'Sneaky Branch']);
    }

    public function test_tenant_admin_can_register_a_staff_user_assigned_to_a_shop(): void
    {
        [$tenant, $shop] = $this->fixture();
        $admin = $this->tenantAdmin($tenant);

        $response = $this->asUser($admin)->postJson('/api/users', [
            'name' => 'Shop Clerk',
            'email' => 'clerk@example.com',
            'role' => 'tenant_staff',
            'permissions' => ['vouchers', 'payments', 'routers'],
            'shop_id' => $shop->id,
            'password' => 'a-strong-password',
        ]);

        $response->assertCreated()
            ->assertJsonPath('data.email', 'clerk@example.com')
            ->assertJsonPath('data.shop_id', $shop->id);

        $this->assertDatabaseHas('users', [
            'email' => 'clerk@example.com',
            'tenant_id' => $tenant->id,
            'shop_id' => $shop->id,
            'role' => 'tenant_staff',
        ]);
    }

    public function test_staff_cannot_list_or_register_users(): void
    {
        [$tenant] = $this->fixture();
        $staff = User::factory()->create([
            'tenant_id' => $tenant->id,
            'role' => 'tenant_staff',
            'permissions' => ['vouchers'],
            'is_active' => true,
        ]);

        $this->asUser($staff)->getJson('/api/users')->assertForbidden();
        $this->asUser($staff)->postJson('/api/users', [
            'name' => 'Sneaky', 'email' => 'sneaky@example.com', 'role' => 'tenant_staff', 'password' => 'password123',
        ])->assertForbidden();
    }

    /**
     * The actual end-to-end confirmation of the whole request: a staff
     * member registered via POST /api/users with shop_id set only ever
     * sees their own shop's vouchers, payments, and routers through the
     * real mobile API endpoints -- not just TenantAccess's own unit
     * behavior (already covered by TenantScopeTest), but the full
     * registration-to-login-to-scoped-data path.
     */
    public function test_a_shop_assigned_staff_user_only_sees_their_own_shops_data(): void
    {
        [$tenant, $ownShop, $package] = $this->fixture();
        $otherShop = Shop::create(['tenant_id' => $tenant->id, 'name' => 'Other Shop']);
        $otherPackage = Package::create([
            'shop_id' => $otherShop->id, 'name' => 'Other Plan', 'service_type' => 'hotspot', 'price' => 900,
            'currency' => 'NGN', 'limit_uptime_seconds' => 3600, 'speed_limit_profile' => '5M/5M', 'is_active' => true,
        ]);
        $admin = $this->tenantAdmin($tenant);

        $registerResponse = $this->asUser($admin)->postJson('/api/users', [
            'name' => 'Shop Clerk',
            'email' => 'clerk@example.com',
            'role' => 'tenant_staff',
            'permissions' => ['vouchers', 'payments', 'routers'],
            'shop_id' => $ownShop->id,
            'password' => 'a-strong-password',
        ])->assertCreated();

        $staff = User::find($registerResponse->json('data.id'));

        VoucherBatch::create(['shop_id' => $ownShop->id, 'package_id' => $package->id, 'name' => 'Own Batch', 'quantity' => 1]);
        VoucherBatch::create(['shop_id' => $otherShop->id, 'package_id' => $otherPackage->id, 'name' => 'Other Batch', 'quantity' => 1]);

        Payment::create(['shop_id' => $ownShop->id, 'package_id' => $package->id, 'provider' => 'voucher_cash', 'tx_ref' => 'TX-'.uniqid(), 'status' => 'successful', 'amount' => 500, 'currency' => 'NGN', 'paid_at' => now()]);
        Payment::create(['shop_id' => $otherShop->id, 'package_id' => $otherPackage->id, 'provider' => 'voucher_cash', 'tx_ref' => 'TX-'.uniqid(), 'status' => 'successful', 'amount' => 900, 'currency' => 'NGN', 'paid_at' => now()]);

        Router::create(['shop_id' => $ownShop->id, 'name' => 'Own Router', 'nas_identifier' => 'own-router', 'wireguard_internal_ip' => '10.8.0.80', 'shared_secret' => 'secret']);
        Router::create(['shop_id' => $otherShop->id, 'name' => 'Other Router', 'nas_identifier' => 'other-router', 'wireguard_internal_ip' => '10.8.0.81', 'shared_secret' => 'secret']);

        $batches = $this->asUser($staff)->getJson('/api/voucher-batches')->assertOk()->json('data');
        $this->assertCount(1, $batches);
        $this->assertSame('Own Batch', $batches[0]['name']);

        $payments = $this->asUser($staff)->getJson('/api/payments')->assertOk()->json('data');
        $this->assertCount(1, $payments);
        $this->assertSame((float) 500, (float) $payments[0]['amount']);

        $routers = $this->asUser($staff)->getJson('/api/routers')->assertOk()->json('data');
        $this->assertCount(1, $routers);
        $this->assertSame('Own Router', $routers[0]['name']);
    }

    private function asUser(User $user): static
    {
        // Laravel's Sanctum RequestGuard caches its resolved user on the
        // AuthManager instance (which persists for this whole test method,
        // not just one call) after the first successful resolution -- a
        // later request with a DIFFERENT user's bearer token would
        // otherwise still authenticate as whoever resolved first, with no
        // visible error (confirmed live while writing this test: GET
        // /api/me kept resolving as the earlier-created tenant_admin even
        // after switching to the staff user's own token). Forgetting the
        // guard forces a fresh resolution from this request's own header.
        $this->app['auth']->forgetGuards();

        $token = $user->createToken('Test Device')->plainTextToken;

        return $this->withHeader('Authorization', "Bearer {$token}");
    }

    private function tenantAdmin(Tenant $tenant): User
    {
        return User::factory()->create([
            'tenant_id' => $tenant->id,
            'role' => 'tenant_admin',
            'is_active' => true,
        ]);
    }

    private function fixture(string $tenantName = 'Demo Tenant', string $shopName = 'Demo Shop'): array
    {
        $tenant = Tenant::create(['company_name' => $tenantName, 'owner_email' => fake()->unique()->safeEmail()]);
        $plan = BillingPlan::create([
            'name' => 'Growth',
            'slug' => 'growth-'.$tenant->id,
            'monthly_price' => 10000,
            'currency' => 'NGN',
            'is_active' => true,
        ]);
        TenantBillingSubscription::create([
            'tenant_id' => $tenant->id,
            'billing_plan_id' => $plan->id,
            'status' => 'active',
            'amount' => $plan->monthly_price,
            'currency' => $plan->currency,
            'current_period_starts_at' => now(),
            'current_period_ends_at' => now()->addMonth(),
        ]);
        $shop = Shop::create(['tenant_id' => $tenant->id, 'name' => $shopName]);
        $package = Package::create([
            'shop_id' => $shop->id, 'name' => 'Home 10M', 'service_type' => 'hotspot', 'price' => 500,
            'currency' => 'NGN', 'limit_uptime_seconds' => 3600, 'speed_limit_profile' => '5M/5M', 'is_active' => true,
        ]);

        return [$tenant, $shop, $package];
    }
}
