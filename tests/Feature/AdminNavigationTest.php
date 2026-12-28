<?php

namespace Tests\Feature;

use App\Models\Router;
use App\Models\Shop;
use App\Models\Tenant;
use App\Models\User;
use App\Support\NavGroups;
use App\Support\StaffPermissions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdminNavigationTest extends TestCase
{
    use RefreshDatabase;

    private function makeTenant(): Tenant
    {
        return Tenant::create([
            'company_name' => 'Nav Test ISP',
            'owner_email' => 'nav-owner@example.com',
        ]);
    }

    /**
     * 2026-12-26: every Settings link a tenant admin is shown must actually
     * open for them. "Client Plans" used to be listed for tenant admins but
     * answered 403, since the page is super-admin only.
     */
    public function test_every_settings_link_shown_to_a_tenant_admin_opens(): void
    {
        $tenant = $this->makeTenant();
        $admin = User::factory()->create(['tenant_id' => $tenant->id, 'role' => 'tenant_admin', 'is_active' => true]);

        $links = collect(NavGroups::visibleSettingsGroups($admin))->flatMap(fn (array $group) => $group['links']);
        $this->assertNotContains('admin.client-billing-plans.index', $links->pluck('route'));

        foreach ($links as $link) {
            $status = $this->actingAs($admin)->get(route($link['route']))->status();
            $this->assertNotSame(403, $status, $link['label'].' is shown to tenant admins but forbidden');
        }
    }

    public function test_routers_list_hides_the_super_admin_only_script_button(): void
    {
        $tenant = $this->makeTenant();
        $shop = Shop::create(['tenant_id' => $tenant->id, 'name' => 'Main']);
        $router = Router::create(['shop_id' => $shop->id, 'name' => 'R1', 'nas_identifier' => 'r1-nav', 'wireguard_internal_ip' => '10.8.0.40', 'shared_secret' => 's']);
        $admin = User::factory()->create(['tenant_id' => $tenant->id, 'role' => 'tenant_admin', 'is_active' => true]);

        $this->actingAs($admin)->get(route('admin.routers.index'))->assertOk()->assertDontSee(route('admin.routers.show', $router));

        $superAdmin = User::factory()->create(['role' => 'super_admin', 'tenant_id' => null, 'is_active' => true]);
        $this->actingAs($superAdmin)->get(route('admin.routers.index'))->assertSee(route('admin.routers.show', $router));
    }

    public function test_settings_landing_page_is_reachable_by_every_role(): void
    {
        $tenant = $this->makeTenant();

        $admin = User::factory()->create(['tenant_id' => $tenant->id, 'role' => 'tenant_admin', 'is_active' => true]);
        $this->actingAs($admin)->get(route('admin.settings.index'))->assertOk();

        $staff = User::factory()->create([
            'tenant_id' => $tenant->id,
            'role' => 'tenant_staff',
            'permissions' => [],
            'is_active' => true,
        ]);
        $this->actingAs($staff)->get(route('admin.settings.index'))->assertOk();

        $superAdmin = User::factory()->create(['role' => 'super_admin', 'tenant_id' => null, 'is_active' => true]);
        $this->actingAs($superAdmin)->get(route('admin.settings.index'))->assertOk();
    }

    public function test_access_tab_strip_only_shows_the_tabs_staff_can_reach(): void
    {
        $tenant = $this->makeTenant();
        $staff = User::factory()->create([
            'tenant_id' => $tenant->id,
            'role' => 'tenant_staff',
            'permissions' => [StaffPermissions::POS],
            'is_active' => true,
        ]);

        $response = $this->actingAs($staff)->get(route('admin.pos-devices.index'));

        $response->assertOk();
        $response->assertSee('POS');
        // The tab link itself (the site footer mentions PPPoE in plain text).
        $response->assertDontSee('href="'.route('admin.pppoe-subscribers.index').'"', false);
        $response->assertDontSee('Staff &amp; Mgmt Wi-Fi', false);
    }

    public function test_staff_without_pos_permission_is_forbidden_from_the_pos_tab(): void
    {
        $tenant = $this->makeTenant();
        $staff = User::factory()->create([
            'tenant_id' => $tenant->id,
            'role' => 'tenant_staff',
            'permissions' => [StaffPermissions::VOUCHERS],
            'is_active' => true,
        ]);

        $this->actingAs($staff)->get(route('admin.pos-devices.index'))->assertForbidden();
    }
}
