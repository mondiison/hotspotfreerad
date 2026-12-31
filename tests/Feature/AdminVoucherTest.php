<?php

namespace Tests\Feature;

use App\Livewire\Admin\VouchersIndex;
use App\Models\BillingPlan;
use App\Models\Package;
use App\Models\Payment;
use App\Models\Router;
use App\Models\Shop;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Models\TenantBillingSubscription;
use App\Models\User;
use App\Models\Voucher;
use App\Models\VoucherBatch;
use App\Services\VoucherArchiveSettingsService;
use App\Services\VoucherManagementService;
use App\Support\VoucherPrintLayout;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;
use Tests\TestCase;

class AdminVoucherTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->createRadiusTables();
    }

    public function test_tenant_admin_can_generate_voucher_batch(): void
    {
        [$tenant, $shop, $package] = $this->fixture();
        $user = User::factory()->create([
            'tenant_id' => $tenant->id,
            'role' => 'tenant_admin',
            'is_active' => true,
        ]);

        $this->actingAs($user);

        Livewire::test(VouchersIndex::class)
            ->call('create')
            ->assertSet('showGenerateModal', true)
            ->assertSee('Generate Vouchers')
            ->set('shop_id', (string) $shop->id)
            ->set('package_id', (string) $package->id)
            ->set('name', 'Front Desk Daily')
            ->set('quantity', '5')
            ->set('code_length', '8')
            ->set('prefix', 'MMS')
            ->call('save')
            ->assertHasNoErrors()
            ->assertSee('5 vouchers generated for Front Desk Daily.');

        $batch = VoucherBatch::where('name', 'Front Desk Daily')->firstOrFail();

        $this->assertSame(5, $batch->vouchers()->count());
        $this->assertDatabaseHas('vouchers', [
            'voucher_batch_id' => $batch->id,
            'shop_id' => $shop->id,
            'package_id' => $package->id,
            'status' => 'unused',
        ]);
        $this->assertTrue($batch->vouchers->every(fn (Voucher $voucher) => str($voucher->code)->startsWith('MMS-')));
    }

    public function test_voucher_character_choice_is_used_and_remembered_per_tenant(): void
    {
        [$tenant, $shop, $package] = $this->fixture();
        $user = User::factory()->create([
            'tenant_id' => $tenant->id,
            'role' => 'tenant_admin',
            'is_active' => true,
        ]);

        $this->actingAs($user);

        Livewire::test(VouchersIndex::class)
            ->call('create')
            ->assertSet('character_set', 'alnum')
            ->set('shop_id', (string) $shop->id)
            ->set('package_id', (string) $package->id)
            ->set('name', 'Numeric batch')
            ->set('quantity', '5')
            ->set('code_length', '8')
            ->set('character_set', 'numeric')
            ->call('save')
            ->assertHasNoErrors();

        $batch = VoucherBatch::where('name', 'Numeric batch')->firstOrFail();
        $this->assertSame('numeric', $batch->character_set);
        $this->assertTrue($batch->vouchers->every(fn (Voucher $voucher) => preg_match('/^[0-9]{8}$/', $voucher->code) === 1));
        $this->assertSame('numeric', $tenant->fresh()->voucher_character_set);

        // Next time the form opens with the remembered choice.
        Livewire::test(VouchersIndex::class)
            ->call('create')
            ->assertSet('character_set', 'numeric')
            ->set('character_set', 'bogus')
            ->set('shop_id', (string) $shop->id)
            ->set('package_id', (string) $package->id)
            ->set('name', 'Bad batch')
            ->set('quantity', '1')
            ->call('save')
            ->assertHasErrors(['character_set']);
    }

    /**
     * 2026-12-11, direct follow-up: "Creating new voucher batches and
     * markSold() should also be gated" -- widens the redemption-only
     * restriction above to the two other places that put new, still-
     * sellable inventory into play. See BillingPlanLimits::
     * assertCanManageVouchers()'s own docblock.
     */
    public function test_generating_a_voucher_batch_is_blocked_while_the_tenants_platform_subscription_has_lapsed(): void
    {
        [$tenant, $shop, $package] = $this->fixture();
        $tenant->currentBillingSubscription->update(['status' => 'past_due']);
        $user = User::factory()->create([
            'tenant_id' => $tenant->id,
            'role' => 'tenant_admin',
            'is_active' => true,
        ]);

        $this->actingAs($user);

        Livewire::test(VouchersIndex::class)
            ->call('create')
            ->set('shop_id', (string) $shop->id)
            ->set('package_id', (string) $package->id)
            ->set('name', 'Lapsed Batch')
            ->set('quantity', '5')
            ->set('code_length', '8')
            ->call('save')
            ->assertHasErrors('billing');

        $this->assertDatabaseMissing('voucher_batches', ['name' => 'Lapsed Batch']);
    }

    public function test_marking_a_voucher_sold_is_blocked_while_the_tenants_platform_subscription_has_lapsed(): void
    {
        [$tenant, $shop, $package] = $this->fixture();
        $batch = VoucherBatch::create([
            'shop_id' => $shop->id,
            'package_id' => $package->id,
            'name' => 'Lapsed Sales',
            'quantity' => 1,
            'code_length' => 8,
            'status' => 'active',
        ]);
        $voucher = Voucher::create([
            'voucher_batch_id' => $batch->id,
            'shop_id' => $shop->id,
            'package_id' => $package->id,
            'code' => 'MMS-LAPSED-SALE',
            'status' => 'unused',
        ]);
        $tenant->currentBillingSubscription->update(['status' => 'past_due']);
        $user = User::factory()->create([
            'tenant_id' => $tenant->id,
            'role' => 'tenant_admin',
            'is_active' => true,
        ]);

        $this->actingAs($user);

        Livewire::test(VouchersIndex::class)
            ->call('inspect', $batch->id)
            ->call('confirmSale', $voucher->id)
            ->set('sale_amount', '900')
            ->call('markSold')
            ->assertHasErrors('billing');

        $this->assertSame('unused', $voucher->refresh()->status);
    }

    public function test_voucher_print_page_displays_compact_codes(): void
    {
        [$tenant, $shop, $package] = $this->fixture();
        $batch = VoucherBatch::create([
            'shop_id' => $shop->id,
            'package_id' => $package->id,
            'name' => 'Print Batch',
            'quantity' => 2,
            'code_length' => 8,
            'prefix' => 'MMS',
            'status' => 'active',
        ]);
        Voucher::create([
            'voucher_batch_id' => $batch->id,
            'shop_id' => $shop->id,
            'package_id' => $package->id,
            'code' => 'MMS-ABC12345',
            'status' => 'unused',
        ]);
        $user = User::factory()->create([
            'tenant_id' => $tenant->id,
            'role' => 'tenant_admin',
            'is_active' => true,
        ]);

        $this->actingAs($user)
            ->get(route('admin.voucher-batches.print', $batch))
            ->assertOk()
            ->assertSee('Print / Save PDF')
            ->assertSee('MMS-ABC12345')
            ->assertSee('@page', false);
    }

    public function test_voucher_print_page_can_filter_unused_codes_and_compress_columns(): void
    {
        [$tenant, $shop, $package] = $this->fixture();
        $batch = VoucherBatch::create([
            'shop_id' => $shop->id,
            'package_id' => $package->id,
            'name' => 'Mixed Print Batch',
            'quantity' => 2,
            'code_length' => 8,
            'prefix' => 'MMS',
            'status' => 'active',
        ]);
        Voucher::create([
            'voucher_batch_id' => $batch->id,
            'shop_id' => $shop->id,
            'package_id' => $package->id,
            'code' => 'MMS-UNUSED1',
            'status' => 'unused',
        ]);
        Voucher::create([
            'voucher_batch_id' => $batch->id,
            'shop_id' => $shop->id,
            'package_id' => $package->id,
            'code' => 'MMS-USED001',
            'status' => 'used',
            'used_at' => now(),
        ]);
        $user = User::factory()->create([
            'tenant_id' => $tenant->id,
            'role' => 'tenant_admin',
            'is_active' => true,
        ]);

        $this->actingAs($user)
            ->get(route('admin.voucher-batches.print', ['voucherBatch' => $batch, 'columns' => 5, 'status' => 'unused']))
            ->assertOk()
            ->assertSee('repeat(5', false)
            ->assertSee('Unused only')
            ->assertSee('MMS-UNUSED1')
            ->assertDontSee('MMS-USED001');
    }

    public function test_compact_and_strip_print_layouts_fit_more_vouchers_per_page(): void
    {
        [$tenant, $shop, $package] = $this->fixture();
        $batch = VoucherBatch::create([
            'shop_id' => $shop->id, 'package_id' => $package->id, 'name' => 'Compact Batch',
            'quantity' => 60, 'code_length' => 8, 'prefix' => 'CMP', 'status' => 'active',
        ]);
        foreach (range(1, 60) as $i) {
            Voucher::create([
                'voucher_batch_id' => $batch->id, 'shop_id' => $shop->id, 'package_id' => $package->id,
                'code' => sprintf('CMP-%04d', $i), 'status' => 'unused',
            ]);
        }
        $user = User::factory()->create(['tenant_id' => $tenant->id, 'role' => 'tenant_admin', 'is_active' => true]);

        $compact = VoucherPrintLayout::geometry('compact');
        $strips = VoucherPrintLayout::geometry('strips');
        $standard = VoucherPrintLayout::geometry('standard', 3);
        $this->assertGreaterThan($standard['per_page'], $compact['per_page']);
        $this->assertGreaterThan($compact['per_page'], $strips['per_page']);

        $this->actingAs($user)
            ->get(route('admin.voucher-batches.print', ['voucherBatch' => $batch, 'layout' => 'compact']))
            ->assertOk()
            ->assertSee('layout-compact', false)
            ->assertSee($compact['per_page'].' per A4 page')
            ->assertSee('CMP-0060');

        // 60 codes fit one strip page; the standard card needs several.
        $this->actingAs($user)
            ->get(route('admin.voucher-batches.print', ['voucherBatch' => $batch, 'layout' => 'strips']))
            ->assertOk()
            ->assertSee('1 page');

        $this->actingAs($user)
            ->get(route('admin.voucher-batches.print', ['voucherBatch' => $batch, 'layout' => 'bogus']))
            ->assertSessionHasErrors('layout');
    }

    public function test_voucher_dashboard_filters_used_codes_by_shop_and_date_range(): void
    {
        [$tenant, $shop, $package] = $this->fixture();
        $otherShop = Shop::create([
            'tenant_id' => $tenant->id,
            'name' => 'Annex',
        ]);
        $batch = VoucherBatch::create([
            'shop_id' => $shop->id,
            'package_id' => $package->id,
            'name' => 'July Batch',
            'quantity' => 1,
            'code_length' => 8,
            'status' => 'active',
        ]);
        Voucher::create([
            'voucher_batch_id' => $batch->id,
            'shop_id' => $shop->id,
            'package_id' => $package->id,
            'code' => 'MMS-JULY01',
            'status' => 'used',
            'used_at' => now()->setDate(2026, 7, 10),
        ]);
        $otherBatch = VoucherBatch::create([
            'shop_id' => $otherShop->id,
            'package_id' => $package->id,
            'name' => 'Annex Batch',
            'quantity' => 1,
            'code_length' => 8,
            'status' => 'active',
        ]);
        Voucher::create([
            'voucher_batch_id' => $otherBatch->id,
            'shop_id' => $otherShop->id,
            'package_id' => $package->id,
            'code' => 'MMS-ANNEX1',
            'status' => 'used',
            'used_at' => now()->setDate(2026, 7, 10),
        ]);
        $user = User::factory()->create([
            'tenant_id' => $tenant->id,
            'role' => 'tenant_admin',
            'is_active' => true,
        ]);

        $this->actingAs($user);

        Livewire::test(VouchersIndex::class)
            ->set('shop', (string) $shop->id)
            ->set('status', 'used')
            ->set('used_from', '2026-07-01')
            ->set('used_to', '2026-07-31')
            ->assertSee('July Batch')
            ->assertDontSee('Annex Batch')
            ->assertSee('1');
    }

    public function test_tenant_admin_can_inspect_voucher_batch_codes(): void
    {
        [$tenant, $shop, $package] = $this->fixture();
        $batch = VoucherBatch::create([
            'shop_id' => $shop->id,
            'package_id' => $package->id,
            'name' => 'Inspect Batch',
            'quantity' => 2,
            'code_length' => 8,
            'status' => 'active',
            'notes' => 'Front desk cards',
        ]);
        Voucher::create([
            'voucher_batch_id' => $batch->id,
            'shop_id' => $shop->id,
            'package_id' => $package->id,
            'code' => 'MMS-UNUSED2',
            'status' => 'unused',
        ]);
        $subscription = Subscription::create([
            'shop_id' => $shop->id,
            'package_id' => $package->id,
            'mac_address' => 'AA:BB:CC:DD:EE:FF',
            'starts_at' => now(),
            'expires_at' => now()->addDay(),
            'is_throttled' => false,
        ]);
        Voucher::create([
            'voucher_batch_id' => $batch->id,
            'shop_id' => $shop->id,
            'package_id' => $package->id,
            'subscription_id' => $subscription->id,
            'code' => 'MMS-USED002',
            'status' => 'used',
            'used_mac_address' => 'AA:BB:CC:DD:EE:FF',
            'used_at' => now(),
        ]);
        $user = User::factory()->create([
            'tenant_id' => $tenant->id,
            'role' => 'tenant_admin',
            'is_active' => true,
        ]);

        $this->actingAs($user);

        Livewire::test(VouchersIndex::class)
            ->call('inspect', $batch->id)
            ->assertSet('showInspectModal', true)
            ->assertSee('Inspect Batch')
            ->assertSee('Front desk cards')
            ->assertSee('MMS-UNUSED2')
            ->assertSee('MMS-USED002')
            ->assertSee('AA:BB:CC:DD:EE:FF')
            ->assertSee('Print unused');
    }

    public function test_tenant_admin_can_export_filtered_voucher_report(): void
    {
        [$tenant, $shop, $package] = $this->fixture();
        $batch = VoucherBatch::create([
            'shop_id' => $shop->id,
            'package_id' => $package->id,
            'name' => 'Export Batch',
            'quantity' => 2,
            'code_length' => 8,
            'status' => 'active',
        ]);
        Voucher::create([
            'voucher_batch_id' => $batch->id,
            'shop_id' => $shop->id,
            'package_id' => $package->id,
            'code' => 'MMS-EXPORT-USED',
            'status' => 'used',
            'used_mac_address' => 'AA:BB:CC:DD:EE:FF',
            'used_at' => now()->setDate(2026, 7, 12),
        ]);
        Voucher::create([
            'voucher_batch_id' => $batch->id,
            'shop_id' => $shop->id,
            'package_id' => $package->id,
            'code' => 'MMS-EXPORT-UNUSED',
            'status' => 'unused',
        ]);
        $user = User::factory()->create([
            'tenant_id' => $tenant->id,
            'role' => 'tenant_admin',
            'is_active' => true,
        ]);

        $response = $this->actingAs($user)->get(route('admin.vouchers.export', [
            'status' => 'used',
            'used_from' => '2026-07-01',
            'used_to' => '2026-07-31',
        ]));

        $response->assertOk();
        $csv = $response->streamedContent();

        $this->assertStringContainsString('Voucher Report', $csv);
        $this->assertStringContainsString('MMS-EXPORT-USED', $csv);
        $this->assertStringContainsString('AA:BB:CC:DD:EE:FF', $csv);
        $this->assertStringNotContainsString('MMS-EXPORT-UNUSED', $csv);
    }

    public function test_voucher_dashboard_reports_sales_value_by_sold_date_range(): void
    {
        [$tenant, $shop, $package] = $this->fixture();
        $batch = VoucherBatch::create([
            'shop_id' => $shop->id,
            'package_id' => $package->id,
            'name' => 'Sales Value Batch',
            'quantity' => 2,
            'code_length' => 8,
            'status' => 'active',
        ]);
        Voucher::create([
            'voucher_batch_id' => $batch->id,
            'shop_id' => $shop->id,
            'package_id' => $package->id,
            'code' => 'MMS-SALE-JULY',
            'status' => 'sold',
            'sold_at' => now()->setDate(2026, 7, 12),
            'sale_amount' => 900,
        ]);
        Voucher::create([
            'voucher_batch_id' => $batch->id,
            'shop_id' => $shop->id,
            'package_id' => $package->id,
            'code' => 'MMS-SALE-AUG',
            'status' => 'sold',
            'sold_at' => now()->setDate(2026, 8, 2),
            'sale_amount' => 1200,
        ]);
        $user = User::factory()->create([
            'tenant_id' => $tenant->id,
            'role' => 'tenant_admin',
            'is_active' => true,
        ]);

        $this->actingAs($user);

        Livewire::test(VouchersIndex::class)
            ->set('sold_from', '2026-07-01')
            ->set('sold_to', '2026-07-31')
            ->assertSee('NGN 2,100.00')
            ->assertSee('NGN 900.00')
            ->assertSee('1 sold voucher(s)')
            ->assertSee('Sales Value Batch');
    }

    public function test_voucher_dashboard_shows_sales_breakdowns_by_shop_package_and_staff(): void
    {
        [$tenant, $shop, $package] = $this->fixture();
        $otherShop = Shop::create([
            'tenant_id' => $tenant->id,
            'name' => 'Annex',
        ]);
        $otherPackage = Package::create([
            'shop_id' => $otherShop->id,
            'name' => 'Hourly 1GB',
            'service_type' => 'hotspot',
            'price' => 500,
            'currency' => 'NGN',
            'limit_uptime_seconds' => 3600,
            'speed_limit_profile' => '3M/3M',
            'is_active' => true,
        ]);
        $cashier = User::factory()->create([
            'tenant_id' => $tenant->id,
            'role' => 'tenant_admin',
            'is_active' => true,
            'name' => 'Front Desk Cashier',
        ]);
        $batch = VoucherBatch::create([
            'shop_id' => $shop->id,
            'package_id' => $package->id,
            'name' => 'Breakdown Main',
            'quantity' => 1,
            'code_length' => 8,
            'status' => 'active',
        ]);
        $otherBatch = VoucherBatch::create([
            'shop_id' => $otherShop->id,
            'package_id' => $otherPackage->id,
            'name' => 'Breakdown Annex',
            'quantity' => 1,
            'code_length' => 8,
            'status' => 'active',
        ]);
        Voucher::create([
            'voucher_batch_id' => $batch->id,
            'shop_id' => $shop->id,
            'package_id' => $package->id,
            'sold_by_user_id' => $cashier->id,
            'code' => 'MMS-BREAK-MAIN',
            'status' => 'sold',
            'sold_at' => now()->setDate(2026, 7, 12),
            'sale_amount' => 1000,
        ]);
        Voucher::create([
            'voucher_batch_id' => $otherBatch->id,
            'shop_id' => $otherShop->id,
            'package_id' => $otherPackage->id,
            'sold_by_user_id' => $cashier->id,
            'code' => 'MMS-BREAK-ANNEX',
            'status' => 'sold',
            'sold_at' => now()->setDate(2026, 7, 13),
            'sale_amount' => 500,
        ]);
        $user = User::factory()->create([
            'tenant_id' => $tenant->id,
            'role' => 'tenant_admin',
            'is_active' => true,
        ]);

        $this->actingAs($user);

        Livewire::test(VouchersIndex::class)
            ->set('sold_from', '2026-07-01')
            ->set('sold_to', '2026-07-31')
            ->assertSee('Sales by Shop')
            ->assertSee('Park Area')
            ->assertSee('Annex')
            ->assertSee('Sales by Package')
            ->assertSee('Daily 5GB')
            ->assertSee('Hourly 1GB')
            ->assertSee('Sales by Staff')
            ->assertSee('Front Desk Cashier')
            ->assertSee('NGN 1,000.00')
            ->assertSee('NGN 500.00');
    }

    public function test_voucher_export_can_filter_by_sold_date_range(): void
    {
        [$tenant, $shop, $package] = $this->fixture();
        $batch = VoucherBatch::create([
            'shop_id' => $shop->id,
            'package_id' => $package->id,
            'name' => 'Sold Export Batch',
            'quantity' => 2,
            'code_length' => 8,
            'status' => 'active',
        ]);
        Voucher::create([
            'voucher_batch_id' => $batch->id,
            'shop_id' => $shop->id,
            'package_id' => $package->id,
            'code' => 'MMS-SOLD-JULY',
            'status' => 'sold',
            'sold_at' => now()->setDate(2026, 7, 12),
            'sale_amount' => 900,
            'sale_reference' => 'CASH-JULY',
        ]);
        Voucher::create([
            'voucher_batch_id' => $batch->id,
            'shop_id' => $shop->id,
            'package_id' => $package->id,
            'code' => 'MMS-SOLD-AUG',
            'status' => 'sold',
            'sold_at' => now()->setDate(2026, 8, 2),
            'sale_amount' => 1200,
            'sale_reference' => 'CASH-AUG',
        ]);
        $user = User::factory()->create([
            'tenant_id' => $tenant->id,
            'role' => 'tenant_admin',
            'is_active' => true,
        ]);

        $response = $this->actingAs($user)->get(route('admin.vouchers.export', [
            'status' => 'sold',
            'sold_from' => '2026-07-01',
            'sold_to' => '2026-07-31',
        ]));

        $response->assertOk();
        $csv = $response->streamedContent();

        $this->assertStringContainsString('"Sold From",2026-07-01', $csv);
        $this->assertStringContainsString('MMS-SOLD-JULY', $csv);
        $this->assertStringContainsString('CASH-JULY', $csv);
        $this->assertStringNotContainsString('MMS-SOLD-AUG', $csv);
    }

    public function test_tenant_admin_can_export_unused_vouchers_from_batch(): void
    {
        [$tenant, $shop, $package] = $this->fixture();
        $batch = VoucherBatch::create([
            'shop_id' => $shop->id,
            'package_id' => $package->id,
            'name' => 'Batch Export',
            'quantity' => 2,
            'code_length' => 8,
            'status' => 'active',
        ]);
        Voucher::create([
            'voucher_batch_id' => $batch->id,
            'shop_id' => $shop->id,
            'package_id' => $package->id,
            'code' => 'MMS-BATCH-UNUSED',
            'status' => 'unused',
        ]);
        Voucher::create([
            'voucher_batch_id' => $batch->id,
            'shop_id' => $shop->id,
            'package_id' => $package->id,
            'code' => 'MMS-BATCH-USED',
            'status' => 'used',
            'used_at' => now(),
        ]);
        $user = User::factory()->create([
            'tenant_id' => $tenant->id,
            'role' => 'tenant_admin',
            'is_active' => true,
        ]);

        $response = $this->actingAs($user)->get(route('admin.voucher-batches.export', [
            'voucherBatch' => $batch,
            'status' => 'unused',
        ]));

        $response->assertOk();
        $csv = $response->streamedContent();

        $this->assertStringContainsString('Voucher Batch', $csv);
        $this->assertStringContainsString('MMS-BATCH-UNUSED', $csv);
        $this->assertStringNotContainsString('MMS-BATCH-USED', $csv);
    }

    public function test_tenant_admin_can_void_unused_vouchers_in_batch(): void
    {
        [$tenant, $shop, $package] = $this->fixture();
        $batch = VoucherBatch::create([
            'shop_id' => $shop->id,
            'package_id' => $package->id,
            'name' => 'Lost Sheet',
            'quantity' => 2,
            'code_length' => 8,
            'status' => 'active',
        ]);
        $unused = Voucher::create([
            'voucher_batch_id' => $batch->id,
            'shop_id' => $shop->id,
            'package_id' => $package->id,
            'code' => 'MMS-LOST001',
            'status' => 'unused',
        ]);
        $used = Voucher::create([
            'voucher_batch_id' => $batch->id,
            'shop_id' => $shop->id,
            'package_id' => $package->id,
            'code' => 'MMS-SOLD001',
            'status' => 'used',
            'used_at' => now(),
        ]);
        $user = User::factory()->create([
            'tenant_id' => $tenant->id,
            'role' => 'tenant_admin',
            'is_active' => true,
        ]);

        $this->actingAs($user);

        Livewire::test(VouchersIndex::class)
            ->call('confirmVoid', $batch->id)
            ->assertSet('showVoidModal', true)
            ->call('voidUnused')
            ->assertSet('showVoidModal', false)
            ->assertSee('1 unused voucher(s) voided from Lost Sheet.');

        $this->assertSame('void', $unused->refresh()->status);
        $this->assertSame('used', $used->refresh()->status);
        $this->assertSame('void', $batch->refresh()->status);
    }

    public function test_tenant_admin_can_mark_unused_voucher_as_sold(): void
    {
        [$tenant, $shop, $package] = $this->fixture();
        $batch = VoucherBatch::create([
            'shop_id' => $shop->id,
            'package_id' => $package->id,
            'name' => 'Front Desk Sales',
            'quantity' => 1,
            'code_length' => 8,
            'status' => 'active',
        ]);
        $voucher = Voucher::create([
            'voucher_batch_id' => $batch->id,
            'shop_id' => $shop->id,
            'package_id' => $package->id,
            'code' => 'MMS-SALE001',
            'status' => 'unused',
        ]);
        $user = User::factory()->create([
            'tenant_id' => $tenant->id,
            'role' => 'tenant_admin',
            'is_active' => true,
        ]);

        $this->actingAs($user);

        Livewire::test(VouchersIndex::class)
            ->call('inspect', $batch->id)
            ->call('confirmSale', $voucher->id)
            ->assertSet('showSaleModal', true)
            ->set('sale_amount', '900')
            ->set('sale_reference', 'CASH-001')
            ->set('sale_notes', 'Cash paid at counter')
            ->call('markSold')
            ->assertSet('showSaleModal', false)
            ->assertSee('MMS-SALE001 marked as sold.');

        $voucher->refresh();

        $this->assertSame('sold', $voucher->status);
        $this->assertSame('900.00', (string) $voucher->sale_amount);
        $this->assertSame('CASH-001', $voucher->sale_reference);
        $this->assertSame($user->id, $voucher->sold_by_user_id);
        $this->assertNotNull($voucher->sold_at);
        $this->assertDatabaseHas('payments', [
            'voucher_id' => $voucher->id,
            'provider' => 'voucher_cash',
            'tx_ref' => 'VCH-'.str_pad((string) $voucher->id, 8, '0', STR_PAD_LEFT),
            'provider_reference' => 'CASH-001',
            'status' => 'successful',
            'amount' => 900,
        ]);
    }

    public function test_tenant_admin_can_reverse_sold_voucher_before_redemption(): void
    {
        [$tenant, $shop, $package] = $this->fixture();
        $cashier = User::factory()->create([
            'tenant_id' => $tenant->id,
            'role' => 'tenant_admin',
            'is_active' => true,
        ]);
        $batch = VoucherBatch::create([
            'shop_id' => $shop->id,
            'package_id' => $package->id,
            'name' => 'Refund Batch',
            'quantity' => 1,
            'code_length' => 8,
            'status' => 'active',
        ]);
        $voucher = Voucher::create([
            'voucher_batch_id' => $batch->id,
            'shop_id' => $shop->id,
            'package_id' => $package->id,
            'sold_by_user_id' => $cashier->id,
            'code' => 'MMS-REFUND1',
            'status' => 'sold',
            'sold_at' => now(),
            'sale_amount' => 1000,
            'sale_reference' => 'CASH-REFUND',
            'sale_notes' => 'Customer changed plan',
        ]);

        $this->actingAs($cashier);

        Livewire::test(VouchersIndex::class)
            ->call('inspect', $batch->id)
            ->call('confirmReverseSale', $voucher->id)
            ->assertSet('showReverseSaleModal', true)
            ->call('reverseSale')
            ->assertSet('showReverseSaleModal', false)
            ->assertSee('MMS-REFUND1 sale reversed and returned to unused.');

        $voucher->refresh();

        $this->assertSame('unused', $voucher->status);
        $this->assertNull($voucher->sold_by_user_id);
        $this->assertNull($voucher->sold_at);
        $this->assertNull($voucher->sale_amount);
        $this->assertNull($voucher->sale_reference);
        $this->assertNull($voucher->sale_notes);
    }

    public function test_reversing_voucher_sale_removes_it_from_successful_payments(): void
    {
        [$tenant, $shop, $package] = $this->fixture();
        $cashier = User::factory()->create([
            'tenant_id' => $tenant->id,
            'role' => 'tenant_admin',
            'is_active' => true,
        ]);
        $batch = VoucherBatch::create([
            'shop_id' => $shop->id,
            'package_id' => $package->id,
            'name' => 'Reverse Payment Batch',
            'quantity' => 1,
            'code_length' => 8,
            'status' => 'active',
        ]);
        $voucher = Voucher::create([
            'voucher_batch_id' => $batch->id,
            'shop_id' => $shop->id,
            'package_id' => $package->id,
            'code' => 'MMS-REVPAY',
            'status' => 'unused',
        ]);

        $this->actingAs($cashier);

        Livewire::test(VouchersIndex::class)
            ->call('confirmSale', $voucher->id)
            ->set('sale_amount', '1000')
            ->set('sale_reference', 'CASH-REV')
            ->call('markSold')
            ->call('confirmReverseSale', $voucher->id)
            ->call('reverseSale')
            ->assertHasNoErrors();

        $payment = Payment::where('voucher_id', $voucher->id)->firstOrFail();

        $this->assertSame('failed', $payment->status);
        $this->assertNotNull(data_get($payment->payload, 'voucher_sale_reversed_at'));
    }

    public function test_tenant_admin_cannot_reverse_used_voucher_sale(): void
    {
        [$tenant, $shop, $package] = $this->fixture();
        $batch = VoucherBatch::create([
            'shop_id' => $shop->id,
            'package_id' => $package->id,
            'name' => 'Used Sale Batch',
            'quantity' => 1,
            'code_length' => 8,
            'status' => 'active',
        ]);
        $voucher = Voucher::create([
            'voucher_batch_id' => $batch->id,
            'shop_id' => $shop->id,
            'package_id' => $package->id,
            'code' => 'MMS-USED-SALE',
            'status' => 'used',
            'sold_at' => now(),
            'sale_amount' => 1000,
            'used_at' => now(),
            'used_mac_address' => 'AA:BB:CC:DD:EE:FF',
        ]);
        $user = User::factory()->create([
            'tenant_id' => $tenant->id,
            'role' => 'tenant_admin',
            'is_active' => true,
        ]);

        $this->actingAs($user);

        Livewire::test(VouchersIndex::class)
            ->call('confirmReverseSale', $voucher->id)
            ->assertHasErrors(['reverse_sale_voucher_id']);

        $this->assertSame('used', $voucher->refresh()->status);
        $this->assertSame('1000.00', (string) $voucher->sale_amount);
    }

    public function test_voiding_unused_vouchers_keeps_sold_vouchers_redeemable(): void
    {
        [$tenant, $shop, $package] = $this->fixture();
        $batch = VoucherBatch::create([
            'shop_id' => $shop->id,
            'package_id' => $package->id,
            'name' => 'Mixed Sale Batch',
            'quantity' => 2,
            'code_length' => 8,
            'status' => 'active',
        ]);
        $unused = Voucher::create([
            'voucher_batch_id' => $batch->id,
            'shop_id' => $shop->id,
            'package_id' => $package->id,
            'code' => 'MMS-UNSOLD1',
            'status' => 'unused',
        ]);
        $sold = Voucher::create([
            'voucher_batch_id' => $batch->id,
            'shop_id' => $shop->id,
            'package_id' => $package->id,
            'code' => 'MMS-SOLD010',
            'status' => 'sold',
            'sold_at' => now(),
            'sale_amount' => 1000,
        ]);
        $user = User::factory()->create([
            'tenant_id' => $tenant->id,
            'role' => 'tenant_admin',
            'is_active' => true,
        ]);

        $this->actingAs($user);

        Livewire::test(VouchersIndex::class)
            ->call('confirmVoid', $batch->id)
            ->call('voidUnused')
            ->assertSee('1 unused voucher(s) voided from Mixed Sale Batch.');

        $this->assertSame('void', $unused->refresh()->status);
        $this->assertSame('sold', $sold->refresh()->status);
        $this->assertSame('active', $batch->refresh()->status);
    }

    public function test_hotspot_customer_can_redeem_sold_voucher(): void
    {
        [$tenant, $shop, $package] = $this->fixture();
        $router = Router::create([
            'shop_id' => $shop->id,
            'name' => 'Main Router',
            'nas_identifier' => 'shop-router',
            'wireguard_internal_ip' => '10.8.0.10',
            'shared_secret' => 'radius-secret',
        ]);
        $batch = VoucherBatch::create([
            'shop_id' => $shop->id,
            'package_id' => $package->id,
            'name' => 'Sold Batch',
            'quantity' => 1,
            'code_length' => 8,
            'status' => 'active',
        ]);
        $voucher = Voucher::create([
            'voucher_batch_id' => $batch->id,
            'shop_id' => $shop->id,
            'package_id' => $package->id,
            'code' => 'MMS-SOLD01',
            'status' => 'sold',
            'sold_at' => now(),
            'sale_amount' => 1000,
        ]);

        $this->post(route('hotspot.voucher.redeem'), [
            'mac' => 'AA:BB:CC:DD:EE:FF',
            'nasid' => $router->nas_identifier,
            'voucher_code' => 'MMS-SOLD01',
        ])
            ->assertOk()
            ->assertSee('Access provisioned');

        $voucher->refresh();

        $this->assertSame('used', $voucher->status);
        $this->assertSame('1000.00', (string) $voucher->sale_amount);
        $this->assertNotNull($voucher->subscription_id);
    }

    public function test_redeeming_sold_voucher_links_access_to_voucher_payment(): void
    {
        [$tenant, $shop, $package] = $this->fixture();
        $router = Router::create([
            'shop_id' => $shop->id,
            'name' => 'Main Router',
            'nas_identifier' => 'shop-router',
            'wireguard_internal_ip' => '10.8.0.10',
            'shared_secret' => 'radius-secret',
        ]);
        $batch = VoucherBatch::create([
            'shop_id' => $shop->id,
            'package_id' => $package->id,
            'name' => 'Sold Payment Batch',
            'quantity' => 1,
            'code_length' => 8,
            'status' => 'active',
        ]);
        $voucher = Voucher::create([
            'voucher_batch_id' => $batch->id,
            'shop_id' => $shop->id,
            'package_id' => $package->id,
            'code' => 'MMS-PAYLINK',
            'status' => 'sold',
            'sold_at' => now(),
            'sale_amount' => 1000,
        ]);
        $payment = Payment::create([
            'shop_id' => $shop->id,
            'package_id' => $package->id,
            'voucher_id' => $voucher->id,
            'provider' => 'voucher_cash',
            'tx_ref' => 'VCH-'.str_pad((string) $voucher->id, 8, '0', STR_PAD_LEFT),
            'amount' => 1000,
            'gross_amount' => 1000,
            'platform_fee_amount' => 0,
            'tenant_net_amount' => 1000,
            'commission_rate' => 0,
            'billing_model' => 'subscription',
            'currency' => 'NGN',
            'status' => 'successful',
            'paid_at' => now(),
        ]);

        $this->post(route('hotspot.voucher.redeem'), [
            'mac' => 'AA:BB:CC:DD:EE:FF',
            'nasid' => $router->nas_identifier,
            'voucher_code' => 'MMS-PAYLINK',
        ])->assertOk();

        $voucher->refresh();
        $payment->refresh();

        $this->assertSame($payment->id, $voucher->subscription->payment_id);
        $this->assertNotNull($payment->customer_id);
        $this->assertSame('AA:BB:CC:DD:EE:FF', data_get($payment->payload, 'mac'));
    }

    public function test_hotspot_customer_cannot_redeem_voided_voucher(): void
    {
        [$tenant, $shop, $package] = $this->fixture();
        $router = Router::create([
            'shop_id' => $shop->id,
            'name' => 'Main Router',
            'nas_identifier' => 'shop-router',
            'wireguard_internal_ip' => '10.8.0.10',
            'shared_secret' => 'radius-secret',
        ]);
        $batch = VoucherBatch::create([
            'shop_id' => $shop->id,
            'package_id' => $package->id,
            'name' => 'Voided Batch',
            'quantity' => 1,
            'code_length' => 8,
            'status' => 'void',
        ]);
        Voucher::create([
            'voucher_batch_id' => $batch->id,
            'shop_id' => $shop->id,
            'package_id' => $package->id,
            'code' => 'MMS-VOID01',
            'status' => 'void',
        ]);

        $this->post(route('hotspot.voucher.redeem'), [
            'mac' => 'AA:BB:CC:DD:EE:FF',
            'nasid' => $router->nas_identifier,
            'voucher_code' => 'MMS-VOID01',
        ])
            ->assertSessionHasErrors([
                'voucher_code' => 'This voucher has been voided. Please contact the hotspot operator.',
            ]);
    }

    public function test_hotspot_customer_can_redeem_unused_voucher(): void
    {
        [$tenant, $shop, $package] = $this->fixture();
        $router = Router::create([
            'shop_id' => $shop->id,
            'name' => 'Main Router',
            'nas_identifier' => 'shop-router',
            'wireguard_internal_ip' => '10.8.0.10',
            'shared_secret' => 'radius-secret',
        ]);
        $batch = VoucherBatch::create([
            'shop_id' => $shop->id,
            'package_id' => $package->id,
            'name' => 'Redeem Batch',
            'quantity' => 1,
            'code_length' => 8,
            'status' => 'active',
        ]);
        $voucher = Voucher::create([
            'voucher_batch_id' => $batch->id,
            'shop_id' => $shop->id,
            'package_id' => $package->id,
            'code' => 'MMS-REDEEM1',
            'status' => 'unused',
        ]);

        $this->post(route('hotspot.voucher.redeem'), [
            'mac' => 'AA:BB:CC:DD:EE:FF',
            'nasid' => $router->nas_identifier,
            'voucher_code' => 'mms-redeem1',
            'link-login' => 'http://hotspot.local/login',
        ])
            ->assertOk()
            ->assertSee('Access provisioned')
            ->assertSee('http://hotspot.local/login', false);

        $voucher->refresh();

        $this->assertSame('used', $voucher->status);
        $this->assertSame('AA:BB:CC:DD:EE:FF', $voucher->used_mac_address);
        $this->assertNotNull($voucher->subscription_id);
        $this->assertDatabaseHas('radcheck', [
            'username' => 'AA:BB:CC:DD:EE:FF',
            'attribute' => 'Cleartext-Password',
        ]);
        $this->assertDatabaseHas('radusergroup', [
            'username' => 'AA:BB:CC:DD:EE:FF',
            'groupname' => $package->refresh()->radius_group_name,
        ]);

        // 2026-10-16, direct report ("used voucher are not marked as sells
        // transaction"): a voucher redeemed directly, with no prior
        // markSold() call, must still create a real Payment row -- at the
        // package's own listed price, never a freely-typed figure -- so it
        // shows up in Sales/Payment reports the same as any other sale.
        $voucher->loadMissing('payment');
        $this->assertNotNull($voucher->payment);
        $this->assertSame('voucher_cash', $voucher->payment->provider);
        $this->assertSame('successful', $voucher->payment->status);
        $this->assertEquals(1000, $voucher->payment->amount);
        $this->assertNotNull($voucher->payment->paid_at);
        $this->assertSame($voucher->payment->id, $voucher->subscription->payment_id);
    }

    /**
     * 2026-12-11, direct request: "instead of voiding unused voucher which
     * already cost to print why not restrict them from activating unused
     * voucher" -- a tenant whose own platform subscription has lapsed
     * can't have a customer redeem an already-printed voucher, but the
     * voucher itself is never destroyed (unlike the Client-tier's own
     * void-on-lapse mechanism) -- it starts working again the moment the
     * tenant renews.
     */
    public function test_voucher_redemption_is_blocked_while_the_tenants_platform_subscription_has_lapsed(): void
    {
        [$tenant, $shop, $package] = $this->fixture();
        $tenant->currentBillingSubscription->update(['status' => 'past_due']);
        $router = Router::create([
            'shop_id' => $shop->id,
            'name' => 'Lapsed Tenant Router',
            'nas_identifier' => 'lapsed-router',
            'wireguard_internal_ip' => '10.8.0.30',
            'shared_secret' => 'radius-secret',
        ]);
        $batch = VoucherBatch::create([
            'shop_id' => $shop->id,
            'package_id' => $package->id,
            'name' => 'Lapsed Batch',
            'quantity' => 1,
            'code_length' => 8,
            'status' => 'active',
        ]);
        $voucher = Voucher::create([
            'voucher_batch_id' => $batch->id,
            'shop_id' => $shop->id,
            'package_id' => $package->id,
            'code' => 'MMS-LAPSED1',
            'status' => 'unused',
        ]);

        $this->post(route('hotspot.voucher.redeem'), [
            'mac' => 'AA:BB:CC:DD:EE:FF',
            'nasid' => $router->nas_identifier,
            'voucher_code' => 'MMS-LAPSED1',
        ])
            ->assertSessionHasErrors([
                'voucher_code' => 'This voucher cannot be activated right now. Please contact the hotspot operator.',
            ]);

        // The voucher itself is untouched -- still unused, still redeemable
        // later -- not voided the way a lapsed Client's own vouchers are.
        $this->assertSame('unused', $voucher->refresh()->status);

        // Renewing the tenant's subscription makes the exact same,
        // never-touched voucher redeemable again with no other change.
        $tenant->currentBillingSubscription->update(['status' => 'active']);

        $this->post(route('hotspot.voucher.redeem'), [
            'mac' => 'AA:BB:CC:DD:EE:FF',
            'nasid' => $router->nas_identifier,
            'voucher_code' => 'MMS-LAPSED1',
        ])->assertOk()->assertSee('Access provisioned');

        $this->assertSame('used', $voucher->refresh()->status);
    }

    public function test_hotspot_portal_shows_voucher_entry(): void
    {
        [$tenant, $shop, $package] = $this->fixture();
        $router = Router::create([
            'shop_id' => $shop->id,
            'name' => 'Main Router',
            'nas_identifier' => 'shop-router',
            'wireguard_internal_ip' => '10.8.0.10',
            'shared_secret' => 'radius-secret',
        ]);

        $this->get('/hotspot/portal?mac=AA:BB:CC:DD:EE:FF&nasid='.$router->nas_identifier)
            ->assertOk()
            ->assertSee('Have a voucher?')
            ->assertSee(route('hotspot.voucher.redeem'), false);
    }

    /**
     * 2026-12-11, direct live report ("purchased voucher still appear under
     * unused, by default since someone has already purchase it, it should
     * not be with unused voucher that has not been sold"): a voucher
     * created via VoucherManagementService::createVoucherForPayment()
     * (the "buy as voucher" checkout / recovery-voucher path) stays DB
     * status 'unused' right up until it's redeemed -- correct for redeem()
     * itself, but it used to be indistinguishable from genuinely unsold
     * batch inventory everywhere this page counted/filtered "Unused".
     */
    public function test_a_purchased_but_unclaimed_voucher_is_excluded_from_unused_and_counted_separately(): void
    {
        [$tenant, $shop, $package] = $this->fixture();
        $user = User::factory()->create([
            'tenant_id' => $tenant->id,
            'role' => 'tenant_admin',
            'is_active' => true,
        ]);

        // A genuinely unsold batch voucher -- never touched by any payment.
        $unsoldBatch = VoucherBatch::create([
            'shop_id' => $shop->id,
            'package_id' => $package->id,
            'name' => 'Printed Batch',
            'quantity' => 1,
            'code_length' => 8,
            'status' => 'active',
        ]);
        Voucher::create([
            'voucher_batch_id' => $unsoldBatch->id,
            'shop_id' => $shop->id,
            'package_id' => $package->id,
            'code' => 'MMS-UNSOLD1',
            'status' => 'unused',
        ]);

        // A voucher bought online but not yet redeemed -- same DB status
        // 'unused', but linked to a successful payment.
        $payment = Payment::create([
            'shop_id' => $shop->id,
            'package_id' => $package->id,
            'provider' => 'flutterwave',
            'tx_ref' => 'HSF-AWAITING-1',
            'amount' => 1000,
            'gross_amount' => 1000,
            'platform_fee_amount' => 0,
            'tenant_net_amount' => 1000,
            'commission_rate' => 0,
            'billing_model' => 'subscription',
            'currency' => 'NGN',
            'status' => 'successful',
            'paid_at' => now(),
        ]);
        app(VoucherManagementService::class)->createVoucherForPayment(
            $payment,
            'Voucher purchase -- HSF-AWAITING-1',
            'BUY',
        );

        $component = Livewire::actingAs($user)->test(VouchersIndex::class);

        $component->assertViewHas('summary', fn ($summary) => $summary['unused'] === 1 && $summary['awaiting_redemption'] === 1);

        $component->call('filterBy', 'unused')
            ->assertSee('Printed Batch')
            ->assertDontSee('Voucher purchase -- HSF-AWAITING-1');

        $component->call('filterBy', 'awaiting_redemption')
            ->assertDontSee('Printed Batch')
            ->assertSee('Voucher purchase -- HSF-AWAITING-1');
    }

    /**
     * 2026-12-11, direct request ("how do we handle voucher batches that
     * have been used completely, it should be deleted with confirmation
     * and typing something on screen to confirm... archived for maximum of
     * set days by superadmin then it'll be deleted. tenant admin should be
     * able to restore archived batch").
     */
    public function test_tenant_admin_can_archive_an_exhausted_batch_with_matching_confirmation_code(): void
    {
        [$tenant, $shop, $package] = $this->fixture();
        $user = User::factory()->create(['tenant_id' => $tenant->id, 'role' => 'tenant_admin', 'is_active' => true]);
        $batch = VoucherBatch::create([
            'shop_id' => $shop->id, 'package_id' => $package->id, 'name' => 'Exhausted Batch',
            'quantity' => 1, 'code_length' => 8, 'status' => 'active',
        ]);
        Voucher::create([
            'voucher_batch_id' => $batch->id, 'shop_id' => $shop->id, 'package_id' => $package->id,
            'code' => 'MMS-USED1', 'status' => 'used', 'used_at' => now(),
        ]);

        $component = Livewire::actingAs($user)
            ->test(VouchersIndex::class)
            ->call('confirmArchive', $batch->id)
            ->assertSet('showArchiveModal', true);

        $this->assertNotEmpty($component->get('archiveChallengeCode'));
        $this->assertSame(6, strlen($component->get('archiveChallengeCode')));

        $component
            ->set('archiveConfirmationCode', 'wrong1')
            ->call('archiveBatch')
            ->assertHasErrors('confirmation');

        $this->assertNull($batch->refresh()->archived_at);

        $component
            ->set('archiveConfirmationCode', $component->get('archiveChallengeCode'))
            ->call('archiveBatch')
            ->assertSet('showArchiveModal', false);

        $this->assertNotNull($batch->refresh()->archived_at);
        $this->assertDatabaseHas('security_activities', [
            'user_id' => $user->id,
            'action' => 'voucher_batch_archived',
        ]);
    }

    public function test_archive_confirmation_code_is_case_insensitive(): void
    {
        [$tenant, $shop, $package] = $this->fixture();
        $user = User::factory()->create(['tenant_id' => $tenant->id, 'role' => 'tenant_admin', 'is_active' => true]);
        $batch = VoucherBatch::create([
            'shop_id' => $shop->id, 'package_id' => $package->id, 'name' => 'Case Batch',
            'quantity' => 1, 'code_length' => 8, 'status' => 'active',
        ]);
        Voucher::create([
            'voucher_batch_id' => $batch->id, 'shop_id' => $shop->id, 'package_id' => $package->id,
            'code' => 'MMS-USED2', 'status' => 'used', 'used_at' => now(),
        ]);

        $component = Livewire::actingAs($user)
            ->test(VouchersIndex::class)
            ->call('confirmArchive', $batch->id);

        $component
            ->set('archiveConfirmationCode', strtolower($component->get('archiveChallengeCode')))
            ->call('archiveBatch')
            ->assertHasNoErrors();

        $this->assertNotNull($batch->refresh()->archived_at);
    }

    public function test_a_batch_with_unused_or_sold_vouchers_cannot_be_archived(): void
    {
        [$tenant, $shop, $package] = $this->fixture();
        $user = User::factory()->create(['tenant_id' => $tenant->id, 'role' => 'tenant_admin', 'is_active' => true]);
        $batch = VoucherBatch::create([
            'shop_id' => $shop->id, 'package_id' => $package->id, 'name' => 'Still Active Batch',
            'quantity' => 1, 'code_length' => 8, 'status' => 'active',
        ]);
        Voucher::create([
            'voucher_batch_id' => $batch->id, 'shop_id' => $shop->id, 'package_id' => $package->id,
            'code' => 'MMS-UNUSED2', 'status' => 'unused',
        ]);

        Livewire::actingAs($user)
            ->test(VouchersIndex::class)
            ->call('confirmArchive', $batch->id)
            ->assertHasErrors('archive')
            ->assertSet('showArchiveModal', false);

        $this->assertNull($batch->refresh()->archived_at);
    }

    public function test_archived_batches_are_excluded_from_the_default_list_but_shown_under_the_archived_filter(): void
    {
        [$tenant, $shop, $package] = $this->fixture();
        $user = User::factory()->create(['tenant_id' => $tenant->id, 'role' => 'tenant_admin', 'is_active' => true]);
        $batch = VoucherBatch::create([
            'shop_id' => $shop->id, 'package_id' => $package->id, 'name' => 'Already Archived Batch',
            'quantity' => 1, 'code_length' => 8, 'status' => 'active', 'archived_at' => now(),
        ]);

        $component = Livewire::actingAs($user)->test(VouchersIndex::class);
        $component->assertDontSee('Already Archived Batch');

        $component->call('filterBy', 'archived')->assertSee('Already Archived Batch');
    }

    public function test_tenant_admin_can_restore_an_archived_batch(): void
    {
        [$tenant, $shop, $package] = $this->fixture();
        $user = User::factory()->create(['tenant_id' => $tenant->id, 'role' => 'tenant_admin', 'is_active' => true]);
        $batch = VoucherBatch::create([
            'shop_id' => $shop->id, 'package_id' => $package->id, 'name' => 'Restorable Batch',
            'quantity' => 1, 'code_length' => 8, 'status' => 'active', 'archived_at' => now()->subDay(),
        ]);

        Livewire::actingAs($user)
            ->test(VouchersIndex::class)
            ->call('confirmRestore', $batch->id)
            ->assertSet('showRestoreModal', true)
            ->call('restoreBatch')
            ->assertSet('showRestoreModal', false);

        $this->assertNull($batch->refresh()->archived_at);
        $this->assertDatabaseHas('security_activities', [
            'user_id' => $user->id,
            'action' => 'voucher_batch_restored',
        ]);
    }

    public function test_only_super_admin_can_save_archive_retention_settings(): void
    {
        [$tenant] = $this->fixture();
        $tenantAdmin = User::factory()->create(['tenant_id' => $tenant->id, 'role' => 'tenant_admin', 'is_active' => true]);

        Livewire::actingAs($tenantAdmin)
            ->test(VouchersIndex::class)
            ->assertDontSeeHtml('Archive settings');

        $superAdmin = User::factory()->create(['role' => 'super_admin', 'is_active' => true]);

        Livewire::actingAs($superAdmin)
            ->test(VouchersIndex::class)
            ->call('openArchiveSettings')
            ->set('archive_retention_days', '45')
            ->call('saveArchiveSettings');

        $this->assertSame(45, app(VoucherArchiveSettingsService::class)->retentionDays());
    }

    private function fixture(): array
    {
        $tenant = Tenant::create([
            'company_name' => 'MMS Tenant',
            'owner_email' => 'owner@example.com',
            'brand_color' => '#2563eb',
        ]);
        // 2026-12-11: redeeming a voucher now checks BillingPlanLimits::
        // tenantHasUsableBillingAccess() -- an active platform subscription
        // on every tenant this file's redemption tests exercise, same
        // shape RouterProvisioningTest::fixture() already establishes.
        $plan = BillingPlan::create([
            'name' => 'Growth',
            'slug' => 'growth-'.$tenant->id,
            'monthly_price' => 10000,
            'currency' => 'NGN',
            'is_active' => true,
        ]);
        TenantBillingSubscription::create([
            'tenant_id' => $tenant->id,
            'billing_plan_id' => $plan->id,
            'status' => 'active',
            'amount' => $plan->monthly_price,
            'currency' => $plan->currency,
            'current_period_starts_at' => now(),
            'current_period_ends_at' => now()->addMonth(),
        ]);
        $shop = Shop::create([
            'tenant_id' => $tenant->id,
            'name' => 'Park Area',
        ]);
        $package = Package::create([
            'shop_id' => $shop->id,
            'name' => 'Daily 5GB',
            'service_type' => 'hotspot',
            'price' => 1000,
            'currency' => 'NGN',
            'limit_uptime_seconds' => 86400,
            'speed_limit_profile' => '5M/5M',
            'data_limit_bytes' => 5368709120,
            'is_active' => true,
        ]);

        return [$tenant, $shop, $package];
    }

    private function createRadiusTables(): void
    {
        if (Schema::hasTable('radcheck')) {
            return;
        }

        Schema::create('radcheck', function (Blueprint $table): void {
            $table->id();
            $table->string('username');
            $table->string('attribute');
            $table->string('op', 2)->default('==');
            $table->string('value');
        });

        Schema::create('radreply', function (Blueprint $table): void {
            $table->id();
            $table->string('username');
            $table->string('attribute');
            $table->string('op', 2)->default('=');
            $table->string('value');
        });

        Schema::create('radusergroup', function (Blueprint $table): void {
            $table->id();
            $table->string('username')->unique();
            $table->string('groupname');
            $table->integer('priority')->default(1);
        });

        Schema::create('radgroupreply', function (Blueprint $table): void {
            $table->id();
            $table->string('groupname');
            $table->string('attribute');
            $table->string('op', 2)->default('=');
            $table->string('value');
        });
    }
}
