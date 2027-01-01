<?php

namespace Tests\Feature;

use App\Models\Package;
use App\Models\Payment;
use App\Models\Shop;
use App\Models\Tenant;
use App\Models\User;
use App\Services\PaymentReportService;
use App\Support\DisplayTime;
use App\Support\NotificationEvents;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * International step 2c: times are stored in the app zone but shown, and
 * picked, in the viewer's tenant time zone.
 */
class DisplayTimeTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_zone_follows_the_signed_in_users_tenant(): void
    {
        $tenant = Tenant::create(['company_name' => 'NY Wifi', 'owner_email' => 'ny@example.com', 'timezone' => 'America/New_York']);
        $admin = User::factory()->create(['tenant_id' => $tenant->id, 'role' => 'tenant_admin', 'is_active' => true]);
        $super = User::factory()->create(['role' => 'super_admin', 'is_active' => true]);

        $this->assertSame(config('app.timezone'), DisplayTime::zone());

        $this->actingAs($admin);
        $this->assertSame('America/New_York', DisplayTime::zone());

        $this->actingAs($super);
        $this->assertSame(config('app.timezone'), DisplayTime::zone());

        DisplayTime::run('Asia/Tokyo', fn () => $this->assertSame('Asia/Tokyo', DisplayTime::zone()));
        $this->assertSame(config('app.timezone'), DisplayTime::zone());
    }

    public function test_display_conversion_never_changes_the_stored_value(): void
    {
        $stored = Carbon::parse('2027-01-01 10:00:00', 'Africa/Lagos');

        $this->assertSame('2027-01-01 04:00', $stored->displayTz('America/New_York')->format('Y-m-d H:i'));
        $this->assertSame('2027-01-01 10:00', $stored->format('Y-m-d H:i'));
    }

    public function test_form_input_is_read_in_local_time_and_stored_in_app_time(): void
    {
        $data = DisplayTime::formTimesToApp(
            ['starts_at' => '2027-01-01T08:00', 'expires_at' => null, 'name' => 'x'],
            ['starts_at', 'expires_at'],
            'America/New_York',
        );

        $this->assertSame('2027-01-01 14:00:00', $data['starts_at']);
        $this->assertNull($data['expires_at']);
        $this->assertSame('x', $data['name']);

        $this->assertSame(
            '2027-01-01T08:00',
            DisplayTime::toInput(Carbon::parse('2027-01-01 14:00:00', 'Africa/Lagos'), 'America/New_York'),
        );
    }

    public function test_report_today_uses_the_tenants_calendar_day(): void
    {
        // 20:00 in Lagos is already 04:00 the next morning in Tokyo.
        Carbon::setTestNow(Carbon::parse('2027-01-01 20:00:00', 'Africa/Lagos'));
        $tenant = Tenant::create(['company_name' => 'Tokyo Wifi', 'owner_email' => 'tk@example.com', 'timezone' => 'Asia/Tokyo']);
        $this->actingAs(User::factory()->create(['tenant_id' => $tenant->id, 'role' => 'tenant_admin', 'is_active' => true]));

        $filters = app(PaymentReportService::class)->filters(['preset' => 'today']);

        $this->assertSame('2027-01-02', $filters['from']);
        $this->assertSame('2027-01-02', $filters['to']);
        // Query bounds are app-zone instants: Tokyo midnight = 16:00 Lagos the day before.
        $this->assertSame('2027-01-01 16:00:00', $filters['from_date']->format('Y-m-d H:i:s'));
        $this->assertSame(config('app.timezone'), $filters['from_date']->getTimezone()->getName());
    }

    public function test_payments_page_shows_times_in_the_tenants_zone(): void
    {
        $tenant = Tenant::create(['company_name' => 'NY Wifi', 'owner_email' => 'ny@example.com', 'timezone' => 'America/New_York']);
        $shop = Shop::create(['tenant_id' => $tenant->id, 'name' => 'Times Square']);
        $package = Package::create([
            'shop_id' => $shop->id, 'name' => 'Hour', 'price' => 5, 'currency' => 'USD',
            'limit_uptime_seconds' => 3600, 'speed_limit_profile' => '5M/5M', 'is_active' => true,
        ]);
        $paidAt = now()->setTime(10, 0);
        Payment::create([
            'shop_id' => $shop->id, 'package_id' => $package->id, 'provider' => 'stripe', 'tx_ref' => 'TZ-REF',
            'amount' => 5, 'currency' => 'USD', 'status' => 'successful', 'paid_at' => $paidAt,
        ]);
        $admin = User::factory()->create(['tenant_id' => $tenant->id, 'role' => 'tenant_admin', 'is_active' => true]);

        $local = $paidAt->copy()->setTimezone('America/New_York')->format('M j, Y g:i A');

        $this->actingAs($admin)
            ->get(route('admin.payments.index'))
            ->assertOk()
            ->assertSee($local)
            ->assertDontSee($paidAt->format('M j, Y g:i A'));
    }

    public function test_quiet_hours_use_the_users_own_time_zone(): void
    {
        $tenant = Tenant::create(['company_name' => 'NY Wifi', 'owner_email' => 'ny@example.com', 'timezone' => 'America/New_York']);
        $user = User::factory()->create([
            'tenant_id' => $tenant->id, 'role' => 'tenant_admin', 'is_active' => true,
            'quiet_hours_start' => '22:00', 'quiet_hours_end' => '07:00',
        ]);

        // 05:00 Lagos = 23:00 the night before in New York: quiet.
        $this->assertTrue(NotificationEvents::inQuietHours($user, Carbon::parse('2027-01-02 05:00:00', 'Africa/Lagos')));
        // 14:00 Lagos = 08:00 New York: not quiet.
        $this->assertFalse(NotificationEvents::inQuietHours($user, Carbon::parse('2027-01-02 14:00:00', 'Africa/Lagos')));
    }
}
