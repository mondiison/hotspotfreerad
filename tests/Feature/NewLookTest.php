<?php

namespace Tests\Feature;

use App\Livewire\Admin\PackagesIndex;
use App\Models\Client;
use App\Models\ClientBillingPlan;
use App\Models\ClientBillingSubscription;
use App\Models\Router;
use App\Models\Shop;
use App\Models\Tenant;
use App\Models\User;
use App\Support\AppShell;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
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

    public function test_classic_look_is_still_available(): void
    {
        $this->actingAs($this->admin(newUi: false))->get(route('admin.dashboard'))
            ->assertOk()
            ->assertDontSee('ui-v2', false)
            ->assertSee('Try the new look');
    }

    public function test_new_users_start_on_the_new_look(): void
    {
        // 2026-12-27 sign-off: the column default is now on.
        $user = User::create(['name' => 'Fresh', 'email' => 'fresh@example.com', 'password' => 'secret-password', 'role' => 'tenant_admin', 'is_active' => true]);

        $this->assertTrue($user->refresh()->new_ui);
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

    public function test_new_home_shows_greeting_tiles_and_quick_actions(): void
    {
        $admin = $this->admin();
        $shop = Shop::create(['tenant_id' => $admin->tenant_id, 'name' => 'Main']);
        Router::create(['shop_id' => $shop->id, 'name' => 'Plaza R1', 'nas_identifier' => 'look-r1', 'wireguard_internal_ip' => '10.8.0.60', 'shared_secret' => 's']);

        $this->actingAs($admin)->get(route('admin.dashboard'))
            ->assertOk()
            ->assertSee('Needs your attention')
            ->assertSee('Sales this month')
            ->assertSee('1 router(s) offline')
            ->assertSee('New voucher batch')
            ->assertSee('Plaza R1')
            ->assertSee('See the full dashboard');

        // The full classic dashboard is still one tap away, inside the new frame.
        $this->actingAs($admin)->get(route('admin.dashboard', ['view' => 'full']))
            ->assertOk()
            ->assertSee('ui-v2', false)
            ->assertDontSee('Needs your attention');
    }

    public function test_new_home_hides_routers_from_operators_without_access(): void
    {
        $tenant = Tenant::create(['company_name' => 'Ops2 ISP', 'owner_email' => 'o2@example.com']);
        $staff = User::factory()->create(['tenant_id' => $tenant->id, 'role' => 'tenant_staff', 'permissions' => ['vouchers'], 'is_active' => true, 'new_ui' => true]);

        $this->actingAs($staff)->get(route('admin.dashboard'))
            ->assertOk()
            ->assertDontSee(route('admin.routers.index'), false)
            ->assertDontSee('Add router');
    }

    public function test_quick_action_opens_the_create_form(): void
    {
        Livewire::withQueryParams(['open' => 'create'])
            ->actingAs($this->admin())
            ->test(PackagesIndex::class)
            ->assertSet('showFormModal', true);
    }

    public function test_more_lists_pages_that_used_to_be_main_menu_items(): void
    {
        $this->actingAs($this->admin())->get(route('admin.settings.index'))
            ->assertOk()
            ->assertSee(route('admin.payments.index'), false)
            ->assertSee(route('admin.subscriptions.index'), false)
            ->assertSee(route('admin.wallet.index'), false)
            ->assertSee(route('admin.profile.edit'), false);
    }

    public function test_client_portal_uses_the_new_look_too(): void
    {
        $tenant = Tenant::create(['company_name' => 'Reseller Host', 'owner_email' => 'r@example.com']);
        $plan = ClientBillingPlan::create(['name' => 'Standard', 'price' => 5000, 'currency' => 'NGN', 'is_active' => true]);
        $client = Client::create(['tenant_id' => $tenant->id, 'name' => 'Downtown Reseller', 'is_active' => true]);
        ClientBillingSubscription::create([
            'client_id' => $client->id, 'client_billing_plan_id' => $plan->id, 'status' => 'trialing',
            'amount' => 5000, 'currency' => 'NGN', 'trial_ends_at' => now()->addDays(14),
        ]);
        $user = User::factory()->create(['tenant_id' => $tenant->id, 'client_id' => $client->id, 'role' => 'client', 'is_active' => true, 'new_ui' => true]);

        foreach (['client.dashboard', 'client.vouchers.index', 'client.packages.index', 'client.more', 'client.reports.index', 'client.branding.index', 'client.billing.index', 'client.support.index'] as $route) {
            $response = $this->actingAs($user)->get(route($route));
            $response->assertOk();
            $this->assertStringContainsString('ui-v2', $response->getContent(), "{$route} isn't in the new frame");
        }

        $user->forceFill(['new_ui' => false])->save();
        $this->actingAs($user)->get(route('client.dashboard'))->assertOk()->assertDontSee('ui-v2', false)->assertSee('Try the new look');
    }

    /** The parity guarantee: every page a tenant admin can reach still opens in the new look. */
    public function test_every_page_opens_in_the_new_look(): void
    {
        $admin = $this->admin();
        $routes = collect(AppShell::moreGroups($admin))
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
