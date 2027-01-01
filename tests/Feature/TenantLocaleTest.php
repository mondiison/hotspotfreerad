<?php

namespace Tests\Feature;

use App\Livewire\Admin\TenantBrandEditor;
use App\Livewire\Admin\TenantsIndex;
use App\Models\Package;
use App\Models\Payment;
use App\Models\Shop;
use App\Models\Tenant;
use App\Models\User;
use App\Services\PackageManagementService;
use App\Support\Countries;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;
use Tests\TestCase;

/** International step 2a (2027-01-01): tenant country, currency and time zone. */
class TenantLocaleTest extends TestCase
{
    use RefreshDatabase;

    private function tenantWithShop(): array
    {
        $tenant = Tenant::create(['company_name' => 'Accra Wifi', 'owner_email' => fake()->unique()->safeEmail()]);
        $shop = Shop::create(['tenant_id' => $tenant->id, 'name' => 'Main', 'is_active' => true]);
        $admin = User::factory()->create(['role' => 'tenant_admin', 'tenant_id' => $tenant->id]);

        return [$tenant, $shop, $admin];
    }

    private function package(Shop $shop, string $currency = 'NGN'): Package
    {
        return Package::create([
            'shop_id' => $shop->id, 'name' => 'Daily', 'price' => 500, 'currency' => $currency,
            'limit_uptime_seconds' => 86400, 'speed_limit_profile' => '5M/5M', 'is_active' => true,
        ]);
    }

    private function sale(Shop $shop, Package $package): void
    {
        Payment::create([
            'shop_id' => $shop->id, 'package_id' => $package->id, 'provider' => 'voucher_cash',
            'tx_ref' => 'TX-'.fake()->unique()->numberBetween(1000, 9999), 'amount' => 500,
            'currency' => $package->currency, 'status' => 'successful', 'paid_at' => now(),
        ]);
    }

    public function test_country_list_fills_currency_and_time_zone(): void
    {
        $this->assertSame('KES', Countries::currency('KE'));
        $this->assertSame('Africa/Nairobi', Countries::defaultTimezone('KE'));
        $this->assertSame('America/New_York', Countries::defaultTimezone('US'));
        $this->assertGreaterThan(240, count(Countries::options()));
    }

    public function test_existing_tenants_default_to_nigeria(): void
    {
        [$tenant] = $this->tenantWithShop();
        $tenant->refresh();

        $this->assertSame(['NG', 'NGN', 'Africa/Lagos'], [$tenant->country, $tenant->currencyCode(), $tenant->timezoneName()]);
    }

    public function test_super_admin_sets_country_when_creating_a_tenant(): void
    {
        Notification::fake();
        $superAdmin = User::factory()->create(['role' => 'super_admin', 'tenant_id' => null]);

        Livewire::actingAs($superAdmin)
            ->test(TenantsIndex::class)
            ->call('create')
            ->set('company_name', 'Nairobi Net')
            ->set('owner_email', 'owner@nairobi.test')
            ->set('country', 'KE')
            ->assertSet('currency', 'KES')
            ->assertSet('timezone', 'Africa/Nairobi')
            ->call('save')
            ->assertHasNoErrors();

        $tenant = Tenant::query()->where('company_name', 'Nairobi Net')->sole();
        $this->assertSame(['KE', 'KES', 'Africa/Nairobi'], [$tenant->country, $tenant->currency, $tenant->timezone]);
    }

    public function test_tenant_can_change_currency_before_the_first_sale_and_plans_follow(): void
    {
        [$tenant, $shop, $admin] = $this->tenantWithShop();
        $package = $this->package($shop);

        Livewire::actingAs($admin)
            ->test(TenantBrandEditor::class, ['tenant' => $tenant])
            ->set('country', 'GH')
            ->assertSet('currency', 'GHS')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertSame('GHS', $tenant->fresh()->currency);
        $this->assertSame('Africa/Accra', $tenant->fresh()->timezone);
        $this->assertSame('GHS', $package->fresh()->currency);
    }

    public function test_currency_is_fixed_after_the_first_sale(): void
    {
        [$tenant, $shop, $admin] = $this->tenantWithShop();
        $this->sale($shop, $this->package($shop));

        $component = Livewire::actingAs($admin)
            ->test(TenantBrandEditor::class, ['tenant' => $tenant])
            ->assertSet('currencyLocked', true)
            ->set('country', 'GH')
            ->assertSet('currency', 'NGN');

        // Forcing a new currency anyway is refused by the service.
        $component->set('currency', 'GHS')->call('save')->assertHasErrors('currency');
        $this->assertSame('NGN', $tenant->fresh()->currency);

        // The time zone can still change.
        $component->set('currency', 'NGN')->set('timezone', 'Africa/Accra')->call('save')->assertHasNoErrors();
        $this->assertSame('Africa/Accra', $tenant->fresh()->timezone);
    }

    public function test_new_plans_always_use_the_tenant_currency(): void
    {
        [$tenant, $shop] = $this->tenantWithShop();
        $tenant->update(['country' => 'ZA', 'currency' => 'ZAR', 'timezone' => 'Africa/Johannesburg']);

        $attributes = app(PackageManagementService::class)->normalize(['shop_id' => $shop->id, 'currency' => 'USD']);

        $this->assertSame('ZAR', $attributes['currency']);
    }

    public function test_app_api_exposes_the_tenant_currency(): void
    {
        [$tenant, , $admin] = $this->tenantWithShop();
        $tenant->update(['country' => 'KE', 'currency' => 'KES', 'timezone' => 'Africa/Nairobi']);
        Sanctum::actingAs($admin);

        $this->getJson('/api/me')->assertOk()->assertJsonPath('data.tenant.currency', 'KES');
        $this->getJson('/api/brand')->assertOk()
            ->assertJsonPath('data.currency', 'KES')
            ->assertJsonPath('data.currency_locked', false)
            ->assertJsonPath('data.timezone', 'Africa/Nairobi');
    }
}
