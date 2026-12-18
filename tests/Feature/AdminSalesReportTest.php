<?php

namespace Tests\Feature;

use App\Livewire\Admin\SalesReport;
use App\Models\Customer;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\Package;
use App\Models\Payment;
use App\Models\Shop;
use App\Models\Tenant;
use App\Models\User;
use App\Models\Voucher;
use App\Models\VoucherBatch;
use App\Services\SalesReportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Tests\TestCase;

class AdminSalesReportTest extends TestCase
{
    use RefreshDatabase;

    public function test_super_admin_can_report_sales_by_day_month_and_year(): void
    {
        $this->paymentFixture('Mondi Tenant', 'owner@example.com', 'Main Hall', 1000, 'successful', '2026-01-05 10:00:00');
        $this->paymentFixture('Mondi Tenant Two', 'two@example.com', 'Annex', 2500, 'successful', '2026-01-20 10:00:00');
        $this->paymentFixture('Mondi Tenant Three', 'three@example.com', 'Old Shop', 9000, 'successful', '2025-12-31 10:00:00');
        $this->paymentFixture('Mondi Tenant Four', 'four@example.com', 'Pending Shop', 5000, 'pending', null);

        $user = User::factory()->create([
            'role' => 'super_admin',
            'is_active' => true,
        ]);

        $this->actingAs($user)
            ->get(route('admin.reports.sales', [
                'from' => '2026-01-01',
                'to' => '2026-01-31',
                'group' => 'month',
            ]))
            ->assertOk()
            ->assertSee('Sales Report')
            ->assertSee('2026-01')
            ->assertSee('NGN 3,500.00')
            ->assertSee('NGN 1,750.00')
            ->assertSee('71.4%')
            ->assertSee('28.6%')
            ->assertSee('Main Hall')
            ->assertSee('Annex')
            ->assertSee('Sales by Package')
            ->assertSee('Daily Access')
            // 2026-12-11: "Old Shop"/"Pending Shop" now legitimately appear
            // in the new shop-filter dropdown (every shop a super_admin can
            // see, independent of the current date range) -- what actually
            // matters is that their OWN figures never leak into this
            // range's totals, not that their bare name is absent from the
            // whole page.
            // 2026-12-18: the Dec 31 payment falls in the previous-period
            // window (Dec 1-31), so it legitimately appears once, only as
            // the comparison figure.
            ->assertSeeInOrder(['Previous period (Dec 1&ndash;Dec 31):', 'NGN 9,000.00'], false)
            ->assertDontSee('NGN 5,000.00');
    }

    public function test_tenant_admin_only_reports_own_sales(): void
    {
        [$ownPayment, $ownTenant] = $this->paymentFixture('Own Tenant', 'own@example.com', 'Own Shop', 1500, 'successful', '2026-02-01 10:00:00');
        $this->paymentFixture('Other Tenant', 'other@example.com', 'Other Shop', 9000, 'successful', '2026-02-01 10:00:00');
        $user = User::factory()->create([
            'tenant_id' => $ownTenant->id,
            'role' => 'tenant_admin',
            'is_active' => true,
        ]);

        $this->actingAs($user)
            ->get(route('admin.reports.sales', [
                'from' => '2026-02-01',
                'to' => '2026-02-28',
                'group' => 'day',
            ]))
            ->assertOk()
            ->assertSee('2026-02-01')
            ->assertSee('NGN 1,500.00')
            ->assertSee('Own Shop')
            ->assertSee('Daily Access')
            ->assertDontSee('NGN 9,000.00')
            ->assertDontSee('Other Shop');

        $this->assertSame('successful', $ownPayment->status);
    }

    public function test_sales_report_shows_platform_commission_and_tenant_net(): void
    {
        $this->paymentFixture('Commission Tenant', 'commission@example.com', 'Commission Shop', 2000, 'successful', '2026-04-05 10:00:00', [
            'billing_model' => 'commission',
            'commission_rate' => 15,
        ]);
        $tenant = Tenant::where('owner_email', 'commission@example.com')->firstOrFail();
        $category = ExpenseCategory::where('name', 'Maintenance')->firstOrFail();
        $category->update(['monthly_budget' => 1000]);
        Expense::create([
            'tenant_id' => $tenant->id,
            'expense_category_id' => $category->id,
            'title' => 'Router maintenance',
            'amount' => 500,
            'currency' => 'NGN',
            'incurred_on' => '2026-04-07',
        ]);

        $user = User::factory()->create([
            'role' => 'super_admin',
            'is_active' => true,
        ]);

        $this->actingAs($user)
            ->get(route('admin.reports.sales', [
                'from' => '2026-04-01',
                'to' => '2026-04-30',
                'group' => 'month',
            ]))
            ->assertOk()
            ->assertSee('Gross Sales')
            ->assertSee('Platform Commission')
            ->assertSee('Tenant Net')
            ->assertSee('Expenses')
            ->assertSee('Estimated Profit')
            ->assertSee('Profit Margin')
            ->assertSee('Profit')
            ->assertSee('Margin')
            ->assertSee('Budget')
            ->assertSee('Variance')
            ->assertSee('Usage')
            ->assertSee('NGN 2,000.00')
            ->assertSee('NGN 300.00')
            ->assertSee('NGN 1,700.00')
            ->assertSee('NGN 500.00')
            ->assertSee('NGN 1,000.00')
            ->assertSee('NGN 1,200.00')
            ->assertSee('50%')
            ->assertSee('70.6%')
            ->assertSee('Maintenance');
    }

    public function test_sales_report_can_use_date_presets(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-07-19 12:00:00'));

        try {
            $this->paymentFixture('Preset Tenant', 'preset@example.com', 'Recent Shop', 1800, 'successful', '2026-07-14 10:00:00');
            $this->paymentFixture('Old Preset Tenant', 'old-preset@example.com', 'Old Shop', 9000, 'successful', '2026-07-01 10:00:00');

            $user = User::factory()->create([
                'role' => 'super_admin',
                'is_active' => true,
            ]);

            $this->actingAs($user)
                ->get(route('admin.reports.sales', [
                    'preset' => 'last_7_days',
                ]))
                ->assertOk()
                ->assertSee('7 days')
                ->assertSee('2026-07-13')
                ->assertSee('2026-07-19')
                ->assertSee('Recent Shop')
                ->assertSee('NGN 1,800.00')
                // 2026-12-11: see the identical note on the test above --
                // "Old Shop" now legitimately appears in the shop filter
                // dropdown regardless of range; its revenue figure is the
                // real thing that must stay excluded.
                ->assertDontSee('NGN 9,000.00');
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_sales_report_validates_date_range(): void
    {
        $user = User::factory()->create([
            'role' => 'super_admin',
            'is_active' => true,
        ]);

        $this->actingAs($user)
            ->get(route('admin.reports.sales', [
                'from' => '2026-03-10',
                'to' => '2026-03-01',
            ]))
            ->assertSessionHasErrors('to');
    }

    public function test_sales_report_can_be_exported_as_csv(): void
    {
        $this->paymentFixture('CSV Tenant', 'csv@example.com', 'CSV Shop', 3000, 'successful', '2026-05-05 10:00:00', [
            'billing_model' => 'commission',
            'commission_rate' => 10,
        ]);
        $tenant = Tenant::where('owner_email', 'csv@example.com')->firstOrFail();
        $category = ExpenseCategory::where('name', 'Equipment')->firstOrFail();
        $category->update(['monthly_budget' => 1000]);
        Expense::create([
            'tenant_id' => $tenant->id,
            'expense_category_id' => $category->id,
            'title' => 'Access point',
            'amount' => 800,
            'currency' => 'NGN',
            'incurred_on' => '2026-05-06',
        ]);
        $user = User::factory()->create([
            'role' => 'super_admin',
            'is_active' => true,
        ]);

        $response = $this->actingAs($user)
            ->get(route('admin.reports.sales.export', [
                'from' => '2026-05-01',
                'to' => '2026-05-31',
                'group' => 'month',
            ]));

        $response
            ->assertOk()
            ->assertHeader('content-type', 'text/csv; charset=UTF-8');

        $content = $response->streamedContent();

        $this->assertStringContainsString('Sales Report', $content);
        $this->assertStringContainsString('"Gross Sales",3000.00', $content);
        $this->assertStringContainsString('"Platform Commission",300.00', $content);
        $this->assertStringContainsString('"Tenant Net",2700.00', $content);
        $this->assertStringContainsString('Expenses,800.00', $content);
        $this->assertStringContainsString('"Estimated Profit",1900.00', $content);
        $this->assertStringContainsString('"Profit Margin",70.4%', $content);
        $this->assertStringContainsString('"Sales by Period"', $content);
        $this->assertStringContainsString('Period,Sales,"Average Sale","Gross Sales","Platform Commission","Tenant Net",Expenses,"Estimated Profit","Profit Margin"', $content);
        $this->assertStringContainsString('2026-05,1,3000.00,3000.00,300.00,2700.00,800.00,1900.00,70.4%', $content);
        $this->assertStringContainsString('Shop,Sales,"Gross Sales",Share,"Platform Commission","Tenant Net"', $content);
        $this->assertStringContainsString('"CSV Shop",1,3000.00,100%,300.00,2700.00', $content);
        $this->assertStringContainsString('"Sales by Package"', $content);
        $this->assertStringContainsString('Package,Shop,Sales,"Average Sale","Gross Sales",Share,"Platform Commission","Tenant Net"', $content);
        $this->assertStringContainsString('"Daily Access","CSV Shop",1,3000.00,3000.00,100%,300.00,2700.00', $content);
        $this->assertStringContainsString('Category,Count,Amount,Budget,Variance,Usage', $content);
        $this->assertStringContainsString('Equipment,1,800.00,1000.00,200.00,80%', $content);
        $this->assertStringContainsString('CSV Shop', $content);
        $this->assertStringContainsString('Equipment', $content);
    }

    /**
     * 2026-12-11, direct request: "report section with statistic of
     * expenses, income per shop filter available." Expense has no shop_id
     * at all (it's tenant-wide, see SalesReportService::build()'s own
     * comment) -- filtering narrows income/revenue down to one shop while
     * the expense total/breakdown stays the tenant-wide figure regardless.
     */
    public function test_sales_report_can_be_filtered_by_shop(): void
    {
        [, $tenant, $shopA] = $this->paymentFixture('Shop Filter Tenant', 'shopfilter@example.com', 'Shop A', 2000, 'successful', '2026-06-05 10:00:00');
        $shopB = Shop::create(['tenant_id' => $tenant->id, 'name' => 'Shop B']);
        $packageB = Package::create([
            'shop_id' => $shopB->id, 'name' => 'Daily Access', 'price' => 1000, 'currency' => 'NGN',
            'limit_uptime_seconds' => 86400, 'speed_limit_profile' => '5M/5M', 'is_active' => true,
        ]);
        $customerB = Customer::create(['shop_id' => $shopB->id, 'mac_address' => fake()->unique()->macAddress()]);
        Payment::create([
            'shop_id' => $shopB->id, 'package_id' => $packageB->id, 'customer_id' => $customerB->id,
            'provider' => 'flutterwave', 'tx_ref' => 'TX-SHOPB', 'provider_reference' => 'ORD-SHOPB',
            'amount' => 1000, 'gross_amount' => 1000, 'platform_fee_amount' => 0, 'tenant_net_amount' => 1000,
            'currency' => 'NGN', 'status' => 'successful', 'paid_at' => '2026-06-06 10:00:00',
        ]);
        $category = ExpenseCategory::where('name', 'Equipment')->firstOrFail();
        Expense::create([
            'tenant_id' => $tenant->id, 'expense_category_id' => $category->id, 'title' => 'Tenant-wide cost',
            'amount' => 300, 'currency' => 'NGN', 'incurred_on' => '2026-06-06',
        ]);
        $user = User::factory()->create(['tenant_id' => $tenant->id, 'role' => 'tenant_admin', 'is_active' => true]);

        // Unfiltered: both shops' income counted, one tenant-wide expense total.
        $this->actingAs($user)
            ->get(route('admin.reports.sales', ['from' => '2026-06-01', 'to' => '2026-06-30', 'group' => 'day']))
            ->assertOk()
            ->assertSee('NGN 3,000.00') // gross sales, both shops combined
            ->assertSee('NGN 300.00'); // expenses

        // Filtered to Shop A only: income narrows to just Shop A's sale,
        // expenses stay the identical tenant-wide total.
        $this->actingAs($user)
            ->get(route('admin.reports.sales', ['from' => '2026-06-01', 'to' => '2026-06-30', 'group' => 'day', 'shop_id' => $shopA->id]))
            ->assertOk()
            ->assertSee('NGN 2,000.00') // gross sales, Shop A only
            ->assertDontSee('NGN 3,000.00')
            ->assertSee('NGN 300.00') // expenses unchanged -- tenant-wide
            ->assertSee('Tenant-wide -- not specific to the selected shop.');
    }

    public function test_sales_report_shop_filter_belonging_to_another_tenant_is_ignored(): void
    {
        [, , $ownShop] = $this->paymentFixture('Shop Scope Tenant', 'shopscope@example.com', 'My Shop', 1200, 'successful', '2026-06-05 10:00:00');
        [, , $otherShop] = $this->paymentFixture('Other Shop Scope Tenant', 'othershopscope@example.com', 'Their Shop', 5000, 'successful', '2026-06-05 10:00:00');
        $user = User::factory()->create(['tenant_id' => Tenant::where('owner_email', 'shopscope@example.com')->value('id'), 'role' => 'tenant_admin', 'is_active' => true]);

        // Submitting another tenant's shop id is silently ignored, not an
        // error and not a scoping leak -- falls back to "every shop this
        // tenant admin can see" (just their own one shop here).
        $this->actingAs($user)
            ->get(route('admin.reports.sales', ['from' => '2026-06-01', 'to' => '2026-06-30', 'group' => 'day', 'shop_id' => $otherShop->id]))
            ->assertOk()
            ->assertSee('NGN 1,200.00')
            ->assertDontSee('NGN 5,000.00');
    }

    public function test_sales_report_can_be_exported_as_excel(): void
    {
        $this->paymentFixture('Excel Tenant', 'excel@example.com', 'Excel Shop', 3000, 'successful', '2026-05-05 10:00:00');
        $user = User::factory()->create(['role' => 'super_admin', 'is_active' => true]);

        $this->actingAs($user)
            ->get(route('admin.reports.sales.export-excel', ['from' => '2026-05-01', 'to' => '2026-05-31', 'group' => 'month']))
            ->assertOk()
            ->assertHeader('content-type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    }

    public function test_sales_report_can_be_exported_as_pdf(): void
    {
        $this->paymentFixture('Pdf Tenant', 'pdf@example.com', 'Pdf Shop', 3000, 'successful', '2026-05-05 10:00:00');
        $user = User::factory()->create(['role' => 'super_admin', 'is_active' => true]);

        $this->actingAs($user)
            ->get(route('admin.reports.sales.export-pdf', ['from' => '2026-05-01', 'to' => '2026-05-31', 'group' => 'month']))
            ->assertOk()
            ->assertHeader('content-type', 'application/pdf');
    }

    public function test_livewire_sales_report_updates_presets_and_custom_range_without_page_reload(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-07-19 12:00:00'));

        try {
            $this->paymentFixture('Preset Tenant', 'preset@example.com', 'Recent Shop', 1800, 'successful', '2026-07-14 10:00:00');
            $this->paymentFixture('Old Preset Tenant', 'old-preset@example.com', 'Old Shop', 9000, 'successful', '2026-07-01 10:00:00');
            $user = User::factory()->create([
                'role' => 'super_admin',
                'is_active' => true,
            ]);

            Livewire::actingAs($user)
                ->test(SalesReport::class)
                ->call('setPreset', 'last_7_days')
                ->assertSet('preset', 'last_7_days')
                ->assertSet('from', '2026-07-13')
                ->assertSet('to', '2026-07-19')
                ->assertSet('group', 'day')
                ->assertSee('Recent Shop')
                ->assertSee('NGN 1,800.00')
                // 2026-12-11: see the identical note on the two tests above
                // -- "Old Shop"/"Recent Shop" now legitimately appear in
                // the shop filter dropdown regardless of range; their
                // revenue figures are the real thing that must stay
                // excluded/included correctly as the range changes.
                ->assertDontSee('NGN 9,000.00')
                ->assertSee(route('admin.reports.sales.export', ['preset' => 'last_7_days', 'group' => 'day']))
                ->call('useCustomRange')
                ->set('from', '2026-07-01')
                ->set('to', '2026-07-02')
                ->set('group', 'month')
                ->assertSet('preset', '')
                ->assertSee('NGN 9,000.00')
                ->assertDontSee('NGN 1,800.00');
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_livewire_sales_report_respects_tenant_scope(): void
    {
        [$ownPayment, $ownTenant] = $this->paymentFixture('Own Tenant', 'own@example.com', 'Own Live Shop', 1500, 'successful', '2026-02-01 10:00:00');
        $this->paymentFixture('Other Tenant', 'other@example.com', 'Other Live Shop', 9000, 'successful', '2026-02-01 10:00:00');
        $user = User::factory()->create([
            'tenant_id' => $ownTenant->id,
            'role' => 'tenant_admin',
            'is_active' => true,
        ]);

        Livewire::actingAs($user)
            ->test(SalesReport::class, [
                'filters' => [
                    'from' => '2026-02-01',
                    'to' => '2026-02-28',
                    'group' => 'day',
                ],
            ])
            ->assertSee('Own Live Shop')
            ->assertSee('NGN 1,500.00')
            ->assertDontSee('Other Live Shop')
            ->assertDontSee('NGN 9,000.00');

        $this->assertSame('successful', $ownPayment->status);
    }

    public function test_report_filters_by_plan_and_operator_and_breaks_down_channel_and_operator(): void
    {
        Carbon::setTestNow('2026-03-15 12:00:00');
        $tenant = Tenant::create(['company_name' => 'Ops Tenant', 'owner_email' => 'ops@example.com']);
        $shop = Shop::create(['tenant_id' => $tenant->id, 'name' => 'Ops Shop']);
        $hour = Package::create(['shop_id' => $shop->id, 'name' => '1 Hour', 'price' => 200, 'currency' => 'NGN', 'limit_uptime_seconds' => 3600, 'speed_limit_profile' => '5M/5M', 'is_active' => true]);
        $day = Package::create(['shop_id' => $shop->id, 'name' => '1 Day', 'price' => 1000, 'currency' => 'NGN', 'limit_uptime_seconds' => 86400, 'speed_limit_profile' => '5M/5M', 'is_active' => true]);
        $admin = User::factory()->create(['tenant_id' => $tenant->id, 'role' => 'tenant_admin', 'is_active' => true]);
        $cashier = User::factory()->create(['tenant_id' => $tenant->id, 'role' => 'tenant_staff', 'shop_id' => $shop->id, 'name' => 'Cashier Ada', 'is_active' => true]);
        $batch = VoucherBatch::create(['shop_id' => $shop->id, 'package_id' => $hour->id, 'name' => 'B', 'quantity' => 1]);
        $voucher = Voucher::create(['voucher_batch_id' => $batch->id, 'shop_id' => $shop->id, 'package_id' => $hour->id, 'code' => 'OPS-1', 'status' => 'sold', 'sold_by_user_id' => $cashier->id, 'sold_at' => now()]);

        $pay = fn (Package $package, string $provider, ?int $voucherId, string $when) => Payment::create([
            'shop_id' => $shop->id, 'package_id' => $package->id, 'provider' => $provider, 'voucher_id' => $voucherId,
            'tx_ref' => 'TX-'.uniqid(), 'amount' => $package->price, 'gross_amount' => $package->price, 'currency' => 'NGN',
            'status' => 'successful', 'paid_at' => $when,
        ]);
        $pay($hour, 'voucher_cash', $voucher->id, '2026-03-10 10:00:00'); // sold by the cashier
        $pay($day, 'flutterwave', null, '2026-03-11 10:00:00');          // online
        $pay($hour, 'voucher_cash', null, '2026-03-12 10:00:00');        // unattributed
        $pay($day, 'flutterwave', null, '2026-02-10 10:00:00');          // previous period

        $reports = app(SalesReportService::class);
        $range = ['from' => '2026-03-01', 'to' => '2026-03-31'];

        $all = $reports->build($admin, $range);
        $this->assertEquals(1400, $all['summary']['revenue']);
        $this->assertEquals(1000, $all['summary']['previous_revenue']);
        $this->assertEquals(40.0, $all['summary']['revenue_change']);
        $this->assertEqualsCanonicalizing(['online', 'offline'], $all['channelRows']->pluck('channel')->all());
        $this->assertEqualsCanonicalizing(
            ['Online (self-serve)', 'Cashier Ada', 'Unattributed (not marked sold)'],
            $all['operatorRows']->pluck('operator')->all()
        );
        $this->assertContains((string) $cashier->id, collect($all['operators'])->pluck('value')->all());

        $this->assertEquals(200, $reports->build($admin, $range + ['operator' => (string) $cashier->id])['summary']['revenue']);
        $this->assertEquals(1000, $reports->build($admin, $range + ['operator' => 'online'])['summary']['revenue']);
        $this->assertEquals(200, $reports->build($admin, $range + ['operator' => 'unattributed'])['summary']['revenue']);
        $this->assertEquals(400, $reports->build($admin, $range + ['package_id' => $hour->id])['summary']['revenue']);
        // A plan or operator this user can't see is ignored, not leaked.
        $this->assertEquals(1400, $reports->build($admin, $range + ['package_id' => 999999, 'operator' => '999999'])['summary']['revenue']);

        Livewire::actingAs($admin)
            ->test(SalesReport::class, ['filters' => $range])
            ->assertSee('Sales by plan')
            ->assertSee('Sales by operator')
            ->assertSee('Cashier Ada')
            ->set('operator', 'online')
            ->assertSet('operator', 'online');

        Carbon::setTestNow();
    }

    private function paymentFixture(string $tenantName, string $ownerEmail, string $shopName, int $amount, string $status, ?string $paidAt, array $tenantOverrides = []): array
    {
        $tenant = Tenant::create(array_merge([
            'company_name' => $tenantName,
            'owner_email' => $ownerEmail,
        ], $tenantOverrides));
        $shop = Shop::create([
            'tenant_id' => $tenant->id,
            'name' => $shopName,
        ]);
        $package = Package::create([
            'shop_id' => $shop->id,
            'name' => 'Daily Access',
            'price' => $amount,
            'currency' => 'NGN',
            'limit_uptime_seconds' => 86400,
            'speed_limit_profile' => '5M/5M',
            'is_active' => true,
        ]);
        $customer = Customer::create([
            'shop_id' => $shop->id,
            'mac_address' => fake()->unique()->macAddress(),
        ]);
        $commissionRate = ($tenant->billing_model ?? 'subscription') === 'commission' ? (float) $tenant->commission_rate : 0.0;
        $platformFee = round($amount * ($commissionRate / 100), 2);

        $payment = Payment::create([
            'shop_id' => $shop->id,
            'package_id' => $package->id,
            'customer_id' => $customer->id,
            'provider' => 'flutterwave',
            'tx_ref' => fake()->unique()->bothify('TX-####'),
            'provider_reference' => $status === 'successful' ? fake()->unique()->bothify('ORD-####') : null,
            'amount' => $amount,
            'gross_amount' => $amount,
            'platform_fee_amount' => $platformFee,
            'tenant_net_amount' => $amount - $platformFee,
            'commission_rate' => $commissionRate,
            'billing_model' => $tenant->billing_model ?? 'subscription',
            'currency' => 'NGN',
            'status' => $status,
            'paid_at' => $paidAt,
            'payload' => [],
            'created_at' => $paidAt ?? now(),
            'updated_at' => $paidAt ?? now(),
        ]);

        return [$payment, $tenant, $shop, $package, $customer];
    }
}
