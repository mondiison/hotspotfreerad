<?php

namespace Tests\Feature;

use App\Models\BillingPlan;
use App\Models\Package;
use App\Models\Router;
use App\Models\Shop;
use App\Models\Tenant;
use App\Models\TenantBillingSubscription;
use App\Models\User;
use App\Models\Voucher;
use App\Models\VoucherBatch;
use App\Services\MikroTikProvisioningService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Phase 5 (2026-12-18): QR vouchers and hotspot sharing prevention. */
class CounterSalesTest extends TestCase
{
    use RefreshDatabase;

    private function fixture(): array
    {
        $tenant = Tenant::create(['company_name' => 'Counter ISP', 'owner_email' => 'c@example.com']);
        $shop = Shop::create(['tenant_id' => $tenant->id, 'name' => 'Counter Shop']);
        $package = Package::create(['shop_id' => $shop->id, 'name' => '1 Hour', 'price' => 200, 'currency' => 'NGN', 'limit_uptime_seconds' => 3600, 'speed_limit_profile' => '5M/5M', 'is_active' => true]);
        $router = Router::create(['shop_id' => $shop->id, 'name' => 'R', 'nas_identifier' => 'counter-router', 'wireguard_internal_ip' => '10.8.0.66', 'shared_secret' => 's']);
        $plan = BillingPlan::create(['name' => 'P', 'slug' => 'p-'.$tenant->id, 'monthly_price' => 1000, 'currency' => 'NGN', 'is_active' => true]);
        TenantBillingSubscription::create(['tenant_id' => $tenant->id, 'billing_plan_id' => $plan->id, 'status' => 'active', 'amount' => 1000, 'currency' => 'NGN', 'current_period_starts_at' => now(), 'current_period_ends_at' => now()->addMonth()]);
        $admin = User::factory()->create(['tenant_id' => $tenant->id, 'role' => 'tenant_admin', 'is_active' => true]);

        return [$tenant, $shop, $package, $router, $admin];
    }

    public function test_voucher_qr_links_open_the_portal_prefilled(): void
    {
        config(['services.mikrotik.hotspot_dns_name' => 'wifi.example.com']);
        [, $shop, $package, $router, $admin] = $this->fixture();
        $batch = VoucherBatch::create(['shop_id' => $shop->id, 'package_id' => $package->id, 'name' => 'QR', 'quantity' => 1]);
        Voucher::create(['voucher_batch_id' => $batch->id, 'shop_id' => $shop->id, 'package_id' => $package->id, 'code' => 'QR-ABC123', 'status' => 'unused']);

        $this->assertSame('http://wifi.example.com/login?voucher=QR-ABC123', MikroTikProvisioningService::voucherQrUrl('QR-ABC123'));

        // The router's redirect page forwards ?voucher= to the portal...
        $this->assertStringContainsString("portal += '&voucher='", app(MikroTikProvisioningService::class)->hotspotLoginPageHtml());

        // ...which pre-fills it (and strips anything that isn't a code).
        $this->get('/hotspot/portal?mac=AA:BB:CC:DD:EE:09&nasid='.$router->nas_identifier.'&voucher=QR-ABC123')
            ->assertOk()
            ->assertSee('value="QR-ABC123"', false);
        $this->get('/hotspot/portal?mac=AA:BB:CC:DD:EE:09&nasid='.$router->nas_identifier.'&voucher=%22%3E%3Cscript%3E')
            ->assertOk()
            ->assertDontSee('<script>alert', false);

        // Printed sheets add the QR on request; cut strips never do.
        $html = $this->actingAs($admin)
            ->get(route('admin.voucher-batches.print', ['voucherBatch' => $batch, 'layout' => 'compact', 'qr' => 1]))
            ->assertOk()->getContent();
        $this->assertStringContainsString('class="qr-row"', $html);
        $strips = $this->actingAs($admin)
            ->get(route('admin.voucher-batches.print', ['voucherBatch' => $batch, 'layout' => 'strips', 'qr' => 1]))
            ->assertOk()->getContent();
        $this->assertStringNotContainsString('class="qr-row"', $strips);

        $token = $admin->createToken('t')->plainTextToken;
        auth()->logout();
        $this->withToken($token)->getJson("/api/voucher-batches/{$batch->id}")
            ->assertOk()
            ->assertJsonPath('data.qr_url_template', 'http://wifi.example.com/login?voucher={code}');
    }

    public function test_sharing_prevention_is_in_the_script_and_switchable_from_the_app(): void
    {
        [, , , $router, $admin] = $this->fixture();
        $service = app(MikroTikProvisioningService::class);

        $off = implode("\n", $service->antiTetheringLines([]));
        $this->assertStringContainsString('/ip firewall mangle remove [find comment="mms-anti-tethering"]', $off);
        $on = implode("\n", $service->antiTetheringLines(['prevent_tethering' => true]));
        $this->assertStringContainsString('action=change-ttl new-ttl=set:1', $on);
        $this->assertStringContainsString('out-interface=vlan-hotspot', $on);

        $router->update(['provisioning_settings' => ['prevent_tethering' => true]]);
        $this->assertStringContainsString('mms-anti-tethering', $service->generateFreshInfrastructureScript($router->fresh()));

        // The test router is unreachable: the setting still saves, and the
        // app is told it'll be applied on the next sync.
        $token = $admin->createToken('t')->plainTextToken;
        $this->withToken($token)->postJson("/api/routers/{$router->id}/anti-tethering", ['enabled' => false])
            ->assertOk()
            ->assertJsonPath('enabled', false)
            ->assertJsonPath('applied', false);
        $this->assertFalse($router->fresh()->provisioning_settings['prevent_tethering']);
    }

    public function test_operators_cannot_change_sharing_prevention(): void
    {
        [$tenant, $shop, , $router] = $this->fixture();
        $operator = User::factory()->create(['tenant_id' => $tenant->id, 'role' => 'tenant_staff', 'shop_id' => $shop->id, 'permissions' => ['routers'], 'is_active' => true]);

        $this->withToken($operator->createToken('t')->plainTextToken)
            ->postJson("/api/routers/{$router->id}/anti-tethering", ['enabled' => true])
            ->assertForbidden();
    }
}
