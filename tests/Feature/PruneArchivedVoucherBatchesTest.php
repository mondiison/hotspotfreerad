<?php

namespace Tests\Feature;

use App\Models\Package;
use App\Models\Shop;
use App\Models\Tenant;
use App\Models\User;
use App\Models\Voucher;
use App\Models\VoucherBatch;
use App\Services\VoucherArchiveSettingsService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * 2026-12-11: the scheduled half of the voucher batch archive lifecycle --
 * see VoucherManagementService::archiveBatch()'s own docblock.
 */
class PruneArchivedVoucherBatchesTest extends TestCase
{
    use RefreshDatabase;

    private function fixture(): array
    {
        $tenant = Tenant::create(['company_name' => 'Demo ISP', 'owner_email' => fake()->unique()->safeEmail()]);
        $shop = Shop::create(['tenant_id' => $tenant->id, 'name' => 'Demo Shop']);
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

    private function archivedBatch(Shop $shop, Package $package, string $name, Carbon $archivedAt): VoucherBatch
    {
        $batch = VoucherBatch::create([
            'shop_id' => $shop->id,
            'package_id' => $package->id,
            'name' => $name,
            'quantity' => 1,
            'code_length' => 8,
            'status' => 'active',
            'archived_at' => $archivedAt,
        ]);
        Voucher::create([
            'voucher_batch_id' => $batch->id,
            'shop_id' => $shop->id,
            'package_id' => $package->id,
            'code' => 'MMS-'.$batch->id.'ABC',
            'status' => 'used',
            'used_at' => now(),
        ]);

        return $batch;
    }

    public function test_dry_run_reports_but_does_not_delete(): void
    {
        [, $shop, $package] = $this->fixture();
        $old = $this->archivedBatch($shop, $package, 'Old Batch', now()->subDays(40));

        $this->artisan('hotspot:prune-archived-voucher-batches', ['--days' => 30, '--dry-run' => true])
            ->assertSuccessful();

        $this->assertDatabaseHas('voucher_batches', ['id' => $old->id]);
    }

    public function test_batches_past_retention_are_permanently_deleted_cascading_their_vouchers(): void
    {
        [, $shop, $package] = $this->fixture();
        $old = $this->archivedBatch($shop, $package, 'Old Batch', now()->subDays(40));
        $voucherId = $old->vouchers()->first()->id;

        $this->artisan('hotspot:prune-archived-voucher-batches', ['--days' => 30])->assertSuccessful();

        $this->assertDatabaseMissing('voucher_batches', ['id' => $old->id]);
        $this->assertDatabaseMissing('vouchers', ['id' => $voucherId]);
    }

    public function test_recently_archived_batches_are_not_deleted(): void
    {
        [, $shop, $package] = $this->fixture();
        $recent = $this->archivedBatch($shop, $package, 'Recent Batch', now()->subDays(5));

        $this->artisan('hotspot:prune-archived-voucher-batches', ['--days' => 30])->assertSuccessful();

        $this->assertDatabaseHas('voucher_batches', ['id' => $recent->id]);
    }

    public function test_non_archived_batches_are_never_touched_regardless_of_age(): void
    {
        [, $shop, $package] = $this->fixture();
        $neverArchived = VoucherBatch::create([
            'shop_id' => $shop->id,
            'package_id' => $package->id,
            'name' => 'Old But Not Archived',
            'quantity' => 1,
            'code_length' => 8,
            'status' => 'active',
            'created_at' => now()->subDays(400),
        ]);

        $this->artisan('hotspot:prune-archived-voucher-batches', ['--days' => 1])->assertSuccessful();

        $this->assertDatabaseHas('voucher_batches', ['id' => $neverArchived->id]);
    }

    public function test_default_retention_comes_from_the_live_superadmin_setting_not_a_hardcoded_value(): void
    {
        [, $shop, $package] = $this->fixture();
        app(VoucherArchiveSettingsService::class)->update(10, $this->superAdmin());
        $old = $this->archivedBatch($shop, $package, 'Old Batch', now()->subDays(15));
        $recent = $this->archivedBatch($shop, $package, 'Recent Batch', now()->subDays(5));

        $this->artisan('hotspot:prune-archived-voucher-batches')->assertSuccessful();

        $this->assertDatabaseMissing('voucher_batches', ['id' => $old->id]);
        $this->assertDatabaseHas('voucher_batches', ['id' => $recent->id]);
    }

    private function superAdmin(): User
    {
        return User::factory()->create(['role' => 'super_admin', 'is_active' => true]);
    }
}
