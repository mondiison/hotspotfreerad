<?php

namespace Tests\Feature;

use App\Models\Tenant;
use App\Models\User;
use App\Support\NavGroups;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Web redesign (2026-12-26): the "Try the new look" switch and the app shell. */
class NewLookTest extends TestCase
{
    use RefreshDatabase;

    private function admin(bool $newUi = true): User
    {
        $tenant = Tenant::create(['company_name' => 'Look ISP', 'owner_email' => 'l@example.com', 'brand_color' => '#123456']);

        return User::factory()->create(['tenant_id' => $tenant->id, 'role' => 'tenant_admin', 'is_active' => true, 'new_ui' => $newUi]);
    }

    public function test_the_switch_flips_the_look_and_returns_to_the_page(): void
    {
        $admin = $this->admin(newUi: false);

        $this->actingAs($admin)->from(route('admin.vouchers.index'))
            ->post(route('look.toggle'))
            ->assertRedirect(route('admin.vouchers.index'));
        $this->assertTrue($admin->refresh()->new_ui);

        $this->actingAs($admin)->post(route('look.toggle'));
        $this->assertFalse($admin->refresh()->new_ui);
    }

    public function test_new_look_uses_the_app_shell_with_the_brand_colour(): void
    {
        $this->actingAs($this->admin())->get(route('admin.dashboard'))
            ->assertOk()
            ->assertSee('ui-v2', false)
            ->assertSee('--brand: #123456', false)
            ->assertSee('Back to the classic look');
    }

    public function test_classic_look_stays_the_default(): void
    {
        $this->actingAs($this->admin(newUi: false))->get(route('admin.dashboard'))
            ->assertOk()
            ->assertDontSee('ui-v2', false)
            ->assertSee('Try the new look');
    }

    public function test_operators_only_see_tabs_they_can_open(): void
    {
        $tenant = Tenant::create(['company_name' => 'Ops ISP', 'owner_email' => 'o@example.com']);
        $staff = User::factory()->create(['tenant_id' => $tenant->id, 'role' => 'tenant_staff', 'permissions' => ['vouchers'], 'is_active' => true, 'new_ui' => true]);

        $this->actingAs($staff)->get(route('admin.vouchers.index'))
            ->assertOk()
            ->assertSee(route('admin.vouchers.index'), false)
            ->assertDontSee(route('admin.routers.index'), false);
    }

    /** The parity guarantee: every page a tenant admin can reach still opens in the new look. */
    public function test_every_page_opens_in_the_new_look(): void
    {
        $admin = $this->admin();
        $routes = collect(NavGroups::visibleSettingsGroups($admin))
            ->flatMap(fn (array $group) => collect($group['links'])->pluck('route'))
            ->merge(['admin.dashboard', 'admin.vouchers.index', 'admin.packages.index', 'admin.routers.index', 'admin.settings.index', 'admin.profile.edit'])
            ->unique();

        foreach ($routes as $route) {
            $response = $this->actingAs($admin)->get(route($route));
            $this->assertContains($response->status(), [200, 302], "{$route} answered {$response->status()} in the new look");
            if ($response->status() === 200) {
                $this->assertStringContainsString('ui-v2', $response->getContent(), "{$route} isn't in the new frame");
            }
        }
    }
}
