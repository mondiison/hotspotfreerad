<?php

namespace Tests\Feature;

use App\Models\Package;
use App\Models\Router;
use App\Models\Shop;
use App\Models\Tenant;
use App\Models\User;
use App\Support\TenantAccess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class TenantScopeTest extends TestCase
{
    use RefreshDatabase;

    public function test_tenant_admin_cannot_access_tenant_management(): void
    {
        $tenant = Tenant::create([
            'company_name' => 'Tenant One',
            'owner_email' => 'one@example.com',
        ]);

        $user = User::factory()->create([
            'tenant_id' => $tenant->id,
            'role' => 'tenant_admin',
            'is_active' => true,
        ]);

        $this->actingAs($user)
            ->get(route('admin.tenants.index'))
            ->assertForbidden();
    }

    public function test_tenant_admin_only_sees_their_shops(): void
    {
        [$tenantOne, $tenantTwo] = $this->tenants();
        $ownShop = $this->shop($tenantOne, 'Own Shop');
        $otherShop = $this->shop($tenantTwo, 'Other Shop');

        $user = User::factory()->create([
            'tenant_id' => $tenantOne->id,
            'role' => 'tenant_admin',
            'is_active' => true,
        ]);

        $this->actingAs($user)
            ->get(route('admin.shops.index'))
            ->assertOk()
            ->assertSee($ownShop->name)
            ->assertDontSee($otherShop->name);
    }

    public function test_tenant_admin_cannot_access_another_tenants_router(): void
    {
        [$tenantOne, $tenantTwo] = $this->tenants();
        $router = Router::create([
            'shop_id' => $this->shop($tenantTwo, 'Other Shop')->id,
            'name' => 'Other Router',
            'nas_identifier' => 'other-router',
            'wireguard_internal_ip' => '10.8.0.20',
            'shared_secret' => 'radius-secret',
        ]);

        $user = User::factory()->create([
            'tenant_id' => $tenantOne->id,
            'role' => 'tenant_admin',
            'is_active' => true,
        ]);

        $this->actingAs($user)
            ->get(route('admin.routers.show', $router))
            ->assertForbidden();
    }

    public function test_tenant_admin_cannot_create_package_for_another_tenants_shop(): void
    {
        [$tenantOne, $tenantTwo] = $this->tenants();
        $otherShop = $this->shop($tenantTwo, 'Other Shop');

        $user = User::factory()->create([
            'tenant_id' => $tenantOne->id,
            'role' => 'tenant_admin',
            'is_active' => true,
        ]);

        $this->actingAs($user)
            ->post(route('admin.packages.store'), [
                'shop_id' => $otherShop->id,
                'name' => 'Blocked Plan',
                'price' => 500,
                'currency' => 'NGN',
                'limit_uptime_seconds' => 3600,
                'speed_limit_profile' => '5M/5M',
                'is_active' => 1,
            ])
            ->assertSessionHasErrors('shop_id');

        $this->assertDatabaseMissing('packages', [
            'name' => 'Blocked Plan',
        ]);
    }

    public function test_tenant_admin_only_sees_their_packages(): void
    {
        [$tenantOne, $tenantTwo] = $this->tenants();
        $ownPackage = $this->package($this->shop($tenantOne, 'Own Shop'), 'Own Plan');
        $otherPackage = $this->package($this->shop($tenantTwo, 'Other Shop'), 'Other Plan');

        $user = User::factory()->create([
            'tenant_id' => $tenantOne->id,
            'role' => 'tenant_admin',
            'is_active' => true,
        ]);

        $this->actingAs($user)
            ->get(route('admin.packages.index'))
            ->assertOk()
            ->assertSee($ownPackage->name)
            ->assertDontSee($otherPackage->name);
    }

    public function test_shop_scoped_staff_only_sees_their_assigned_shop(): void
    {
        [$tenant] = $this->tenants();
        $ownShop = $this->shop($tenant, 'Own Shop');
        $otherShop = $this->shop($tenant, 'Other Shop In Same Tenant');

        $user = User::factory()->create([
            'tenant_id' => $tenant->id,
            'shop_id' => $ownShop->id,
            'role' => 'tenant_staff',
            'permissions' => ['vouchers'],
            'is_active' => true,
        ]);

        $visibleShopIds = TenantAccess::scopeShops(Shop::query(), $user)->pluck('id')->all();

        $this->assertSame([$ownShop->id], $visibleShopIds);
        $this->assertNotContains($otherShop->id, $visibleShopIds);
    }

    public function test_shop_scoped_staff_cannot_act_on_a_different_shop_in_the_same_tenant(): void
    {
        [$tenant] = $this->tenants();
        $ownShop = $this->shop($tenant, 'Own Shop');
        $otherShop = $this->shop($tenant, 'Other Shop In Same Tenant');
        $otherPackage = $this->package($otherShop, 'Other Shop Plan');

        $user = User::factory()->create([
            'tenant_id' => $tenant->id,
            'shop_id' => $ownShop->id,
            'role' => 'tenant_staff',
            'permissions' => ['packages'],
            'is_active' => true,
        ]);

        $visiblePackageIds = TenantAccess::scopePackages(Package::query(), $user)->pluck('id')->all();

        $this->assertNotContains($otherPackage->id, $visiblePackageIds);

        $this->expectException(HttpException::class);
        TenantAccess::assertShop($otherShop, $user);
    }

    public function test_unrestricted_staff_still_sees_every_shop_in_the_tenant(): void
    {
        [$tenant] = $this->tenants();
        $firstShop = $this->shop($tenant, 'First Shop');
        $secondShop = $this->shop($tenant, 'Second Shop');

        $user = User::factory()->create([
            'tenant_id' => $tenant->id,
            'shop_id' => null,
            'role' => 'tenant_staff',
            'permissions' => ['vouchers'],
            'is_active' => true,
        ]);

        $visibleShopIds = TenantAccess::scopeShops(Shop::query(), $user)->pluck('id')->all();

        $this->assertContains($firstShop->id, $visibleShopIds);
        $this->assertContains($secondShop->id, $visibleShopIds);
    }

    private function tenants(): array
    {
        return [
            Tenant::create([
                'company_name' => 'Tenant One',
                'owner_email' => 'one@example.com',
            ]),
            Tenant::create([
                'company_name' => 'Tenant Two',
                'owner_email' => 'two@example.com',
            ]),
        ];
    }

    private function shop(Tenant $tenant, string $name): Shop
    {
        return Shop::create([
            'tenant_id' => $tenant->id,
            'name' => $name,
        ]);
    }

    private function package(Shop $shop, string $name): Package
    {
        return Package::create([
            'shop_id' => $shop->id,
            'name' => $name,
            'price' => 500,
            'currency' => 'NGN',
            'limit_uptime_seconds' => 3600,
            'speed_limit_profile' => '5M/5M',
            'is_active' => true,
        ]);
    }
}
