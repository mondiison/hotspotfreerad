<?php

namespace Tests\Feature;

use App\Models\Package;
use App\Models\Router;
use App\Models\Shop;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Models\TrustedWifiDevice;
use App\Services\RouterOsConnectionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class HotspotExpiryCommandTest extends TestCase
{
    use RefreshDatabase;

    public function test_expired_hotspot_sync_command_reports_dry_run_without_revoking_radius_rows(): void
    {
        [$shop, $package] = $this->fixture();
        $subscription = $this->subscription($shop, $package, 'AA:BB:CC:DD:EE:01', now()->subMinute());
        $this->grantRadiusRows($subscription, $package);

        $this->artisan('hotspot:sync-expired-hotspot --dry-run')
            ->expectsOutput('1 expired hotspot device(s) would be revoked from RADIUS.')
            ->assertExitCode(0);

        $this->assertDatabaseHas('radcheck', ['username' => 'AA:BB:CC:DD:EE:01']);
        $this->assertDatabaseHas('radusergroup', ['username' => 'AA:BB:CC:DD:EE:01']);
    }

    public function test_expired_hotspot_sync_command_revokes_only_devices_without_active_access(): void
    {
        [$shop, $package] = $this->fixture();
        $expiredOnly = $this->subscription($shop, $package, 'AA:BB:CC:DD:EE:01', now()->subMinute());
        $renewedOld = $this->subscription($shop, $package, 'AA:BB:CC:DD:EE:02', now()->subMinute());
        $renewedActive = $this->subscription($shop, $package, 'AA:BB:CC:DD:EE:02', now()->addHour());
        $activeOnly = $this->subscription($shop, $package, 'AA:BB:CC:DD:EE:03', now()->addHour());
        $this->grantRadiusRows($expiredOnly, $package);
        $this->grantRadiusRows($renewedOld, $package);
        $this->grantRadiusRows($activeOnly, $package);

        $this->artisan('hotspot:sync-expired-hotspot')
            ->expectsOutput('Revoked 1 expired hotspot device(s) from RADIUS; disconnected 0 active router session/lease check(s).')
            ->assertExitCode(0);

        $this->assertDatabaseMissing('radcheck', ['username' => 'AA:BB:CC:DD:EE:01']);
        $this->assertDatabaseMissing('radusergroup', ['username' => 'AA:BB:CC:DD:EE:01']);
        $this->assertDatabaseHas('radcheck', ['username' => $renewedActive->mac_address]);
        $this->assertDatabaseHas('radusergroup', ['username' => $renewedActive->mac_address]);
        $this->assertDatabaseHas('radcheck', ['username' => $activeOnly->mac_address]);
        $this->assertDatabaseHas('radusergroup', ['username' => $activeOnly->mac_address]);
    }

    /**
     * 2026-09-28, direct live report: revoking RADIUS access alone leaves an
     * already-connected phone's hotspot session/DHCP lease untouched, so its
     * traffic just silently stops working with no indication why. This
     * doesn't (and can't, without a real router) verify the actual RouterOS
     * disconnect succeeds -- it verifies the orchestration around it: an
     * unreachable router is a soft failure the command tolerates and reports
     * honestly, never something that stops RADIUS revocation from happening
     * or crashes the whole scheduled sync.
     */
    public function test_expired_hotspot_sync_attempts_to_disconnect_from_the_shops_router_and_tolerates_it_being_unreachable(): void
    {
        [$shop, $package] = $this->fixture();
        Router::create([
            'shop_id' => $shop->id,
            'name' => 'Unreachable Expiry Router',
            'nas_identifier' => 'unreachable-expiry-router',
            'wireguard_internal_ip' => '192.0.2.55',
            'shared_secret' => 'radius-secret',
        ]);
        $subscription = $this->subscription($shop, $package, 'AA:BB:CC:DD:EE:09', now()->subMinute());
        $this->grantRadiusRows($subscription, $package);

        $this->artisan('hotspot:sync-expired-hotspot')
            ->expectsOutput('Revoked 1 expired hotspot device(s) from RADIUS; disconnected 0 active router session/lease check(s).')
            ->assertExitCode(0);

        $this->assertDatabaseMissing('radcheck', ['username' => 'AA:BB:CC:DD:EE:09']);
    }

    /**
     * Direct live report (2026-12-13): a management-network test laptop
     * had its own current, legitimate DHCP lease repeatedly torn out by
     * this exact command, because that same mac also had an old, already-
     * expired hotspot Subscription from earlier testing. disconnectHotspotUser()
     * matches purely by MAC with no awareness of other legitimate claims
     * on it -- this confirms the fix: a mac that's still a currently-active
     * Trusted Wi-Fi Device must never have its live router session/lease
     * touched just because an unrelated hotspot record expired, mirroring
     * revokeMacAccess()'s own pre-existing macStillClaimedElsewhere()
     * protection on the RADIUS-table side.
     */
    public function test_expired_hotspot_sync_never_disconnects_a_mac_still_claimed_by_an_active_trusted_wifi_device(): void
    {
        [$shop, $package] = $this->fixture();
        $macAddress = '14:18:C3:43:F7:88';
        $subscription = $this->subscription($shop, $package, $macAddress, now()->subMinute());
        $this->grantRadiusRows($subscription, $package);

        TrustedWifiDevice::create([
            'shop_id' => $shop->id,
            'network' => TrustedWifiDevice::NETWORK_MGMT,
            'device_name' => 'Admin Laptop',
            'mac_address' => $macAddress,
            'is_active' => true,
        ]);

        Router::create([
            'shop_id' => $shop->id,
            'name' => 'Guarded Router',
            'nas_identifier' => 'guarded-router',
            'wireguard_internal_ip' => '192.0.2.66',
            'shared_secret' => 'radius-secret',
        ]);

        $this->mock(RouterOsConnectionService::class, function ($mock): void {
            $mock->shouldNotReceive('disconnectHotspotUser');
        });

        $this->artisan('hotspot:sync-expired-hotspot')
            ->expectsOutput('Revoked 1 expired hotspot device(s) from RADIUS; disconnected 0 active router session/lease check(s).')
            ->assertExitCode(0);

        // Neither the RADIUS rows (already guarded before this fix) nor a
        // live router disconnect attempt (the actual bug) ever touch this
        // mac, since the Trusted Wi-Fi Device still legitimately claims it.
        $this->assertDatabaseHas('radcheck', ['username' => $macAddress]);
        $this->assertDatabaseHas('radusergroup', ['username' => $macAddress]);
    }

    private function fixture(): array
    {
        $tenant = Tenant::create([
            'company_name' => 'Hotspot Expiry Tenant',
            'owner_email' => 'expiry@example.com',
        ]);
        $shop = Shop::create([
            'tenant_id' => $tenant->id,
            'name' => 'Main Park',
        ]);
        $package = Package::create([
            'shop_id' => $shop->id,
            'name' => 'Daily 5GB',
            'service_type' => 'hotspot',
            'price' => 1000,
            'currency' => 'NGN',
            'limit_uptime_seconds' => 86400,
            'speed_limit_profile' => '5M/5M',
            'radius_group_name' => 'daily_5gb',
            'is_active' => true,
        ]);

        return [$shop, $package];
    }

    private function subscription(Shop $shop, Package $package, string $macAddress, $expiresAt): Subscription
    {
        return Subscription::create([
            'shop_id' => $shop->id,
            'package_id' => $package->id,
            'mac_address' => $macAddress,
            'starts_at' => now()->subHour(),
            'expires_at' => $expiresAt,
        ]);
    }

    private function grantRadiusRows(Subscription $subscription, Package $package): void
    {
        DB::table('radcheck')->updateOrInsert(
            [
                'username' => $subscription->mac_address,
                'attribute' => 'Cleartext-Password',
            ],
            [
                'op' => ':=',
                'value' => 'authenticated_device_pass',
            ]
        );
        DB::table('radusergroup')->updateOrInsert(
            ['username' => $subscription->mac_address],
            [
                'groupname' => $package->radius_group_name,
                'priority' => 1,
            ]
        );
    }
}
