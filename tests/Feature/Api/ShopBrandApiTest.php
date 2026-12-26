<?php

namespace Tests\Feature\Api;

use App\Models\Shop;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** Edit shop and tenant brand from the mobile app (2026-12-26). */
class ShopBrandApiTest extends TestCase
{
    use RefreshDatabase;

    private function as(User $user): static
    {
        $this->app['auth']->forgetGuards();

        return $this->withToken($user->createToken('Phone')->plainTextToken);
    }

    private function fixture(): array
    {
        $tenant = Tenant::create(['company_name' => 'Brand ISP', 'owner_email' => 'b@example.com', 'slug' => 'brand-isp']);
        $shop = Shop::create(['tenant_id' => $tenant->id, 'name' => 'Main', 'is_active' => true]);
        $admin = User::factory()->create(['tenant_id' => $tenant->id, 'role' => 'tenant_admin', 'is_active' => true]);
        $staff = User::factory()->create(['tenant_id' => $tenant->id, 'role' => 'tenant_staff', 'shop_id' => $shop->id, 'permissions' => ['vouchers'], 'is_active' => true]);

        return [$tenant, $shop, $admin, $staff];
    }

    public function test_tenant_admin_can_read_and_edit_a_shop(): void
    {
        [, $shop, $admin] = $this->fixture();

        $this->as($admin)->getJson("/api/shops/{$shop->id}/settings")->assertOk()->assertJsonPath('data.name', 'Main');

        $this->as($admin)->putJson("/api/shops/{$shop->id}", [
            'name' => 'Main Plaza',
            'location_city' => 'Kano',
            'contact_phone' => '08012345678',
            'is_active' => true,
            'collect_customer_phone' => true,
            'require_customer_phone' => true,
            'trial_enabled' => true,
            'trial_duration_minutes' => 20,
            'trial_max_uses_per_day' => 2,
            'trial_speed_limit_profile' => '2M/2M',
        ])->assertOk()->assertJsonPath('data.name', 'Main Plaza')->assertJsonPath('data.trial_duration_minutes', 20);

        $shop->refresh();
        $this->assertSame('Kano', $shop->location_city);
        $this->assertTrue((bool) $shop->require_customer_phone);
        $this->assertTrue((bool) $shop->trial_enabled);
    }

    public function test_operators_and_other_tenants_cannot_edit_a_shop(): void
    {
        [, $shop, , $staff] = $this->fixture();
        $this->as($staff)->putJson("/api/shops/{$shop->id}", ['name' => 'X', 'is_active' => true])->assertForbidden();

        $otherTenant = Tenant::create(['company_name' => 'Other', 'owner_email' => 'o@example.com']);
        $other = User::factory()->create(['tenant_id' => $otherTenant->id, 'role' => 'tenant_admin', 'is_active' => true]);
        $this->as($other)->putJson("/api/shops/{$shop->id}", ['name' => 'X', 'is_active' => true])->assertForbidden();
        $this->assertSame('Main', $shop->refresh()->name);
    }

    public function test_tenant_admin_can_edit_the_brand_with_a_logo(): void
    {
        Storage::fake('public');
        [$tenant, , $admin, $staff] = $this->fixture();

        $this->as($admin)->getJson('/api/brand')->assertOk()->assertJsonPath('data.company_name', 'Brand ISP');

        $this->as($admin)->post('/api/brand', [
            'brand_color' => '#123456',
            'public_site_tagline' => 'Fast Wi-Fi',
            'contact_email' => 'hello@example.com',
            'buy_voucher_prefix' => 'shop',
            'buy_voucher_code_length' => 8,
            'logo_image' => UploadedFile::fake()->image('logo.png', 200, 200),
        ], ['Accept' => 'application/json'])->assertOk()->assertJsonPath('data.brand_color', '#123456');

        $tenant->refresh();
        $this->assertSame('SHOP', $tenant->buy_voucher_prefix);
        $this->assertNotNull($tenant->logo_image_path);
        Storage::disk('public')->assertExists($tenant->logo_image_path);

        $this->as($staff)->getJson('/api/brand')->assertForbidden();
    }
}
