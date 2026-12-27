<?php

namespace Tests\Feature;

use App\Models\Package;
use App\Models\Shop;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Models\User;
use App\Notifications\ServiceHealthNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Process;
use Tests\TestCase;

/** Early-warning health checks (2026-12-19). */
class ServiceHealthMonitorTest extends TestCase
{
    use RefreshDatabase;

    private function services(string $freeradius, string $worker = 'active'): void
    {
        Process::fake(fn (PendingProcess $process) => Process::result(
            str_contains(implode(' ', (array) $process->command), 'freeradius') ? $freeradius : $worker
        ));
    }

    private function users(): array
    {
        $tenant = Tenant::create(['company_name' => 'Acme ISP', 'owner_email' => 'a@example.com']);
        $super = User::factory()->create(['role' => 'super_admin', 'is_active' => true]);
        $tenantAdmin = User::factory()->create(['role' => 'tenant_admin', 'tenant_id' => $tenant->id, 'is_active' => true]);

        return [$tenant, $super, $tenantAdmin];
    }

    public function test_freeradius_down_alerts_super_admins_once_then_resolves(): void
    {
        Notification::fake();
        [, $super, $tenantAdmin] = $this->users();

        $this->services('failed');
        Artisan::call('hotspot:health-check');
        Artisan::call('hotspot:health-check');

        Notification::assertSentToTimes($super, ServiceHealthNotification::class, 1);
        Notification::assertNotSentTo($tenantAdmin, ServiceHealthNotification::class);
        Notification::assertSentTo($super, ServiceHealthNotification::class, fn ($n) => $n->title === 'FreeRADIUS is down' && ! $n->resolved);

        $this->services('active');
        Artisan::call('hotspot:health-check');

        Notification::assertSentTo($super, ServiceHealthNotification::class, fn ($n) => $n->resolved && str_starts_with($n->title, 'Resolved: FreeRADIUS'));
    }

    public function test_reminds_while_still_failing(): void
    {
        Notification::fake();
        [, $super] = $this->users();
        $this->services('failed');

        Artisan::call('hotspot:health-check');
        $this->travel(61)->minutes();
        Artisan::call('hotspot:health-check');

        Notification::assertSentTo($super, ServiceHealthNotification::class, fn ($n) => str_starts_with($n->title, 'Still failing:'));
    }

    public function test_unknown_service_state_never_alerts(): void
    {
        Notification::fake();
        $this->users();
        Process::fake(fn () => Process::result('', 'systemctl: command not found', 127));

        Artisan::call('hotspot:health-check');

        Notification::assertNothingSent();
    }

    public function test_customers_given_access_who_never_connect_raise_a_login_alert(): void
    {
        Notification::fake();
        [$tenant, $super, $tenantAdmin] = $this->users();
        $this->services('active');
        $shop = Shop::create(['tenant_id' => $tenant->id, 'name' => 'Bebeji']);
        $package = Package::create(['shop_id' => $shop->id, 'name' => 'Daily', 'price' => 500, 'currency' => 'NGN', 'limit_uptime_seconds' => 86400, 'speed_limit_profile' => '5M/5M', 'is_active' => true]);

        foreach (['AA:00:00:00:00:01', 'AA:00:00:00:00:02', 'AA:00:00:00:00:03', 'AA:00:00:00:00:04'] as $i => $mac) {
            Subscription::create(['shop_id' => $shop->id, 'package_id' => $package->id, 'mac_address' => $mac, 'starts_at' => now()->subMinutes(10), 'expires_at' => now()->addDay()]);
        }
        // Only one of the four actually logged in.
        DB::table('radacct')->insert(['acctsessionid' => 's1', 'acctuniqueid' => 'u1', 'username' => 'AA:00:00:00:00:01', 'nasipaddress' => '10.8.0.12', 'acctstarttime' => now()->subMinutes(9)]);

        Artisan::call('hotspot:health-check');

        Notification::assertSentTo($super, ServiceHealthNotification::class, fn ($n) => str_contains($n->title, 'Bebeji') && str_contains($n->title, 'Acme ISP') && str_contains($n->body, '3 of 4'));
        Notification::assertNotSentTo($tenantAdmin, ServiceHealthNotification::class);
    }

    public function test_healthy_logins_do_not_alert(): void
    {
        Notification::fake();
        [$tenant] = $this->users();
        $this->services('active');
        $shop = Shop::create(['tenant_id' => $tenant->id, 'name' => 'Main']);
        $package = Package::create(['shop_id' => $shop->id, 'name' => 'Daily', 'price' => 500, 'currency' => 'NGN', 'limit_uptime_seconds' => 86400, 'speed_limit_profile' => '5M/5M', 'is_active' => true]);

        foreach (['BB:00:00:00:00:01', 'BB:00:00:00:00:02', 'BB:00:00:00:00:03'] as $i => $mac) {
            Subscription::create(['shop_id' => $shop->id, 'package_id' => $package->id, 'mac_address' => $mac, 'starts_at' => now()->subMinutes(10), 'expires_at' => now()->addDay()]);
            DB::table('radacct')->insert(['acctsessionid' => "s{$i}", 'acctuniqueid' => "u{$i}", 'username' => $mac, 'nasipaddress' => '10.8.0.12', 'acctstarttime' => now()->subMinutes(9)]);
        }

        Artisan::call('hotspot:health-check');

        Notification::assertNothingSent();
    }

    public function test_customers_already_online_when_given_access_do_not_alert(): void
    {
        // 2026-12-27: trial users who buy a plan (or top up) keep their
        // existing session, which started before the new access did.
        Notification::fake();
        [$tenant] = $this->users();
        $this->services('active');
        $shop = Shop::create(['tenant_id' => $tenant->id, 'name' => 'Maidata']);
        $package = Package::create(['shop_id' => $shop->id, 'name' => 'Daily', 'price' => 500, 'currency' => 'NGN', 'limit_uptime_seconds' => 86400, 'speed_limit_profile' => '5M/5M', 'is_active' => true]);

        foreach (['CC:00:00:00:00:01', 'CC:00:00:00:00:02', 'CC:00:00:00:00:03'] as $i => $mac) {
            Subscription::create(['shop_id' => $shop->id, 'package_id' => $package->id, 'mac_address' => $mac, 'starts_at' => now()->subMinutes(10), 'expires_at' => now()->addDay()]);
            DB::table('radacct')->insert(['acctsessionid' => "t{$i}", 'acctuniqueid' => "v{$i}", 'username' => $mac, 'nasipaddress' => '10.8.0.12', 'acctstarttime' => now()->subHour(), 'acctupdatetime' => now()->subMinutes(3)]);
        }

        Artisan::call('hotspot:health-check');

        Notification::assertNothingSent();
    }

    public function test_service_problems_setting_is_only_offered_to_super_admins(): void
    {
        [, $super, $tenantAdmin] = $this->users();

        $keys = fn (User $user) => collect($this->withToken($user->createToken('Phone')->plainTextToken)
            ->getJson('/api/notification-preferences')->assertOk()->json('events'))->pluck('key');

        $this->assertContains('service_health', $keys($super));
        $this->app['auth']->forgetGuards();
        $this->assertNotContains('service_health', $keys($tenantAdmin));
    }
}
