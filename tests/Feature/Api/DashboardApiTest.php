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
}
