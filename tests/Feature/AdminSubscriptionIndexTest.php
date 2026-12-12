<?php

namespace Tests\Feature;

use App\Livewire\Admin\SubscriptionsIndex;
use App\Models\Package;
use App\Models\Payment;
use App\Models\Shop;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Models\User;
use App\Services\RadiusProvisioningService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

class AdminSubscriptionIndexTest extends TestCase
{
    use RefreshDatabase;

    public function test_application_timezone_defaults_to_lagos(): void
    {
        $this->assertSame('Africa/Lagos', config('app.timezone'));
    }

    public function test_super_admin_can_view_access_report_across_tenants(): void
    {
        [$ownSubscription] = $this->subscriptionFixture('Own Tenant', 'own@example.com', 'Own Shop', 'AA:BB:CC:DD:EE:01', true);
        [$otherSubscription] = $this->subscriptionFixture('Other Tenant', 'other@example.com', 'Other Shop', 'AA:BB:CC:DD:EE:02', false);
        $user = User::factory()->create([
            'role' => 'super_admin',
            'is_active' => true,
        ]);

        $this->actingAs($user)
            ->get(route('admin.subscriptions.index'))
            ->assertOk()
            ->assertSee($ownSubscription->mac_address)
            ->assertSee($otherSubscription->mac_address)
            ->assertSee('Active now')
            ->assertSee('Test access');
    }

    public function test_tenant_admin_only_sees_own_access_records(): void
    {
        [$ownSubscription, $ownTenant] = $this->subscriptionFixture('Own Tenant', 'own@example.com', 'Own Shop', 'AA:BB:CC:DD:EE:03', true);
        [$otherSubscription] = $this->subscriptionFixture('Other Tenant', 'other@example.com', 'Other Shop', 'AA:BB:CC:DD:EE:04', true);
        $user = User::factory()->create([
            'tenant_id' => $ownTenant->id,
            'role' => 'tenant_admin',
            'is_active' => true,
        ]);

        $this->actingAs($user)
            ->get(route('admin.subscriptions.index'))
            ->assertOk()
            ->assertSee($ownSubscription->mac_address)
            ->assertDontSee($otherSubscription->mac_address)
            ->assertSee('Own Shop')
            ->assertDontSee('Other Shop');
    }

    public function test_access_report_can_filter_by_status_source_and_search(): void
    {
        [$activeSubscription, $tenant] = $this->subscriptionFixture('Own Tenant', 'own@example.com', 'Main Hall', 'AA:BB:CC:DD:EE:05', true, 'Active Plan');
        [$expiredSubscription] = $this->subscriptionFixture('Own Tenant', 'own@example.com', 'Main Hall', 'AA:BB:CC:DD:EE:06', false, 'Expired Plan', $tenant);
        $user = User::factory()->create([
            'tenant_id' => $tenant->id,
            'role' => 'tenant_admin',
            'is_active' => true,
        ]);

        $this->actingAs($user)
            ->get(route('admin.subscriptions.index', [
                'status' => 'active',
                'source' => 'paid',
                'search' => 'Active Plan',
            ]))
            ->assertOk()
            ->assertSee($activeSubscription->mac_address)
            ->assertDontSee($expiredSubscription->mac_address);
    }

    /**
     * "churn/at-risk signal... count of hotspot subscriptions expiring in
     * the next 24h" (2026-12-12 dashboard oversight pass) -- the new
     * expiring_soon status value this feeds the Dashboard's "Needs Your
     * Attention" tile through.
     */
    public function test_access_report_can_filter_by_expiring_soon_status(): void
    {
        $tenant = Tenant::create(['company_name' => 'Soon Tenant', 'owner_email' => 'soon@example.com']);
        $shop = Shop::create(['tenant_id' => $tenant->id, 'name' => 'Soon Shop']);
        $package = Package::create([
            'shop_id' => $shop->id, 'name' => 'Daily', 'price' => 500, 'currency' => 'NGN',
            'limit_uptime_seconds' => 86400, 'speed_limit_profile' => '5M/5M', 'is_active' => true,
        ]);
        $dueSoon = Subscription::create([
            'shop_id' => $shop->id, 'package_id' => $package->id, 'mac_address' => 'AA:BB:CC:DD:EE:20',
            'starts_at' => now()->subHour(), 'expires_at' => now()->addHours(2),
        ]);
        $notYetDue = Subscription::create([
            'shop_id' => $shop->id, 'package_id' => $package->id, 'mac_address' => 'AA:BB:CC:DD:EE:21',
            'starts_at' => now(), 'expires_at' => now()->addDays(3),
        ]);
        $alreadyExpired = Subscription::create([
            'shop_id' => $shop->id, 'package_id' => $package->id, 'mac_address' => 'AA:BB:CC:DD:EE:22',
            'starts_at' => now()->subDays(2), 'expires_at' => now()->subHour(),
        ]);
        $user = User::factory()->create(['tenant_id' => $tenant->id, 'role' => 'tenant_admin', 'is_active' => true]);

        $this->actingAs($user)
            ->get(route('admin.subscriptions.index', ['status' => 'expiring_soon']))
            ->assertOk()
            ->assertSee($dueSoon->mac_address)
            ->assertDontSee($notYetDue->mac_address)
            ->assertDontSee($alreadyExpired->mac_address);
    }

    public function test_access_report_can_filter_by_start_date_presets_and_custom_range(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-07-19 12:00:00'));

        try {
            [$recentSubscription, $tenant] = $this->subscriptionFixture('Date Tenant', 'date@example.com', 'Recent Shop', 'AA:BB:CC:DD:EE:10', true, 'Recent Plan');
            [$oldSubscription] = $this->subscriptionFixture('Date Tenant', 'date@example.com', 'Old Shop', 'AA:BB:CC:DD:EE:11', true, 'Old Plan', $tenant);
            $oldSubscription->update([
                'starts_at' => '2026-07-01 10:00:00',
                'expires_at' => '2026-07-01 11:00:00',
            ]);

            $user = User::factory()->create([
                'role' => 'super_admin',
                'is_active' => true,
            ]);

            $this->actingAs($user)
                ->get(route('admin.subscriptions.index', [
                    'preset' => 'last_7_days',
                ]))
                ->assertOk()
                ->assertSee('7 days')
                ->assertSee('2026-07-13')
                ->assertSee('2026-07-19')
                ->assertSee($recentSubscription->mac_address)
                ->assertDontSee($oldSubscription->mac_address)
                ->assertDontSee('Old Shop');

            $this->actingAs($user)
                ->get(route('admin.subscriptions.index', [
                    'from' => '2026-07-01',
                    'to' => '2026-07-02',
                ]))
                ->assertOk()
                ->assertSee($oldSubscription->mac_address)
                ->assertDontSee($recentSubscription->mac_address);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_tenant_admin_can_export_filtered_access_report(): void
    {
        [$ownSubscription, $ownTenant] = $this->subscriptionFixture('Own Export Tenant', 'own-export@example.com', 'Own Export Shop', 'AA:BB:CC:DD:EE:07', true, 'Export Plan');
        [$expiredSubscription] = $this->subscriptionFixture('Own Export Tenant', 'own-export@example.com', 'Own Export Shop', 'AA:BB:CC:DD:EE:08', false, 'Expired Export Plan', $ownTenant);
        [$otherSubscription] = $this->subscriptionFixture('Other Export Tenant', 'other-export@example.com', 'Other Export Shop', 'AA:BB:CC:DD:EE:09', true, 'Other Export Plan');
        $user = User::factory()->create([
            'tenant_id' => $ownTenant->id,
            'role' => 'tenant_admin',
            'is_active' => true,
        ]);

        $response = $this->actingAs($user)
            ->get(route('admin.subscriptions.export', [
                'from' => now()->startOfMonth()->toDateString(),
                'to' => now()->endOfDay()->toDateString(),
                'status' => 'active',
                'source' => 'paid',
                'search' => 'Export Plan',
            ]));

        $response
            ->assertOk()
            ->assertHeader('content-type', 'text/csv; charset=UTF-8');

        $content = $response->streamedContent();

        $this->assertStringContainsString('Access Report', $content);
        $this->assertStringContainsString('From,'.now()->startOfMonth()->toDateString(), $content);
        $this->assertStringContainsString('To,'.now()->endOfDay()->toDateString(), $content);
        $this->assertStringContainsString('Status,active', $content);
        $this->assertStringContainsString('Source,paid', $content);
        $this->assertStringContainsString('Search,"Export Plan"', $content);
        $this->assertStringContainsString('"MAC Address",Package,Shop,Tenant,Source,"Payment Ref",Status', $content);
        $this->assertStringContainsString($ownSubscription->mac_address, $content);
        $this->assertStringContainsString('"Export Plan","Own Export Shop","Own Export Tenant",Paid', $content);
        $this->assertStringContainsString(',Active,', $content);
        $this->assertStringContainsString(',No,5M/5M,', $content);
        $this->assertStringNotContainsString($expiredSubscription->mac_address, $content);
        $this->assertStringNotContainsString($otherSubscription->mac_address, $content);
        $this->assertStringNotContainsString('Other Export Shop', $content);
    }

    public function test_access_report_shows_radius_upload_download_and_total_transfer(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-07-21 10:00:00'));

        try {
            [$subscription, $tenant] = $this->subscriptionFixture('Usage Tenant', 'usage@example.com', 'Usage Shop', 'AA:BB:CC:DD:EE:40', true, 'Usage Plan');
            $subscription->update([
                'starts_at' => now()->subMinutes(30),
                'expires_at' => now()->addMinutes(30),
            ]);

            DB::table('radacct')->insert([
                [
                    'acctsessionid' => 'usage-session-1',
                    'acctuniqueid' => 'usage-unique-1',
                    'username' => $subscription->mac_address,
                    'nasipaddress' => '10.8.0.10',
                    'acctstarttime' => now()->subMinutes(20),
                    'acctinputoctets' => 1048576,
                    'acctoutputoctets' => 2097152,
                    'callingstationid' => $subscription->mac_address,
                ],
                [
                    'acctsessionid' => 'usage-session-2',
                    'acctuniqueid' => 'usage-unique-2',
                    'username' => $subscription->mac_address,
                    'nasipaddress' => '10.8.0.10',
                    'acctstarttime' => now()->subMinutes(10),
                    'acctinputoctets' => 524288,
                    'acctoutputoctets' => 524288,
                    'callingstationid' => $subscription->mac_address,
                ],
                [
                    'acctsessionid' => 'outside-window',
                    'acctuniqueid' => 'outside-window',
                    'username' => $subscription->mac_address,
                    'nasipaddress' => '10.8.0.10',
                    'acctstarttime' => now()->subHours(2),
                    'acctinputoctets' => 999999,
                    'acctoutputoctets' => 999999,
                    'callingstationid' => $subscription->mac_address,
                ],
            ]);

            $user = User::factory()->create([
                'tenant_id' => $tenant->id,
                'role' => 'tenant_admin',
                'is_active' => true,
            ]);

            $this->actingAs($user)
                ->get(route('admin.subscriptions.index'))
                ->assertOk()
                ->assertSee('Transfer')
                ->assertSee('4.0 MB')
                ->assertSee('Down 2.5 MB')
                ->assertSee('Up 1.5 MB')
                ->assertSee('2 RADIUS sessions');
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_access_report_deep_inspect_shows_radius_session_activity(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-07-21 10:00:00'));

        try {
            [$subscription, $tenant] = $this->subscriptionFixture('Inspect Tenant', 'inspect@example.com', 'Inspect Shop', 'AA:BB:CC:DD:EE:42', true, 'Inspect Plan');
            $subscription->update([
                'starts_at' => now()->subMinutes(30),
                'expires_at' => now()->addMinutes(30),
            ]);

            DB::table('radacct')->insert([
                'acctsessionid' => 'inspect-session',
                'acctuniqueid' => 'inspect-unique',
                'username' => $subscription->mac_address,
                'nasipaddress' => '10.8.0.10',
                'acctstarttime' => now()->subMinutes(12),
                'acctupdatetime' => now()->subMinutes(2),
                'acctstoptime' => null,
                'acctsessiontime' => 600,
                'acctinputoctets' => 1048576,
                'acctoutputoctets' => 2097152,
                'callingstationid' => $subscription->mac_address,
                'framedipaddress' => '10.5.50.23',
                'acctterminatecause' => null,
            ]);

            $user = User::factory()->create([
                'tenant_id' => $tenant->id,
                'role' => 'tenant_admin',
                'is_active' => true,
            ]);

            Livewire::actingAs($user)
                ->test(SubscriptionsIndex::class)
                ->call('inspect', $subscription->id)
                ->assertSet('showInspectModal', true)
                ->assertSee('Access Activity')
                ->assertSee('Inspect Shop')
                ->assertSee('inspect-session')
                ->assertSee('10.5.50.23')
                ->assertSee('3.0 MB')
                ->assertSee('Down 2.0 MB')
                ->assertSee('Up 1.0 MB')
                ->assertSee('Still open / no stop');
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_access_report_export_includes_radius_usage_columns(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-07-21 10:00:00'));

        try {
            [$subscription, $tenant] = $this->subscriptionFixture('CSV Usage Tenant', 'csv-usage@example.com', 'CSV Usage Shop', 'AA:BB:CC:DD:EE:41', true, 'CSV Usage Plan');

            DB::table('radacct')->insert([
                'acctsessionid' => 'csv-usage-session',
                'acctuniqueid' => 'csv-usage-unique',
                'username' => $subscription->mac_address,
                'nasipaddress' => '10.8.0.10',
                'acctstarttime' => now()->subMinutes(5),
                'acctinputoctets' => 1000,
                'acctoutputoctets' => 2000,
                'callingstationid' => $subscription->mac_address,
            ]);

            $user = User::factory()->create([
                'tenant_id' => $tenant->id,
                'role' => 'tenant_admin',
                'is_active' => true,
            ]);

            $content = $this->actingAs($user)
                ->get(route('admin.subscriptions.export'))
                ->streamedContent();

            $this->assertStringContainsString('"Upload Bytes","Download Bytes","Total Transfer Bytes","RADIUS Sessions"', $content);
            $this->assertStringContainsString(',5M/5M,1000,2000,3000,1,', $content);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_livewire_access_report_filters_without_page_reload(): void
    {
        [$activeSubscription, $tenant] = $this->subscriptionFixture('Own Tenant', 'own@example.com', 'Main Hall', 'AA:BB:CC:DD:EE:15', true, 'Active Live Plan');
        [$expiredSubscription] = $this->subscriptionFixture('Own Tenant', 'own@example.com', 'Main Hall', 'AA:BB:CC:DD:EE:16', false, 'Expired Live Plan', $tenant);
        $user = User::factory()->create([
            'tenant_id' => $tenant->id,
            'role' => 'tenant_admin',
            'is_active' => true,
        ]);

        Livewire::actingAs($user)
            ->test(SubscriptionsIndex::class)
            ->set('status', 'active')
            ->set('source', 'paid')
            ->set('search', 'Active Live Plan')
            ->assertSee($activeSubscription->mac_address)
            ->assertDontSee($expiredSubscription->mac_address)
            ->assertSee('Paid access')
            ->call('clearFilters')
            ->assertSet('status', '')
            ->assertSet('source', '')
            ->assertSet('search', '')
            ->assertSee($expiredSubscription->mac_address);
    }

    public function test_livewire_access_report_presets_all_dates_and_export_link(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-07-19 12:00:00'));

        try {
            [$recentSubscription, $tenant] = $this->subscriptionFixture('Date Tenant', 'date@example.com', 'Recent Shop', 'AA:BB:CC:DD:EE:20', true, 'Recent Live Plan');
            [$oldSubscription] = $this->subscriptionFixture('Date Tenant', 'date@example.com', 'Old Shop', 'AA:BB:CC:DD:EE:21', true, 'Old Live Plan', $tenant);
            $oldSubscription->update([
                'starts_at' => '2026-07-01 10:00:00',
                'expires_at' => '2026-07-01 11:00:00',
            ]);
            $user = User::factory()->create([
                'role' => 'super_admin',
                'is_active' => true,
            ]);

            Livewire::actingAs($user)
                ->test(SubscriptionsIndex::class)
                ->call('setPreset', 'last_7_days')
                ->assertSet('preset', 'last_7_days')
                ->assertSet('from', '2026-07-13')
                ->assertSet('to', '2026-07-19')
                ->assertSee($recentSubscription->mac_address)
                ->assertDontSee($oldSubscription->mac_address)
                ->assertSee(route('admin.subscriptions.export', ['preset' => 'last_7_days']), false)
                ->call('showAllDates')
                ->assertSet('preset', '')
                ->assertSet('from', '')
                ->assertSet('to', '')
                ->assertSee($oldSubscription->mac_address);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_livewire_access_report_respects_tenant_scope(): void
    {
        [$ownSubscription, $ownTenant] = $this->subscriptionFixture('Own Live Tenant', 'own-live@example.com', 'Own Live Shop', 'AA:BB:CC:DD:EE:30', true);
        [$otherSubscription] = $this->subscriptionFixture('Other Live Tenant', 'other-live@example.com', 'Other Live Shop', 'AA:BB:CC:DD:EE:31', true);
        $user = User::factory()->create([
            'tenant_id' => $ownTenant->id,
            'role' => 'tenant_admin',
            'is_active' => true,
        ]);

        Livewire::actingAs($user)
            ->test(SubscriptionsIndex::class)
            ->assertSee($ownSubscription->mac_address)
            ->assertDontSee($otherSubscription->mac_address)
            ->assertSee('Own Live Shop')
            ->assertDontSee('Other Live Shop');
    }

    /**
     * 2026-10-09, direct request: iOS/Android's per-network MAC
     * randomization can present a genuinely different MAC on reconnect,
     * leaving an already-paid customer stuck on the payment page again.
     * Staff can retarget the same paid subscription at the device's new
     * MAC instead of a second charge -- RADIUS access must follow it.
     */
    public function test_staff_can_change_a_subscriptions_mac_address_and_radius_access_follows(): void
    {
        [$subscription, $tenant] = $this->subscriptionFixture('MAC Change Tenant', 'mac-change@example.com', 'MAC Change Shop', 'AA:BB:CC:DD:EE:50', true);
        app(RadiusProvisioningService::class)->grantSubscriptionAccess($subscription);

        $this->assertDatabaseHas('radcheck', ['username' => 'AA:BB:CC:DD:EE:50']);
        $this->assertDatabaseHas('radusergroup', ['username' => 'AA:BB:CC:DD:EE:50']);

        $user = User::factory()->create([
            'tenant_id' => $tenant->id,
            'role' => 'tenant_admin',
            'is_active' => true,
        ]);

        Livewire::actingAs($user)
            ->test(SubscriptionsIndex::class)
            ->call('inspect', $subscription->id)
            ->call('startEditingMacAddress')
            ->assertSet('editingMacAddress', true)
            ->set('newMacAddress', 'ff-ee-dd-cc-bb-aa')
            ->call('changeMacAddress')
            ->assertSet('editingMacAddress', false)
            ->assertHasNoErrors('newMacAddress');

        $this->assertSame('FF:EE:DD:CC:BB:AA', $subscription->fresh()->mac_address);
        $this->assertDatabaseHas('radcheck', ['username' => 'FF:EE:DD:CC:BB:AA']);
        $this->assertDatabaseHas('radusergroup', ['username' => 'FF:EE:DD:CC:BB:AA']);
        $this->assertDatabaseMissing('radcheck', ['username' => 'AA:BB:CC:DD:EE:50']);
        $this->assertDatabaseMissing('radusergroup', ['username' => 'AA:BB:CC:DD:EE:50']);
    }

    /**
     * 2026-10-09: a subsequent manual "Change device" should clear a
     * stale mac_recovered_from/mac_auto_recovered_at note left by an
     * EARLIER automated recovery -- otherwise staff would see an old,
     * no-longer-current "Auto-recovered from ..." line after they've
     * since intervened by hand.
     */
    public function test_manually_changing_mac_clears_a_stale_auto_recovery_note(): void
    {
        [$subscription, $tenant] = $this->subscriptionFixture('MAC Note Tenant', 'mac-note@example.com', 'MAC Note Shop', 'AA:BB:CC:DD:EE:55', true);
        $subscription->forceFill([
            'mac_recovered_from' => 'AA:BB:CC:DD:EE:00',
            'mac_auto_recovered_at' => now()->subHour(),
        ])->save();

        $user = User::factory()->create([
            'tenant_id' => $tenant->id,
            'role' => 'tenant_admin',
            'is_active' => true,
        ]);

        Livewire::actingAs($user)
            ->test(SubscriptionsIndex::class)
            ->call('inspect', $subscription->id)
            ->call('startEditingMacAddress')
            ->set('newMacAddress', 'FF:EE:DD:CC:BB:99')
            ->call('changeMacAddress')
            ->assertHasNoErrors('newMacAddress');

        $subscription->refresh();
        $this->assertNull($subscription->mac_recovered_from);
        $this->assertNull($subscription->mac_auto_recovered_at);
    }

    public function test_change_mac_address_rejects_an_invalid_mac(): void
    {
        [$subscription, $tenant] = $this->subscriptionFixture('MAC Invalid Tenant', 'mac-invalid@example.com', 'MAC Invalid Shop', 'AA:BB:CC:DD:EE:51', true);
        $user = User::factory()->create([
            'tenant_id' => $tenant->id,
            'role' => 'tenant_admin',
            'is_active' => true,
        ]);

        Livewire::actingAs($user)
            ->test(SubscriptionsIndex::class)
            ->call('inspect', $subscription->id)
            ->set('newMacAddress', 'not-a-mac')
            ->call('changeMacAddress')
            ->assertHasErrors('newMacAddress');

        $this->assertSame('AA:BB:CC:DD:EE:51', $subscription->fresh()->mac_address);
    }

    public function test_change_mac_address_rejects_a_mac_already_active_for_another_subscription_at_the_same_shop(): void
    {
        [$subscriptionOne, $tenant, $shop] = $this->subscriptionFixture('MAC Collision Tenant', 'mac-collision@example.com', 'MAC Collision Shop', 'AA:BB:CC:DD:EE:52', true);
        $subscriptionTwo = Subscription::create([
            'shop_id' => $shop->id,
            'package_id' => $subscriptionOne->package_id,
            'mac_address' => 'AA:BB:CC:DD:EE:53',
            'starts_at' => now()->subMinutes(10),
            'expires_at' => now()->addHour(),
            'is_throttled' => false,
        ]);

        $user = User::factory()->create([
            'tenant_id' => $tenant->id,
            'role' => 'tenant_admin',
            'is_active' => true,
        ]);

        Livewire::actingAs($user)
            ->test(SubscriptionsIndex::class)
            ->call('inspect', $subscriptionOne->id)
            ->set('newMacAddress', 'AA:BB:CC:DD:EE:53')
            ->call('changeMacAddress')
            ->assertHasErrors('newMacAddress');

        $this->assertSame('AA:BB:CC:DD:EE:52', $subscriptionOne->fresh()->mac_address);
        $this->assertSame('AA:BB:CC:DD:EE:53', $subscriptionTwo->fresh()->mac_address);
    }

    public function test_change_mac_address_is_blocked_across_tenants(): void
    {
        [$subscription] = $this->subscriptionFixture('MAC Cross Tenant', 'mac-cross@example.com', 'MAC Cross Shop', 'AA:BB:CC:DD:EE:54', true);
        $otherUser = User::factory()->create([
            'tenant_id' => Tenant::create(['company_name' => 'Other MAC Tenant', 'owner_email' => 'other-mac@example.com'])->id,
            'role' => 'tenant_admin',
            'is_active' => true,
        ]);

        Livewire::actingAs($otherUser)
            ->test(SubscriptionsIndex::class)
            ->call('inspect', $subscription->id)
            ->assertForbidden();
    }

    /**
     * 2026-10-09, direct request: "sort by date ASC or DEC for Access
     * window, Created". Clicking a date column header toggles that
     * column's direction; clicking a different column always starts
     * descending (newest / furthest-expiring first).
     */
    public function test_subscriptions_can_be_sorted_by_created_at_and_expires_at(): void
    {
        [$older, $tenant] = $this->subscriptionFixture('Sort Tenant', 'sort@example.com', 'Sort Shop One', 'AA:BB:CC:DD:EE:61', true);
        [$newer] = $this->subscriptionFixture('Sort Tenant', 'sort@example.com', 'Sort Shop Two', 'AA:BB:CC:DD:EE:62', true, 'One Hour Ultra', $tenant);

        $older->forceFill(['created_at' => now()->subDays(2), 'expires_at' => now()->addDays(5)])->save();
        $newer->forceFill(['created_at' => now()->subDay(), 'expires_at' => now()->addDay()])->save();

        $user = User::factory()->create([
            'tenant_id' => $tenant->id,
            'role' => 'tenant_admin',
            'is_active' => true,
        ]);

        // Default: created_at desc -- newest first.
        Livewire::actingAs($user)
            ->test(SubscriptionsIndex::class)
            ->assertSeeHtmlInOrder([$newer->mac_address, $older->mac_address]);

        // First click on created_at (already the active column) toggles to asc -- oldest first.
        Livewire::actingAs($user)
            ->test(SubscriptionsIndex::class)
            ->call('sortByColumn', 'created_at')
            ->assertSet('sortDirection', 'asc')
            ->assertSeeHtmlInOrder([$older->mac_address, $newer->mac_address]);

        // Switching to expires_at always starts desc -- furthest-expiring first.
        Livewire::actingAs($user)
            ->test(SubscriptionsIndex::class)
            ->call('sortByColumn', 'expires_at')
            ->assertSet('sortBy', 'expires_at')
            ->assertSet('sortDirection', 'desc')
            ->assertSeeHtmlInOrder([$older->mac_address, $newer->mac_address]);

        // Clicking expires_at again toggles to asc -- soonest-expiring first.
        Livewire::actingAs($user)
            ->test(SubscriptionsIndex::class)
            ->call('sortByColumn', 'expires_at')
            ->call('sortByColumn', 'expires_at')
            ->assertSet('sortDirection', 'asc')
            ->assertSeeHtmlInOrder([$newer->mac_address, $older->mac_address]);
    }

    public function test_sort_by_column_ignores_an_unknown_column(): void
    {
        [, $tenant] = $this->subscriptionFixture('Sort Guard Tenant', 'sort-guard@example.com', 'Sort Guard Shop', 'AA:BB:CC:DD:EE:63', true);
        $user = User::factory()->create([
            'tenant_id' => $tenant->id,
            'role' => 'tenant_admin',
            'is_active' => true,
        ]);

        Livewire::actingAs($user)
            ->test(SubscriptionsIndex::class)
            ->call('sortByColumn', 'payment_id')
            ->assertSet('sortBy', 'created_at')
            ->assertSet('sortDirection', 'desc');
    }

    private function subscriptionFixture(
        string $tenantName,
        string $ownerEmail,
        string $shopName,
        string $macAddress,
        bool $active,
        string $packageName = 'One Hour Ultra',
        ?Tenant $existingTenant = null
    ): array {
        $tenant = $existingTenant ?? Tenant::create([
            'company_name' => $tenantName,
            'owner_email' => $ownerEmail,
        ]);
        $shop = Shop::create([
            'tenant_id' => $tenant->id,
            'name' => $shopName,
        ]);
        $package = Package::create([
            'shop_id' => $shop->id,
            'name' => $packageName,
            'price' => 500,
            'currency' => 'NGN',
            'limit_uptime_seconds' => 3600,
            'speed_limit_profile' => '5M/5M',
            'is_active' => true,
        ]);
        $payment = $active ? Payment::create([
            'shop_id' => $shop->id,
            'package_id' => $package->id,
            'provider' => 'flutterwave',
            'tx_ref' => str_replace(':', '', $macAddress),
            'amount' => 500,
            'currency' => 'NGN',
            'status' => 'successful',
            'paid_at' => now(),
        ]) : null;
        $subscription = Subscription::create([
            'shop_id' => $shop->id,
            'package_id' => $package->id,
            'payment_id' => $payment?->id,
            'mac_address' => $macAddress,
            'starts_at' => now()->subMinutes(10),
            'expires_at' => $active ? now()->addHour() : now()->subHour(),
            'is_throttled' => ! $active,
        ]);

        return [$subscription, $tenant, $shop, $package, $payment];
    }
}
