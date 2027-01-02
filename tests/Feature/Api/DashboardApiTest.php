<?php

namespace Tests\Feature\Api;

use App\Models\Package;
use App\Models\Payment;
use App\Models\Shop;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Models\User;
use App\Models\Voucher;
use App\Models\VoucherBatch;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * "the kpi and stats on the mobile app have not change" (2026-12-12) --
 * confirms DashboardAttentionService's figures reach the mobile app via
 * GET /api/dashboard/attention, mirroring the same scenario
 * test_dashboard_shows_needs_your_attention_section already covers on the
 * web admin dashboard.
 */
class DashboardApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_tenant_admin_sees_the_attention_summary(): void
    {
        $tenant = Tenant::create(['company_name' => 'Demo Tenant', 'owner_email' => fake()->unique()->safeEmail()]);
        $shop = Shop::create(['tenant_id' => $tenant->id, 'name' => 'Demo Shop']);
        $package = Package::create([
            'shop_id' => $shop->id, 'name' => 'Daily', 'service_type' => 'hotspot',
            'price' => 500, 'currency' => 'NGN', 'limit_uptime_seconds' => 86400, 'speed_limit_profile' => '5M/5M', 'is_active' => true,
        ]);

        Subscription::create([
            'shop_id' => $shop->id, 'package_id' => $package->id, 'mac_address' => 'AA:BB:CC:DD:EE:40',
            'starts_at' => now()->subHour(), 'expires_at' => now()->addHours(2),
        ]);

        $batch = VoucherBatch::create([
            'shop_id' => $shop->id, 'package_id' => $package->id, 'name' => 'Online Sales',
            'quantity' => 1, 'code_length' => 8, 'status' => 'active',
        ]);
        $voucher = Voucher::create([
            'voucher_batch_id' => $batch->id, 'shop_id' => $shop->id, 'package_id' => $package->id,
            'code' => 'MMS-UNCLAIMED2', 'status' => 'unused',
        ]);
        Payment::create([
            'shop_id' => $shop->id, 'package_id' => $package->id, 'voucher_id' => $voucher->id,
            'provider' => 'flutterwave', 'tx_ref' => 'VCH-UNCLAIMED2', 'amount' => 500, 'currency' => 'NGN',
            'status' => 'successful', 'paid_at' => now()->subDays(2),
        ]);
        Payment::create([
            'shop_id' => $shop->id, 'package_id' => $package->id,
            'provider' => 'flutterwave', 'tx_ref' => 'FAILED-ATTEMPT-2', 'amount' => 500, 'currency' => 'NGN',
            'status' => 'failed',
        ]);

        $user = User::factory()->create(['tenant_id' => $tenant->id, 'role' => 'tenant_admin', 'is_active' => true]);
        $token = $user->createToken('Test Device')->plainTextToken;

        $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson('/api/dashboard/attention')
            ->assertOk()
            ->assertJsonPath('hotspot_due_soon', 1)
            ->assertJsonPath('vouchers_awaiting_redemption', 1)
            // json_encode(500.0) serializes as the bare integer 500 (no
            // fractional part to carry), so this compares against that,
            // not the PHP float literal -- matches what assertJsonPath's
            // strict comparison actually sees on the wire.
            ->assertJsonPath('vouchers_awaiting_redemption_value', 500)
            ->assertJsonPath('payment_attention_count', 1);
    }

    public function test_staff_with_no_specific_permissions_can_still_see_it(): void
    {
        $tenant = Tenant::create(['company_name' => 'Demo Tenant', 'owner_email' => fake()->unique()->safeEmail()]);
        $staff = User::factory()->create([
            'tenant_id' => $tenant->id, 'role' => 'tenant_staff', 'is_active' => true, 'permissions' => [],
        ]);
        $token = $staff->createToken('Test Device')->plainTextToken;

        $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson('/api/dashboard/attention')
            ->assertOk();
    }

    public function test_a_client_cannot_reach_it(): void
    {
        $tenant = Tenant::create(['company_name' => 'Demo Tenant', 'owner_email' => fake()->unique()->safeEmail()]);
        $client = User::factory()->create(['tenant_id' => $tenant->id, 'role' => 'client', 'is_active' => true]);
        $token = $client->createToken('Test Device')->plainTextToken;

        $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson('/api/dashboard/attention')
            ->assertForbidden();
    }

    public function test_a_super_admin_can_narrow_the_glance_figures_to_one_tenant_or_shop(): void
    {
        $makeShop = function (string $tenantName, string $shopName, int $activePlans): Shop {
            $tenant = Tenant::firstOrCreate(['company_name' => $tenantName], ['owner_email' => fake()->unique()->safeEmail()]);
            $shop = Shop::create(['tenant_id' => $tenant->id, 'name' => $shopName]);
            for ($i = 0; $i < $activePlans; $i++) {
                Package::create([
                    'shop_id' => $shop->id, 'name' => "Plan {$i}", 'service_type' => 'hotspot',
                    'price' => 500, 'currency' => 'NGN', 'limit_uptime_seconds' => 3600, 'speed_limit_profile' => '5M/5M', 'is_active' => true,
                ]);
            }

            return $shop;
        };

        $alphaOne = $makeShop('Alpha ISP', 'Alpha One', 1);
        $makeShop('Alpha ISP', 'Alpha Two', 2);
        $makeShop('Beta ISP', 'Beta One', 4);

        $super = User::factory()->create(['role' => 'super_admin', 'is_active' => true]);
        $this->withToken($super->createToken('Phone')->plainTextToken);

        $this->getJson('/api/dashboard/glance')
            ->assertOk()
            ->assertJsonPath('shops', 3)
            ->assertJsonPath('active_plans', 7)
            ->assertJsonCount(2, 'tenants')
            ->assertJsonCount(3, 'shop_options');

        $this->getJson('/api/dashboard/glance?tenant_id='.$alphaOne->tenant_id)
            ->assertOk()
            ->assertJsonPath('shops', 2)
            ->assertJsonPath('active_plans', 3)
            ->assertJsonCount(2, 'shop_options');

        $this->getJson('/api/dashboard/glance?tenant_id='.$alphaOne->tenant_id.'&shop_id='.$alphaOne->id)
            ->assertOk()
            ->assertJsonPath('shops', 1)
            ->assertJsonPath('active_plans', 1);

        $this->getJson('/api/dashboard/attention?shop_id='.$alphaOne->id)->assertOk();
    }

    public function test_a_super_admin_can_narrow_the_sales_report_to_one_tenant(): void
    {
        $sell = function (string $tenantName, string $currency, float $amount): Shop {
            $tenant = Tenant::create(['company_name' => $tenantName, 'owner_email' => fake()->unique()->safeEmail(), 'currency' => $currency]);
            $shop = Shop::create(['tenant_id' => $tenant->id, 'name' => $tenantName.' Shop']);
            $package = Package::create([
                'shop_id' => $shop->id, 'name' => 'Daily', 'service_type' => 'hotspot',
                'price' => $amount, 'currency' => $currency, 'limit_uptime_seconds' => 86400, 'speed_limit_profile' => '5M/5M', 'is_active' => true,
            ]);
            Payment::create([
                'shop_id' => $shop->id, 'package_id' => $package->id, 'provider' => 'flutterwave', 'tx_ref' => 'TX-'.$tenantName,
                'amount' => $amount, 'currency' => $currency, 'status' => 'successful', 'paid_at' => now(),
            ]);

            return $shop;
        };

        $alpha = $sell('Alpha', 'KES', 300);
        $sell('Beta', 'NGN', 700);

        $super = User::factory()->create(['role' => 'super_admin', 'is_active' => true]);
        $this->withToken($super->createToken('Phone')->plainTextToken);

        $this->getJson('/api/reports/sales?preset=today')
            ->assertOk()
            ->assertJsonPath('summary.sales_count', 2)
            ->assertJsonPath('filters.currency', null);

        $this->getJson('/api/reports/sales?preset=today&tenant_id='.$alpha->tenant_id)
            ->assertOk()
            ->assertJsonPath('summary.sales_count', 1)
            ->assertJsonPath('summary.revenue', 300)
            ->assertJsonPath('filters.currency', 'KES');
    }

    public function test_a_tenant_admin_cannot_reach_another_tenants_shop_through_the_filter(): void
    {
        $mine = Tenant::create(['company_name' => 'Mine', 'owner_email' => fake()->unique()->safeEmail()]);
        $theirs = Tenant::create(['company_name' => 'Theirs', 'owner_email' => fake()->unique()->safeEmail()]);
        Shop::create(['tenant_id' => $mine->id, 'name' => 'My Shop']);
        $otherShop = Shop::create(['tenant_id' => $theirs->id, 'name' => 'Their Shop']);

        $admin = User::factory()->create(['tenant_id' => $mine->id, 'role' => 'tenant_admin', 'is_active' => true]);

        $this->withToken($admin->createToken('Phone')->plainTextToken)
            ->getJson('/api/dashboard/glance?shop_id='.$otherShop->id)
            ->assertOk()
            ->assertJsonPath('shops', 0)
            ->assertJsonMissingPath('tenants');
    }
}
