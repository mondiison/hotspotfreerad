<?php

namespace Tests\Feature;

use App\Models\BillingPlan;
use App\Models\Package;
use App\Models\Router;
use App\Models\Shop;
use App\Models\Tenant;
use App\Models\TenantBillingSubscription;
use App\Models\User;
use App\Support\BillingPlanLimits;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class BillingPlanLimitTest extends TestCase
{
    use RefreshDatabase;

    public function test_tenant_admin_needs_active_platform_subscription_to_create_shop(): void
    {
        $tenant = $this->tenant();
        $user = $this->tenantAdmin($tenant);

        $this->actingAs($user)
            ->post(route('admin.shops.store'), [
                'tenant_id' => $tenant->id,
                'name' => 'Second Shop',
                'is_active' => 1,
            ])
            ->assertSessionHasErrors('billing');

        $this->assertDatabaseMissing('shops', [
            'name' => 'Second Shop',
        ]);
    }

    public function test_shop_limit_blocks_tenant_admin_from_adding_more_shops(): void
    {
        $tenant = $this->tenant();
        $this->subscribeTenant($tenant, ['shop_limit' => 1]);
        Shop::create([
            'tenant_id' => $tenant->id,
            'name' => 'Existing Shop',
        ]);
        $user = $this->tenantAdmin($tenant);

        $this->actingAs($user)
            ->post(route('admin.shops.store'), [
                'tenant_id' => $tenant->id,
                'name' => 'Blocked Shop',
                'is_active' => 1,
            ])
            ->assertSessionHasErrors('billing');

        $this->assertDatabaseMissing('shops', [
            'name' => 'Blocked Shop',
        ]);
    }

    public function test_router_limit_blocks_tenant_admin_from_adding_more_routers(): void
    {
        $tenant = $this->tenant();
        $this->subscribeTenant($tenant, ['router_limit' => 1]);
        $shop = Shop::create([
            'tenant_id' => $tenant->id,
            'name' => 'Main Shop',
        ]);
        Router::create([
            'shop_id' => $shop->id,
            'name' => 'Existing Router',
            'nas_identifier' => 'existing-router',
            'wireguard_internal_ip' => '10.8.0.10',
            'shared_secret' => 'radius-secret',
        ]);
        $user = $this->tenantAdmin($tenant);

        $this->actingAs($user)
            ->post(route('admin.routers.store'), [
                'shop_id' => $shop->id,
                'name' => 'Blocked Router',
                'nas_identifier' => 'blocked-router',
                'wireguard_internal_ip' => '10.8.0.11',
                'shared_secret' => 'radius-secret',
            ])
            ->assertSessionHasErrors('billing');

        $this->assertDatabaseMissing('routers', [
            'nas_identifier' => 'blocked-router',
        ]);
    }

    public function test_package_limit_blocks_tenant_admin_from_adding_more_packages(): void
    {
        $tenant = $this->tenant();
        $this->subscribeTenant($tenant, ['package_limit' => 1]);
        $shop = Shop::create([
            'tenant_id' => $tenant->id,
            'name' => 'Main Shop',
        ]);
        Package::create([
            'shop_id' => $shop->id,
            'name' => 'Existing Plan',
            'price' => 500,
            'currency' => 'NGN',
            'limit_uptime_seconds' => 3600,
            'speed_limit_profile' => '5M/5M',
            'is_active' => true,
        ]);
        $user = $this->tenantAdmin($tenant);

        $this->actingAs($user)
            ->post(route('admin.packages.store'), [
                'shop_id' => $shop->id,
                'name' => 'Blocked Plan',
                'price' => 500,
                'currency' => 'NGN',
                'limit_uptime_seconds' => 3600,
                'speed_limit_profile' => '5M/5M',
                'is_active' => 1,
            ])
            ->assertSessionHasErrors('billing');

        $this->assertDatabaseMissing('packages', [
            'name' => 'Blocked Plan',
        ]);
    }

    public function test_create_forms_show_tenant_billing_allowance(): void
    {
        $tenant = $this->tenant();
        $this->subscribeTenant($tenant, [
            'shop_limit' => 2,
            'router_limit' => 3,
            'package_limit' => 4,
        ]);
        $shop = Shop::create([
            'tenant_id' => $tenant->id,
            'name' => 'Main Shop',
        ]);
        Router::create([
            'shop_id' => $shop->id,
            'name' => 'Main Router',
            'nas_identifier' => 'main-router',
            'wireguard_internal_ip' => '10.8.0.10',
            'shared_secret' => 'radius-secret',
        ]);
        Package::create([
            'shop_id' => $shop->id,
            'name' => 'Daily Plan',
            'price' => 500,
            'currency' => 'NGN',
            'limit_uptime_seconds' => 3600,
            'speed_limit_profile' => '5M/5M',
            'is_active' => true,
        ]);
        $user = $this->tenantAdmin($tenant);

        $this->actingAs($user)
            ->get(route('admin.shops.create'))
            ->assertOk()
            ->assertSee('Platform allowance')
            ->assertSee('1 locations')
            ->assertSee('2')
            ->assertSee('You can add this item under the current platform plan.');

        // admin.routers.create redirects into the Livewire wizard on the routers index
        // page now (see RoutersWizardTest for the billing-allowance banner assertion
        // inside that flyout) instead of rendering its own full page.
        $this->actingAs($user)
            ->get(route('admin.routers.create'))
            ->assertRedirect(route('admin.routers.index', ['open' => 'create']));

        $this->actingAs($user)
            ->get(route('admin.packages.create'))
            ->assertOk()
            ->assertSee('Platform allowance')
            ->assertSee('1 packages')
            ->assertSee('4');
    }

    public function test_assert_can_enable_wallet_throws_without_a_subscription(): void
    {
        $tenant = $this->tenant();
        $user = $this->tenantAdmin($tenant);

        $this->expectException(ValidationException::class);

        BillingPlanLimits::assertCanEnableWallet($user);
    }

    public function test_assert_can_enable_wallet_throws_when_the_plan_does_not_support_it(): void
    {
        $tenant = $this->tenant();
        $this->subscribeTenant($tenant, ['supports_wallet' => false]);
        $user = $this->tenantAdmin($tenant);

        $this->expectException(ValidationException::class);

        BillingPlanLimits::assertCanEnableWallet($user);
    }

    public function test_assert_can_enable_wallet_passes_for_an_eligible_active_subscription(): void
    {
        $tenant = $this->tenant();
        $this->subscribeTenant($tenant, ['supports_wallet' => true, 'wallet_commission_rate' => 5]);
        $user = $this->tenantAdmin($tenant);

        BillingPlanLimits::assertCanEnableWallet($user);

        $this->assertTrue(true);
    }

    public function test_assert_can_enable_wallet_is_a_no_op_for_super_admin(): void
    {
        $user = User::factory()->create(['role' => 'super_admin', 'is_active' => true]);

        BillingPlanLimits::assertCanEnableWallet($user);

        $this->assertTrue(true);
    }

    public function test_plan_supports_feature_is_true_by_default(): void
    {
        $tenant = $this->tenant();
        $this->subscribeTenant($tenant);
        $user = $this->tenantAdmin($tenant);

        $this->assertTrue(BillingPlanLimits::planSupportsFeature($user, 'pos'));
        $this->assertTrue(BillingPlanLimits::planSupportsFeature($user, 'lan'));
        $this->assertTrue(BillingPlanLimits::planSupportsFeature($user, 'staff_wifi'));
        $this->assertTrue(BillingPlanLimits::planSupportsFeature($user, 'pppoe'));
    }

    public function test_plan_supports_feature_is_false_when_the_plan_restricts_it(): void
    {
        $tenant = $this->tenant();
        $this->subscribeTenant($tenant, ['supports_pos' => false]);
        $user = $this->tenantAdmin($tenant);

        $this->assertFalse(BillingPlanLimits::planSupportsFeature($user, 'pos'));
        $this->assertTrue(BillingPlanLimits::planSupportsFeature($user, 'lan'));
    }

    public function test_plan_supports_feature_is_false_with_no_active_subscription(): void
    {
        $tenant = $this->tenant();
        $user = $this->tenantAdmin($tenant);

        $this->assertFalse(BillingPlanLimits::planSupportsFeature($user, 'pos'));
    }

    public function test_plan_supports_feature_is_always_true_for_super_admin(): void
    {
        $user = User::factory()->create(['role' => 'super_admin', 'is_active' => true]);

        $this->assertTrue(BillingPlanLimits::planSupportsFeature($user, 'pos'));
    }

    public function test_assert_can_enable_feature_throws_when_the_plan_restricts_it(): void
    {
        $tenant = $this->tenant();
        $this->subscribeTenant($tenant, ['supports_staff_wifi' => false]);
        $user = $this->tenantAdmin($tenant);

        $this->expectException(ValidationException::class);

        BillingPlanLimits::assertCanEnableFeature($user, 'staff_wifi', 'the Staff/Management Wi-Fi network');
    }

    public function test_assert_can_enable_feature_passes_when_the_plan_allows_it(): void
    {
        $tenant = $this->tenant();
        $this->subscribeTenant($tenant, ['supports_staff_wifi' => true]);
        $user = $this->tenantAdmin($tenant);

        BillingPlanLimits::assertCanEnableFeature($user, 'staff_wifi', 'the Staff/Management Wi-Fi network');

        $this->assertTrue(true);
    }

    public function test_router_wizard_blocks_enabling_a_plan_restricted_feature_on_create(): void
    {
        $tenant = $this->tenant();
        $this->subscribeTenant($tenant, ['supports_pos' => false]);
        $shop = Shop::create(['tenant_id' => $tenant->id, 'name' => 'Main Shop']);
        $user = $this->tenantAdmin($tenant);

        $this->actingAs($user)
            ->post(route('admin.routers.store'), [
                'shop_id' => $shop->id,
                'name' => 'New Router',
                'nas_identifier' => 'router-1',
                'wireguard_internal_ip' => '10.8.0.50',
                'shared_secret' => 'testsecret123',
                'provisioning_settings' => ['enable_pos' => '1'],
            ])
            ->assertSessionHasErrors('billing');

        $this->assertDatabaseMissing('routers', ['name' => 'New Router']);
    }

    public function test_router_update_allows_resaving_an_already_enabled_feature_after_plan_downgrade(): void
    {
        $tenant = $this->tenant();
        $this->subscribeTenant($tenant, ['supports_pos' => true]);
        $shop = Shop::create(['tenant_id' => $tenant->id, 'name' => 'Main Shop']);
        $user = $this->tenantAdmin($tenant);

        $router = Router::create([
            'shop_id' => $shop->id,
            'name' => 'Existing Router',
            'nas_identifier' => 'router-2',
            'wireguard_internal_ip' => '10.8.0.51',
            'shared_secret' => 'testsecret123',
            'provisioning_settings' => ['enable_pos' => true],
        ]);

        // Plan downgraded after the router already had POS enabled.
        $router->shop->tenant->currentBillingSubscription->billingPlan->update(['supports_pos' => false]);

        $this->actingAs($user)
            ->put(route('admin.routers.update', $router), [
                'shop_id' => $shop->id,
                'name' => 'Existing Router Renamed',
                'nas_identifier' => 'router-2',
                'wireguard_internal_ip' => '10.8.0.51',
                'shared_secret' => 'testsecret123',
                'provisioning_settings' => ['enable_pos' => '1'],
            ])
            ->assertSessionDoesntHaveErrors('billing');

        $this->assertDatabaseHas('routers', ['id' => $router->id, 'name' => 'Existing Router Renamed']);
    }

    private function tenant(): Tenant
    {
        return Tenant::create([
            'company_name' => fake()->unique()->company(),
            'owner_email' => fake()->unique()->safeEmail(),
        ]);
    }

    private function tenantAdmin(Tenant $tenant): User
    {
        return User::factory()->create([
            'tenant_id' => $tenant->id,
            'role' => 'tenant_admin',
            'is_active' => true,
        ]);
    }

    private function subscribeTenant(Tenant $tenant, array $limits = []): TenantBillingSubscription
    {
        $plan = BillingPlan::create([
            'name' => 'Limited',
            'slug' => 'limited-'.$tenant->id,
            'monthly_price' => 10000,
            'currency' => 'NGN',
            'shop_limit' => $limits['shop_limit'] ?? null,
            'router_limit' => $limits['router_limit'] ?? null,
            'package_limit' => $limits['package_limit'] ?? null,
            'supports_wallet' => $limits['supports_wallet'] ?? false,
            'wallet_commission_rate' => $limits['wallet_commission_rate'] ?? null,
            'supports_lan' => $limits['supports_lan'] ?? true,
            'supports_staff_wifi' => $limits['supports_staff_wifi'] ?? true,
            'supports_pos' => $limits['supports_pos'] ?? true,
            'supports_pppoe' => $limits['supports_pppoe'] ?? true,
            'is_active' => true,
        ]);

        return TenantBillingSubscription::create([
            'tenant_id' => $tenant->id,
            'billing_plan_id' => $plan->id,
            'status' => 'active',
            'amount' => $plan->monthly_price,
            'currency' => $plan->currency,
            'current_period_starts_at' => now(),
            'current_period_ends_at' => now()->addMonth(),
        ]);
    }
}
