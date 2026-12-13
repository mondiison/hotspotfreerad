<?php

namespace Tests\Unit;

use App\Jobs\CaptureSubscriptionDeviceHostname;
use App\Models\Package;
use App\Models\PosDevice;
use App\Models\PppoeSubscriber;
use App\Models\Router;
use App\Models\Shop;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Models\TrustedWifiDevice;
use App\Services\FreeRadiusClientSyncService;
use App\Services\RadiusProvisioningService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class RadiusProvisioningServiceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->createRadiusTables();
    }

    public function test_it_syncs_a_router_to_the_nas_table(): void
    {
        $shop = $this->shop($this->tenant());

        $router = Router::create([
            'shop_id' => $shop->id,
            'name' => 'Main Router',
            'nas_identifier' => 'shop-router-1',
            'wireguard_internal_ip' => '10.8.0.10',
            'shared_secret' => 'radius-secret',
        ]);

        app(RadiusProvisioningService::class)->syncRouter($router);

        $this->assertDatabaseHas('nas', [
            'nasname' => '10.8.0.10',
            'shortname' => 'shop-router-1',
            'type' => 'mikrotik',
            'secret' => 'radius-secret',
            'description' => 'Main Router (services: hotspot, ppp)',
        ]);
    }

    public function test_it_removes_a_deleted_router_from_radius_nas_table(): void
    {
        $shop = $this->shop($this->tenant());
        $router = Router::create([
            'shop_id' => $shop->id,
            'name' => 'Deleted Router',
            'nas_identifier' => 'deleted-router',
            'wireguard_internal_ip' => '10.8.0.11',
            'shared_secret' => 'radius-secret',
        ]);
        $service = app(RadiusProvisioningService::class);

        $service->syncRouter($router);
        $service->deleteRouter($router);

        $this->assertDatabaseMissing('nas', [
            'nasname' => '10.8.0.11',
        ]);
    }

    public function test_it_writes_a_second_nas_row_for_a_router_with_a_zerotier_fallback(): void
    {
        $shop = $this->shop($this->tenant());

        $router = Router::create([
            'shop_id' => $shop->id,
            'name' => 'Dual Tunnel Router',
            'nas_identifier' => 'dual-tunnel-router',
            'wireguard_internal_ip' => '10.8.0.12',
            'shared_secret' => 'radius-secret',
            'tunnel_mode' => 'wireguard_zerotier',
            'zerotier_ip' => '10.9.0.12',
        ]);

        app(RadiusProvisioningService::class)->syncRouter($router);

        $this->assertDatabaseHas('nas', [
            'nasname' => '10.8.0.12',
            'shortname' => 'dual-tunnel-router',
        ]);
        $this->assertDatabaseHas('nas', [
            'nasname' => '10.9.0.12',
            'shortname' => 'dual-tunnel-router-zt',
            'description' => 'Dual Tunnel Router (ZeroTier fallback)',
        ]);
    }

    public function test_it_only_writes_one_nas_row_for_a_wireguard_only_router(): void
    {
        $shop = $this->shop($this->tenant());

        $router = Router::create([
            'shop_id' => $shop->id,
            'name' => 'WireGuard Only Router',
            'nas_identifier' => 'wireguard-only-router',
            'wireguard_internal_ip' => '10.8.0.13',
            'shared_secret' => 'radius-secret',
        ]);

        app(RadiusProvisioningService::class)->syncRouter($router);

        $this->assertDatabaseCount('nas', 1);
    }

    public function test_it_removes_both_nas_rows_for_a_deleted_dual_tunnel_router(): void
    {
        $shop = $this->shop($this->tenant());

        $router = Router::create([
            'shop_id' => $shop->id,
            'name' => 'Dual Tunnel Router',
            'nas_identifier' => 'dual-tunnel-router-2',
            'wireguard_internal_ip' => '10.8.0.14',
            'shared_secret' => 'radius-secret',
            'tunnel_mode' => 'wireguard_zerotier',
            'zerotier_ip' => '10.9.0.14',
        ]);
        $service = app(RadiusProvisioningService::class);

        $service->syncRouter($router);
        $service->deleteRouter($router);

        $this->assertDatabaseMissing('nas', ['nasname' => '10.8.0.14']);
        $this->assertDatabaseMissing('nas', ['nasname' => '10.9.0.14']);
    }

    public function test_it_rewrites_managed_radius_clients_file_after_router_delete(): void
    {
        $path = storage_path('framework/testing/router-delete-radius-clients.conf');
        @unlink($path);
        config([
            'services.radius.manage_clients' => true,
            'services.radius.clients_file' => $path,
        ]);
        $shop = $this->shop($this->tenant());
        $router = Router::create([
            'shop_id' => $shop->id,
            'name' => 'Deleted Router',
            'nas_identifier' => 'deleted-router',
            'wireguard_internal_ip' => '10.8.0.11',
            'shared_secret' => 'radius-secret',
        ]);
        $service = app(RadiusProvisioningService::class);

        app(FreeRadiusClientSyncService::class)->sync();
        $this->assertStringContainsString('ipaddr = 10.8.0.11', file_get_contents($path));

        $router->delete();
        $service->deleteRouter($router);

        $this->assertStringNotContainsString('ipaddr = 10.8.0.11', file_get_contents($path));
    }

    /**
     * 2026-12-14, live incident: a router deleted and recreated under the
     * same nas_identifier/IP while RADIUS_MANAGE_CLIENTS was correctly
     * off still got shadowed by a client{} block this file had written
     * out from an EARLIER point when management was on -- a stale secret
     * silently outlived the deleted router's own row, since neither
     * syncRouter() nor deleteRouter() ever touched this file while the
     * flag was off. Both now call sync() unconditionally, and sync()
     * itself proactively clears a stale file when disabled -- this test
     * proves the fix at the actual router-create trigger point, not just
     * FreeRadiusClientSyncServiceTest's own generic sync() coverage.
     */
    public function test_syncing_a_router_clears_a_stale_clients_file_even_when_management_is_disabled(): void
    {
        $path = storage_path('framework/testing/recreated-router-radius-clients.conf');
        file_put_contents($path, "client monditech-wifi-1 {\n    ipaddr = 10.8.0.12\n    secret = \"stale-old-secret\"\n}\n");
        config([
            'services.radius.manage_clients' => false,
            'services.radius.clients_file' => $path,
        ]);
        $shop = $this->shop($this->tenant());
        $router = Router::create([
            'shop_id' => $shop->id,
            'name' => 'Recreated Router',
            'nas_identifier' => 'monditech-wifi-1',
            'wireguard_internal_ip' => '10.8.0.12',
            'shared_secret' => 'brand-new-current-secret',
        ]);

        app(RadiusProvisioningService::class)->syncRouter($router);

        $this->assertStringNotContainsString('stale-old-secret', file_get_contents($path));

        @unlink($path);
    }

    public function test_deleting_a_router_clears_a_stale_clients_file_even_when_management_is_disabled(): void
    {
        $path = storage_path('framework/testing/deleted-router-stale-clients.conf');
        file_put_contents($path, "client some-router {\n    ipaddr = 10.8.0.50\n    secret = \"stale-secret\"\n}\n");
        config([
            'services.radius.manage_clients' => false,
            'services.radius.clients_file' => $path,
        ]);
        $shop = $this->shop($this->tenant());
        $router = Router::create([
            'shop_id' => $shop->id,
            'name' => 'Router To Delete',
            'nas_identifier' => 'router-to-delete',
            'wireguard_internal_ip' => '10.8.0.51',
            'shared_secret' => 'radius-secret',
        ]);

        $router->delete();
        app(RadiusProvisioningService::class)->deleteRouter($router);

        $this->assertStringNotContainsString('stale-secret', file_get_contents($path));

        @unlink($path);
    }

    public function test_it_syncs_package_radius_group_reply_rows(): void
    {
        $package = $this->package();

        $groupName = app(RadiusProvisioningService::class)->syncPackageProfile($package);

        $this->assertSame("tenant_{$package->shop->tenant_id}_shop_{$package->shop_id}_one_hour_ultra", $groupName);
        $this->assertDatabaseHas('packages', [
            'id' => $package->id,
            'radius_group_name' => $groupName,
        ]);
        $this->assertDatabaseHas('radgroupreply', [
            'groupname' => $groupName,
            'attribute' => 'Mikrotik-Rate-Limit',
            'op' => ':=',
            'value' => '5M/5M',
        ]);
        $this->assertDatabaseHas('radgroupreply', [
            'groupname' => $groupName,
            'attribute' => 'Session-Timeout',
            'op' => ':=',
            'value' => '3600',
        ]);
    }

    public function test_it_syncs_total_transfer_limit_for_limited_data_packages(): void
    {
        $package = $this->package();
        $package->update(['data_limit_bytes' => 5368709120]);

        $groupName = app(RadiusProvisioningService::class)->syncPackageProfile($package);

        $this->assertDatabaseHas('radgroupreply', [
            'groupname' => $groupName,
            'attribute' => 'Mikrotik-Total-Limit',
            'op' => ':=',
            'value' => '1073741824',
        ]);
        $this->assertDatabaseHas('radgroupreply', [
            'groupname' => $groupName,
            'attribute' => 'Mikrotik-Total-Limit-Gigawords',
            'op' => ':=',
            'value' => '1',
        ]);
    }

    public function test_it_grants_and_revokes_mac_access_through_radius_tables(): void
    {
        $package = $this->package();
        $subscription = Subscription::create([
            'shop_id' => $package->shop_id,
            'package_id' => $package->id,
            'mac_address' => 'AA:BB:CC:DD:EE:FF',
            'starts_at' => now(),
            'expires_at' => now()->addHour(),
        ]);

        $service = app(RadiusProvisioningService::class);

        $service->grantSubscriptionAccess($subscription);
        $package->refresh();

        $this->assertDatabaseHas('radcheck', [
            'username' => 'AA:BB:CC:DD:EE:FF',
            'attribute' => 'Cleartext-Password',
            'op' => ':=',
        ]);
        $this->assertDatabaseHas('radusergroup', [
            'username' => 'AA:BB:CC:DD:EE:FF',
            'groupname' => $package->radius_group_name,
            'priority' => 1,
        ]);

        // revokeMacAccess() now refuses to delete a MAC's radius rows while a
        // subscription for it is still active -- expire it first, matching
        // what hotspot:sync-expired-hotspot actually does before revoking.
        $subscription->forceFill(['expires_at' => now()->subMinute()])->save();
        $service->revokeMacAccess('AA:BB:CC:DD:EE:FF');

        $this->assertDatabaseMissing('radcheck', ['username' => 'AA:BB:CC:DD:EE:FF']);
        $this->assertDatabaseMissing('radusergroup', ['username' => 'AA:BB:CC:DD:EE:FF']);
    }

    /**
     * 2026-10-17: phpunit.xml sets CAPTURE_DEVICE_HOSTNAME=false specifically so
     * every other test here that calls grantSubscriptionAccess() never dispatches
     * a real CaptureSubscriptionDeviceHostname job -- under the sync queue
     * connection tests run with, that job would otherwise attempt a genuine
     * RouterOS connection against whatever fake IP a test router happens to have.
     * This test is the one place that deliberately flips the config on, under
     * Queue::fake(), to prove the dispatch itself is wired correctly without
     * ever letting the job's handle() actually run.
     */
    public function test_it_dispatches_hostname_capture_when_enabled(): void
    {
        Queue::fake();
        config(['hotspot.capture_device_hostname' => true]);

        $package = $this->package();
        $subscription = Subscription::create([
            'shop_id' => $package->shop_id,
            'package_id' => $package->id,
            'mac_address' => 'AA:BB:CC:DD:EE:01',
            'starts_at' => now(),
            'expires_at' => now()->addHour(),
        ]);

        app(RadiusProvisioningService::class)->grantSubscriptionAccess($subscription);

        Queue::assertPushed(
            fn (CaptureSubscriptionDeviceHostname $job): bool => true
        );
    }

    public function test_it_does_not_dispatch_hostname_capture_when_disabled(): void
    {
        Queue::fake();
        config(['hotspot.capture_device_hostname' => false]);

        $package = $this->package();
        $subscription = Subscription::create([
            'shop_id' => $package->shop_id,
            'package_id' => $package->id,
            'mac_address' => 'AA:BB:CC:DD:EE:02',
            'starts_at' => now(),
            'expires_at' => now()->addHour(),
        ]);

        app(RadiusProvisioningService::class)->grantSubscriptionAccess($subscription);

        Queue::assertNotPushed(CaptureSubscriptionDeviceHostname::class);
    }

    public function test_it_provisions_and_revokes_pppoe_subscriber_access(): void
    {
        $package = $this->package();
        $package->update(['service_type' => 'pppoe']);
        $subscriber = PppoeSubscriber::create([
            'shop_id' => $package->shop_id,
            'package_id' => $package->id,
            'username' => 'customer001',
            'password' => 'secret-pass',
            'starts_at' => now(),
            'expires_at' => now()->addMonth(),
            'is_active' => true,
        ]);

        $service = app(RadiusProvisioningService::class);

        $service->provisionPppoeSubscriber($subscriber);
        $package->refresh();

        $this->assertDatabaseHas('radcheck', [
            'username' => 'customer001',
            'attribute' => 'Cleartext-Password',
            'op' => ':=',
            'value' => 'secret-pass',
        ]);
        $this->assertDatabaseHas('radusergroup', [
            'username' => 'customer001',
            'groupname' => $package->radius_group_name,
            'priority' => 1,
        ]);
        $this->assertNotNull($subscriber->refresh()->last_provisioned_at);

        $service->revokePppoeSubscriber($subscriber);

        $this->assertDatabaseMissing('radcheck', ['username' => 'customer001']);
        $this->assertDatabaseMissing('radusergroup', ['username' => 'customer001']);
    }

    public function test_it_provisions_and_revokes_a_trusted_wifi_device(): void
    {
        $shop = $this->shop($this->tenant());
        $device = TrustedWifiDevice::create([
            'shop_id' => $shop->id,
            'network' => TrustedWifiDevice::NETWORK_STAFF,
            'device_name' => "Tolu's Laptop",
            'mac_address' => 'aa-bb-cc-dd-ee-ff',
            'is_active' => true,
        ]);

        $service = app(RadiusProvisioningService::class);
        $service->provisionTrustedWifiDevice($device);

        $this->assertDatabaseHas('radcheck', [
            'username' => 'AA:BB:CC:DD:EE:FF',
            'attribute' => 'Cleartext-Password',
            'op' => ':=',
            'value' => RadiusProvisioningService::TRUSTED_WIFI_MAC_AUTH_PASSWORD,
        ]);
        $this->assertSame('AA:BB:CC:DD:EE:FF', $device->refresh()->mac_address);
        $this->assertNotNull($device->last_provisioned_at);

        $service->revokeTrustedWifiDevice($device);

        $this->assertDatabaseMissing('radcheck', ['username' => 'AA:BB:CC:DD:EE:FF']);
    }

    /**
     * Regression test for a live 2026-09-23 bug: provisionPosDevice() used
     * to also write a second radcheck row (attribute=Calling-Station-Id),
     * which FreeRADIUS treats as an extra check-item the Access-Request must
     * satisfy -- confirmed live to reject a real MAC-auth attempt outright
     * ("login failed: invalid username or password" in RouterOS's own
     * hotspot log) even though the device's MAC/password were correct.
     * Removed to match provisionTrustedWifiDevice()'s simpler, already-
     * working shape for the same MAC-as-username-and-password pattern.
     */
    public function test_it_provisions_and_revokes_a_pos_device_without_a_calling_station_id_check_item(): void
    {
        $package = $this->package();
        $device = PosDevice::create([
            'shop_id' => $package->shop_id,
            'package_id' => $package->id,
            'device_name' => 'Front Till',
            'mac_address' => 'de:f7:bb:d6:57:b0',
            'is_active' => true,
            'starts_at' => now(),
            'expires_at' => now()->addMonth(),
        ]);

        $service = app(RadiusProvisioningService::class);
        $service->provisionPosDevice($device);
        $package->refresh();

        $this->assertDatabaseHas('radcheck', [
            'username' => 'DE:F7:BB:D6:57:B0',
            'attribute' => 'Cleartext-Password',
            'op' => ':=',
            'value' => RadiusProvisioningService::POS_MAC_AUTH_PASSWORD,
        ]);
        $this->assertDatabaseMissing('radcheck', [
            'username' => 'DE:F7:BB:D6:57:B0',
            'attribute' => 'Calling-Station-Id',
        ]);
        $this->assertDatabaseHas('radusergroup', [
            'username' => 'DE:F7:BB:D6:57:B0',
            'groupname' => $package->radius_group_name,
            'priority' => 1,
        ]);
        $this->assertSame('DE:F7:BB:D6:57:B0', $device->refresh()->mac_address);
        $this->assertNotNull($device->last_provisioned_at);

        $service->revokePosDevice($device);

        $this->assertDatabaseMissing('radcheck', ['username' => 'DE:F7:BB:D6:57:B0']);
        $this->assertDatabaseMissing('radusergroup', ['username' => 'DE:F7:BB:D6:57:B0']);
    }

    /**
     * Regression test for a live 2026-09-23 report: a POS device's radcheck
     * row was disappearing every few minutes despite the device itself
     * showing a future expiry. Root cause -- radcheck/radusergroup are keyed
     * purely by username (a MAC address), with no feature discriminator, and
     * the same test phone had both an expired hotspot Subscription and a
     * still-active PosDevice registration. hotspot:sync-expired-hotspot's
     * scheduled revokeMacAccess() call for the expired subscription's MAC
     * was wiping the POS device's still-valid radcheck rows as collateral
     * damage every five minutes.
     */
    public function test_revoking_an_expired_hotspot_subscription_does_not_wipe_a_still_active_pos_device_sharing_the_same_mac(): void
    {
        $package = $this->package();
        $macAddress = 'DE:F7:BB:D6:57:B0';

        Subscription::create([
            'shop_id' => $package->shop_id,
            'package_id' => $package->id,
            'mac_address' => $macAddress,
            'starts_at' => now()->subHours(2),
            'expires_at' => now()->subHour(),
        ]);

        $posDevice = PosDevice::create([
            'shop_id' => $package->shop_id,
            'package_id' => $package->id,
            'device_name' => 'Front Till',
            'mac_address' => $macAddress,
            'is_active' => true,
            'starts_at' => now(),
            'expires_at' => now()->addMonth(),
        ]);

        $service = app(RadiusProvisioningService::class);
        $service->provisionPosDevice($posDevice);

        $service->revokeMacAccess($macAddress);

        $this->assertDatabaseHas('radcheck', [
            'username' => $macAddress,
            'attribute' => 'Cleartext-Password',
            'value' => RadiusProvisioningService::POS_MAC_AUTH_PASSWORD,
        ]);
        $this->assertDatabaseHas('radusergroup', ['username' => $macAddress]);
    }

    public function test_revoking_a_pos_device_does_not_wipe_a_still_active_trusted_wifi_device_sharing_the_same_mac(): void
    {
        $package = $this->package();
        $macAddress = 'DE:F7:BB:D6:57:B0';

        $posDevice = PosDevice::create([
            'shop_id' => $package->shop_id,
            'package_id' => $package->id,
            'device_name' => 'Front Till',
            'mac_address' => $macAddress,
            'is_active' => true,
            'starts_at' => now()->subMonth(),
            'expires_at' => now()->subDay(),
        ]);

        $trustedDevice = TrustedWifiDevice::create([
            'shop_id' => $package->shop_id,
            'network' => TrustedWifiDevice::NETWORK_STAFF,
            'device_name' => "Manager's Phone",
            'mac_address' => $macAddress,
            'is_active' => true,
        ]);

        $service = app(RadiusProvisioningService::class);
        $service->provisionTrustedWifiDevice($trustedDevice);

        $service->revokePosDevice($posDevice);

        $this->assertDatabaseHas('radcheck', [
            'username' => $macAddress,
            'attribute' => 'Cleartext-Password',
        ]);
    }

    public function test_revoke_pos_device_still_deletes_radius_rows_when_the_mac_is_not_claimed_elsewhere(): void
    {
        $package = $this->package();
        $macAddress = 'DE:F7:BB:D6:57:B0';

        $posDevice = PosDevice::create([
            'shop_id' => $package->shop_id,
            'package_id' => $package->id,
            'device_name' => 'Front Till',
            'mac_address' => $macAddress,
            'is_active' => true,
            'starts_at' => now(),
            'expires_at' => now()->addMonth(),
        ]);

        $service = app(RadiusProvisioningService::class);
        $service->provisionPosDevice($posDevice);

        $service->revokePosDevice($posDevice);

        $this->assertDatabaseMissing('radcheck', ['username' => $macAddress]);
        $this->assertDatabaseMissing('radusergroup', ['username' => $macAddress]);
    }

    private function createRadiusTables(): void
    {
        if (Schema::hasTable('nas')) {
            return;
        }

        Schema::create('nas', function (Blueprint $table) {
            $table->id();
            $table->string('nasname')->unique();
            $table->string('shortname')->nullable();
            $table->string('type')->nullable();
            $table->integer('ports')->nullable();
            $table->string('secret')->nullable();
            $table->string('server')->nullable();
            $table->string('community')->nullable();
            $table->string('description')->nullable();
        });

        Schema::create('radcheck', function (Blueprint $table) {
            $table->id();
            $table->string('username');
            $table->string('attribute');
            $table->string('op', 2);
            $table->string('value');
        });

        Schema::create('radreply', function (Blueprint $table) {
            $table->id();
            $table->string('username');
            $table->string('attribute');
            $table->string('op', 2);
            $table->string('value');
        });

        Schema::create('radusergroup', function (Blueprint $table) {
            $table->string('username');
            $table->string('groupname');
            $table->integer('priority')->default(1);
        });

        Schema::create('radgroupreply', function (Blueprint $table) {
            $table->id();
            $table->string('groupname');
            $table->string('attribute');
            $table->string('op', 2);
            $table->string('value');
        });
    }

    private function tenant(): Tenant
    {
        return Tenant::create([
            'company_name' => 'Demo ISP',
            'owner_email' => 'owner@example.com',
        ]);
    }

    private function package(): Package
    {
        $shop = $this->shop($this->tenant());

        return Package::create([
            'shop_id' => $shop->id,
            'name' => 'One Hour Ultra',
            'price' => 500,
            'currency' => 'NGN',
            'limit_uptime_seconds' => 3600,
            'speed_limit_profile' => '5M/5M',
        ]);
    }

    private function shop(Tenant $tenant): Shop
    {
        return Shop::create([
            'tenant_id' => $tenant->id,
            'name' => 'Demo Shop',
            'location_city' => 'Lagos',
        ]);
    }
}
