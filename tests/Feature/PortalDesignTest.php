<?php

namespace Tests\Feature;

use App\Livewire\Admin\HotspotTemplateEditor;
use App\Models\BillingPlan;
use App\Models\Package;
use App\Models\Router;
use App\Models\Shop;
use App\Models\Tenant;
use App\Models\TenantBillingSubscription;
use App\Models\User;
use App\Support\PortalDesign;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;

/** Phase 3 (2026-12-18): structured portal design editor. */
class PortalDesignTest extends TestCase
{
    use RefreshDatabase;

    private function fixture(bool $customization = true): array
    {
        $tenant = Tenant::create(['company_name' => 'Design ISP', 'owner_email' => 'd@example.com']);
        $shop = Shop::create(['tenant_id' => $tenant->id, 'name' => 'Design Shop']);
        $router = Router::create(['shop_id' => $shop->id, 'name' => 'R', 'nas_identifier' => 'design-router', 'wireguard_internal_ip' => '10.8.0.77', 'shared_secret' => 's']);
        Package::create(['shop_id' => $shop->id, 'name' => 'One Hour', 'price' => 200, 'currency' => 'NGN', 'limit_uptime_seconds' => 3600, 'speed_limit_profile' => '5M/5M', 'is_active' => true]);
        $plan = BillingPlan::create(['name' => 'P', 'slug' => 'p-'.$tenant->id, 'monthly_price' => 1000, 'currency' => 'NGN', 'is_active' => true, 'supports_portal_customization' => $customization]);
        TenantBillingSubscription::create(['tenant_id' => $tenant->id, 'billing_plan_id' => $plan->id, 'status' => 'active', 'amount' => 1000, 'currency' => 'NGN', 'current_period_starts_at' => now(), 'current_period_ends_at' => now()->addMonth()]);
        $admin = User::factory()->create(['tenant_id' => $tenant->id, 'role' => 'tenant_admin', 'is_active' => true]);

        return [$tenant, $shop, $router, $admin];
    }

    private function portal(Router $router)
    {
        return $this->get('/hotspot/portal?mac=AA:BB:CC:DD:EE:01&nasid='.$router->nas_identifier);
    }

    public function test_saved_design_is_applied_to_the_portal(): void
    {
        [, $shop, $router, $admin] = $this->fixture();

        Livewire::actingAs($admin)
            ->test(HotspotTemplateEditor::class, ['shopId' => $shop->id])
            ->set('design.heading', 'Welcome to Mama Put Wi-Fi')
            ->set('design.accent_color', '#FF5500')
            ->set('design.card_style', 'glass')
            ->set('design.voucher_position', 'bottom')
            ->set('design.font', 'serif')
            ->call('saveDesign')
            ->assertHasNoErrors();
        auth()->logout();

        $html = $this->portal($router)->assertOk()->assertSee('Welcome to Mama Put Wi-Fi')->getContent();
        $this->assertStringContainsString('--brand: #ff5500', $html);
        $this->assertStringContainsString('backdrop-blur-md', $html);
        $this->assertStringContainsString('Georgia', $html);
        // Voucher box moved below the plans.
        $this->assertLessThan(strpos($html, 'Have a voucher?'), strpos($html, 'One Hour'));
    }

    public function test_only_safe_values_are_accepted(): void
    {
        [, $shop, , $admin] = $this->fixture();
        $token = $admin->createToken('t')->plainTextToken;

        $this->withToken($token)
            ->postJson("/api/shops/{$shop->id}/hotspot-template/design", [
                'overlay' => 50, 'card_style' => 'solid', 'font' => 'default', 'voucher_position' => 'top',
                'accent_color' => 'red;}</style><script>alert(1)</script>',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('accent_color');

        $this->withToken($token)
            ->postJson("/api/shops/{$shop->id}/hotspot-template/design", [
                'overlay' => 50, 'card_style' => 'neon', 'font' => 'comic', 'voucher_position' => 'top',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['card_style', 'font']);
    }

    public function test_background_is_resized_to_webp_and_shown_with_an_overlay(): void
    {
        Storage::fake('public');
        [, $shop, $router, $admin] = $this->fixture();
        $token = $admin->createToken('t')->plainTextToken;

        $this->withToken($token)
            ->post("/api/shops/{$shop->id}/hotspot-template/background", [
                'background' => UploadedFile::fake()->image('cafe.jpg', 3000, 2000),
            ], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('design.background_url', fn ($url) => str_ends_with((string) $url, '.webp'));

        $path = PortalDesign::for($shop->fresh())['background_path'];
        Storage::disk('public')->assertExists($path);
        [$width] = getimagesizefromstring(Storage::disk('public')->get($path));
        $this->assertSame(1600, $width);

        $this->portal($router)->assertOk()->assertSee($path);
    }

    public function test_a_plan_without_customization_cannot_save_and_the_portal_falls_back(): void
    {
        [, $shop, $router, $admin] = $this->fixture(customization: false);
        $shop->update(['portal_settings' => ['heading' => 'Old custom heading'] + PortalDesign::defaults()]);
        $token = $admin->createToken('t')->plainTextToken;

        $this->withToken($token)
            ->postJson("/api/shops/{$shop->id}/hotspot-template/design", [
                'overlay' => 50, 'card_style' => 'glass', 'font' => 'default', 'voucher_position' => 'top',
            ])
            ->assertStatus(422);

        $this->portal($router)->assertOk()
            ->assertDontSee('Old custom heading')
            ->assertSee('Choose internet access');
    }

    public function test_voucher_box_stays_visible_when_online_payments_are_off(): void
    {
        [$tenant, $shop, $router] = $this->fixture();
        $shop->update(['portal_settings' => ['show_voucher_box' => false] + PortalDesign::defaults()]);

        $this->portal($router)->assertOk()->assertDontSee('Have a voucher?');

        $tenant->update(['online_payments_enabled' => false]);
        $this->portal($router)->assertOk()->assertSee('Have a voucher?');
    }
}
