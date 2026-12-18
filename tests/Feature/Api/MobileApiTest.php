<?php

namespace Tests\Feature\Api;

use App\Models\BillingPlan;
use App\Models\Package;
use App\Models\Payment;
use App\Models\Shop;
use App\Models\Tenant;
use App\Models\TenantBillingSubscription;
use App\Models\User;
use App\Models\Voucher;
use App\Models\VoucherBatch;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * 2026-11-11: the mobile app's Phase 1 API surface (login/logout,
 * /api/me, /api/shops, /api/voucher-batches) -- every endpoint is a thin
 * wrapper over the exact services/scoping the web admin already uses
 * (VoucherManagementService, TenantAccess, StaffPermissions), so these
 * tests mirror AdminVoucherTest's own assertions rather than reinventing
 * them, just over JSON instead of Livewire.
 */
class MobileApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_login_returns_a_bearer_token_and_user_profile(): void
    {
        [$tenant] = $this->fixture();
        $user = User::factory()->create([
            'tenant_id' => $tenant->id,
            'role' => 'tenant_admin',
            'email' => 'admin@example.com',
            'password' => bcrypt('correct-password'),
            'is_active' => true,
        ]);

        $response = $this->postJson('/api/login', [
            'email' => 'admin@example.com',
            'password' => 'correct-password',
            'device_name' => 'Test Device',
        ]);

        $response->assertOk()
            ->assertJsonPath('user.email', 'admin@example.com')
            ->assertJsonPath('user.tenant.company_name', $tenant->company_name)
            ->assertJsonStructure(['token']);

        $this->assertDatabaseHas('personal_access_tokens', [
            'tokenable_id' => $user->id,
            'name' => 'Test Device',
        ]);
    }

    public function test_login_rejects_wrong_password(): void
    {
        [$tenant] = $this->fixture();
        User::factory()->create([
            'tenant_id' => $tenant->id,
            'role' => 'tenant_admin',
            'email' => 'admin@example.com',
            'password' => bcrypt('correct-password'),
            'is_active' => true,
        ]);

        $this->postJson('/api/login', [
            'email' => 'admin@example.com',
            'password' => 'wrong-password',
            'device_name' => 'Test Device',
        ])->assertUnprocessable()->assertJsonValidationErrors('email');
    }

    /**
     * Security audit (2026-12-12) -- the operator mobile login had zero
     * rate limiting before this, unlike the customer app's own OTP
     * endpoints which already throttled. Reuses the same email+IP-keyed
     * `login` limiter the web login route uses.
     */
    public function test_login_is_rate_limited_after_five_failed_attempts(): void
    {
        [$tenant] = $this->fixture();
        User::factory()->create([
            'tenant_id' => $tenant->id,
            'role' => 'tenant_admin',
            'email' => 'admin@example.com',
            'password' => bcrypt('correct-password'),
            'is_active' => true,
        ]);

        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/login', [
                'email' => 'admin@example.com',
                'password' => 'wrong-password',
                'device_name' => 'Test Device',
            ])->assertUnprocessable();
        }

        $this->postJson('/api/login', [
            'email' => 'admin@example.com',
            'password' => 'correct-password',
            'device_name' => 'Test Device',
        ])->assertStatus(429);
    }

    public function test_re_login_on_the_same_device_replaces_the_old_token(): void
    {
        [$tenant] = $this->fixture();
        $user = User::factory()->create([
            'tenant_id' => $tenant->id,
            'role' => 'tenant_admin',
            'email' => 'admin@example.com',
            'password' => bcrypt('correct-password'),
            'is_active' => true,
        ]);

        $this->postJson('/api/login', ['email' => 'admin@example.com', 'password' => 'correct-password', 'device_name' => 'Pixel 8']);
        $this->postJson('/api/login', ['email' => 'admin@example.com', 'password' => 'correct-password', 'device_name' => 'Pixel 8']);

        $this->assertSame(1, $user->tokens()->where('name', 'Pixel 8')->count());
    }

    public function test_logout_revokes_the_current_token(): void
    {
        [$tenant] = $this->fixture();
        $user = User::factory()->create([
            'tenant_id' => $tenant->id,
            'role' => 'tenant_admin',
            'is_active' => true,
        ]);
        $token = $user->createToken('Test Device')->plainTextToken;

        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson('/api/logout')
            ->assertOk();

        // Sanctum's guard memoizes the resolved user on first use and is
        // cached by the AuthManager for the lifetime of this test's shared
        // container -- forgetGuards() forces a fresh token lookup for the
        // next call, the same as a genuinely separate HTTP request gets in
        // production (where every request boots a brand new container).
        auth()->forgetGuards();

        $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson('/api/me')
            ->assertUnauthorized();
    }

    /**
     * Security audit (2026-12-12) -- "Sanctum tokens never expire, and
     * there's no active-devices/revoke screen anywhere." Confirms the new
     * DeviceController end to end: a user's own devices list correctly
     * flags which token is the one making the request, a second device
     * can be revoked, and a user can never revoke their own current
     * token through this endpoint (must use normal sign-out for that) nor
     * another user's device at all.
     */
    public function test_a_user_can_list_and_revoke_their_own_devices_but_not_their_current_one(): void
    {
        [$tenant] = $this->fixture();
        $user = User::factory()->create(['tenant_id' => $tenant->id, 'role' => 'tenant_admin', 'is_active' => true]);
        $otherUser = User::factory()->create(['tenant_id' => $tenant->id, 'role' => 'tenant_admin', 'is_active' => true]);

        $currentToken = $user->createToken('Current Phone')->plainTextToken;
        $otherDeviceToken = $user->createToken('Old Tablet');
        $otherUser->createToken('Not Mine');

        $this->withHeader('Authorization', "Bearer {$currentToken}")
            ->getJson('/api/devices')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonFragment(['name' => 'Current Phone', 'is_current' => true])
            ->assertJsonFragment(['name' => 'Old Tablet', 'is_current' => false])
            ->assertJsonMissing(['name' => 'Not Mine']);

        // Can't revoke another user's token at all.
        $this->withHeader('Authorization', "Bearer {$currentToken}")
            ->deleteJson('/api/devices/'.$otherUser->tokens()->first()->id)
            ->assertNotFound();

        // Can't revoke the token making this very request.
        $currentTokenId = $user->tokens()->where('name', 'Current Phone')->first()->id;
        $this->withHeader('Authorization', "Bearer {$currentToken}")
            ->deleteJson('/api/devices/'.$currentTokenId)
            ->assertStatus(422);
        $this->assertDatabaseHas('personal_access_tokens', ['id' => $currentTokenId]);

        // Can revoke a different one of its own devices.
        $this->withHeader('Authorization', "Bearer {$currentToken}")
            ->deleteJson('/api/devices/'.$otherDeviceToken->accessToken->id)
            ->assertOk();
        $this->assertDatabaseMissing('personal_access_tokens', ['id' => $otherDeviceToken->accessToken->id]);
    }

    public function test_shops_endpoint_only_returns_the_users_own_tenant(): void
    {
        [$tenantOne, $shopOne] = $this->fixture('Tenant One', 'Shop One');
        [$tenantTwo, $shopTwo] = $this->fixture('Tenant Two', 'Shop Two');
        $user = User::factory()->create(['tenant_id' => $tenantOne->id, 'role' => 'tenant_admin', 'is_active' => true]);
        $token = $user->createToken('Test Device')->plainTextToken;

        $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson('/api/shops')
            ->assertOk()
            ->assertJsonFragment(['name' => $shopOne->name])
            ->assertJsonMissing(['name' => $shopTwo->name]);
    }

    public function test_staff_without_vouchers_permission_cannot_create_a_voucher_batch(): void
    {
        [$tenant, $shop, $package] = $this->fixture();
        $staff = User::factory()->create([
            'tenant_id' => $tenant->id,
            'role' => 'tenant_staff',
            'permissions' => ['pos'],
            'is_active' => true,
        ]);
        $token = $staff->createToken('Test Device')->plainTextToken;

        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson('/api/voucher-batches', [
                'shop_id' => $shop->id,
                'package_id' => $package->id,
                'name' => 'Test Batch',
                'quantity' => 5,
                'code_length' => 8,
            ])
            ->assertForbidden();
    }

    public function test_staff_with_vouchers_permission_can_create_a_voucher_batch(): void
    {
        [$tenant, $shop, $package] = $this->fixture();
        $staff = User::factory()->create([
            'tenant_id' => $tenant->id,
            'role' => 'tenant_staff',
            'permissions' => ['vouchers'],
            'is_active' => true,
        ]);
        $token = $staff->createToken('Test Device')->plainTextToken;

        $response = $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson('/api/voucher-batches', [
                'shop_id' => $shop->id,
                'package_id' => $package->id,
                'name' => 'Test Batch',
                'quantity' => 5,
                'code_length' => 8,
            ]);

        $response->assertCreated()->assertJsonPath('data.name', 'Test Batch');

        $this->assertDatabaseHas('voucher_batches', [
            'shop_id' => $shop->id,
            'package_id' => $package->id,
            'name' => 'Test Batch',
            'quantity' => 5,
        ]);
        $this->assertSame(5, Voucher::where('voucher_batch_id', $response->json('data.id'))->count());
    }

    public function test_batch_detail_includes_its_vouchers(): void
    {
        [$tenant, $shop, $package] = $this->fixture();
        $user = User::factory()->create(['tenant_id' => $tenant->id, 'role' => 'tenant_admin', 'is_active' => true]);
        $token = $user->createToken('Test Device')->plainTextToken;
        $batch = VoucherBatch::create([
            'shop_id' => $shop->id, 'package_id' => $package->id, 'name' => 'Batch A',
            'quantity' => 2, 'code_length' => 8, 'status' => 'active',
        ]);
        Voucher::create(['voucher_batch_id' => $batch->id, 'shop_id' => $shop->id, 'package_id' => $package->id, 'code' => 'ABC12345', 'status' => 'unused']);

        $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson("/api/voucher-batches/{$batch->id}")
            ->assertOk()
            ->assertJsonPath('data.vouchers.0.code', 'ABC12345');
    }

    /**
     * "when a voucher batch is open the top rows should be the unused not
     * redeemed" (2026-12-12) -- codes used to sort purely alphabetically
     * by their own code, mixing used/void codes in among the unused ones
     * a tenant is actually looking for. Voucher::scopeOrderedForDisplay()
     * fixes this for every caller (this endpoint, the Client-facing
     * sibling, and the web admin inspect modal) at once.
     */
    public function test_batch_detail_lists_unused_vouchers_before_used_or_void_ones(): void
    {
        [$tenant, $shop, $package] = $this->fixture();
        $user = User::factory()->create(['tenant_id' => $tenant->id, 'role' => 'tenant_admin', 'is_active' => true]);
        $token = $user->createToken('Test Device')->plainTextToken;
        $batch = VoucherBatch::create([
            'shop_id' => $shop->id, 'package_id' => $package->id, 'name' => 'Mixed Batch',
            'quantity' => 4, 'code_length' => 8, 'status' => 'active',
        ]);
        // Deliberately created/alphabetized out of the order they should
        // display in, so the test can't pass by accident of insert order.
        Voucher::create(['voucher_batch_id' => $batch->id, 'shop_id' => $shop->id, 'package_id' => $package->id, 'code' => 'AAAA0001', 'status' => 'used']);
        Voucher::create(['voucher_batch_id' => $batch->id, 'shop_id' => $shop->id, 'package_id' => $package->id, 'code' => 'BBBB0002', 'status' => 'void']);
        Voucher::create(['voucher_batch_id' => $batch->id, 'shop_id' => $shop->id, 'package_id' => $package->id, 'code' => 'ZZZZ0003', 'status' => 'unused']);
        Voucher::create(['voucher_batch_id' => $batch->id, 'shop_id' => $shop->id, 'package_id' => $package->id, 'code' => 'YYYY0004', 'status' => 'sold']);

        $response = $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson("/api/voucher-batches/{$batch->id}")
            ->assertOk();

        $statuses = collect($response->json('data.vouchers'))->pluck('status')->all();
        $this->assertSame(['unused', 'sold', 'used', 'void'], $statuses);
    }

    public function test_a_tenant_admin_cannot_view_another_tenants_voucher_batch(): void
    {
        [$tenantOne] = $this->fixture('Tenant One', 'Shop One');
        [$tenantTwo, $shopTwo, $packageTwo] = $this->fixture('Tenant Two', 'Shop Two');
        $batch = VoucherBatch::create([
            'shop_id' => $shopTwo->id, 'package_id' => $packageTwo->id, 'name' => 'Other Tenant Batch',
            'quantity' => 1, 'code_length' => 8, 'status' => 'active',
        ]);
        $user = User::factory()->create(['tenant_id' => $tenantOne->id, 'role' => 'tenant_admin', 'is_active' => true]);
        $token = $user->createToken('Test Device')->plainTextToken;

        $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson("/api/voucher-batches/{$batch->id}")
            ->assertForbidden();
    }

    /**
     * @return array{0: Tenant, 1: Shop, 2: Package}
     */
    /**
     * "if it's 20 voucher batch it should show 1 of 20 used" (2026-12-14,
     * direct request) -- the list endpoint's own withCount() aliases,
     * surfaced through VoucherBatchResource.
     */
    public function test_voucher_batch_list_includes_per_batch_status_counts(): void
    {
        [$tenant, $shop, $package] = $this->fixture();
        $user = User::factory()->create(['tenant_id' => $tenant->id, 'role' => 'tenant_admin', 'is_active' => true]);
        $token = $user->createToken('Test Device')->plainTextToken;

        $batch = VoucherBatch::create(['shop_id' => $shop->id, 'package_id' => $package->id, 'name' => 'Mixed batch', 'quantity' => 4, 'code_length' => 8, 'status' => 'active']);
        Voucher::create(['voucher_batch_id' => $batch->id, 'shop_id' => $shop->id, 'package_id' => $package->id, 'code' => 'USED-A', 'status' => 'used']);
        Voucher::create(['voucher_batch_id' => $batch->id, 'shop_id' => $shop->id, 'package_id' => $package->id, 'code' => 'UNUSED-A', 'status' => 'unused']);
        Voucher::create(['voucher_batch_id' => $batch->id, 'shop_id' => $shop->id, 'package_id' => $package->id, 'code' => 'UNUSED-B', 'status' => 'unused']);
        Voucher::create(['voucher_batch_id' => $batch->id, 'shop_id' => $shop->id, 'package_id' => $package->id, 'code' => 'VOID-A', 'status' => 'void']);

        $response = $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson('/api/voucher-batches')
            ->assertOk();

        $data = collect($response->json('data'))->firstWhere('id', $batch->id);
        $this->assertSame(1, $data['used_vouchers_count']);
        $this->assertSame(2, $data['unused_vouchers_count']);
        $this->assertSame(0, $data['sold_vouchers_count']);
        $this->assertSame(1, $data['void_vouchers_count']);
    }

    public function test_tenant_admin_can_filter_voucher_batches_by_voucher_status(): void
    {
        // Direct live report, 2026-12: this status filter (unused/sold/
        // used, on the voucher CODES inside a batch, not the batch's own
        // status column) had only ever been widened on the Client-facing
        // sibling controller -- a tenant_admin/tenant_staff hitting THIS
        // endpoint (which the mobile app's shared Vouchers-tab filter
        // chips also route through) got "The selected status is invalid"
        // for every value except active/void.
        [$tenant, $shop, $package] = $this->fixture();
        $user = User::factory()->create(['tenant_id' => $tenant->id, 'role' => 'tenant_admin', 'is_active' => true]);
        $token = $user->createToken('Test Device')->plainTextToken;

        $unusedBatch = VoucherBatch::create(['shop_id' => $shop->id, 'package_id' => $package->id, 'name' => 'Unused batch', 'quantity' => 1, 'code_length' => 8, 'status' => 'active']);
        Voucher::create(['voucher_batch_id' => $unusedBatch->id, 'shop_id' => $shop->id, 'package_id' => $package->id, 'code' => 'UNUSED-001', 'status' => 'unused']);

        $usedBatch = VoucherBatch::create(['shop_id' => $shop->id, 'package_id' => $package->id, 'name' => 'Used batch', 'quantity' => 1, 'code_length' => 8, 'status' => 'active']);
        Voucher::create(['voucher_batch_id' => $usedBatch->id, 'shop_id' => $shop->id, 'package_id' => $package->id, 'code' => 'USED-001', 'status' => 'used']);

        $response = $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson('/api/voucher-batches?status=unused')
            ->assertOk();

        $this->assertSame([$unusedBatch->name], collect($response->json('data'))->pluck('name')->all());
    }

    /**
     * "On the voucher if we can show count of redeemed and unused it be
     * great" (2026-12-14, direct request) -- mirrors VouchersIndex::
     * summary()'s own top-of-page "Unused"/"Used" aggregate stat tiles,
     * which the mobile app never had despite the web admin already
     * showing them. A voucher bought online but not yet redeemed (still
     * DB status 'unused') must not inflate "unused" -- it's a genuinely
     * different situation (paid for, just unclaimed) already surfaced by
     * the separate "Awaiting redemption" screen.
     */
    public function test_voucher_batch_list_returns_an_aggregate_unused_and_used_summary(): void
    {
        [$tenant, $shop, $package] = $this->fixture();
        $user = User::factory()->create(['tenant_id' => $tenant->id, 'role' => 'tenant_admin', 'is_active' => true]);
        $token = $user->createToken('Test Device')->plainTextToken;

        $batch = VoucherBatch::create(['shop_id' => $shop->id, 'package_id' => $package->id, 'name' => 'Mixed batch', 'quantity' => 3, 'code_length' => 8, 'status' => 'active']);
        Voucher::create(['voucher_batch_id' => $batch->id, 'shop_id' => $shop->id, 'package_id' => $package->id, 'code' => 'UNUSED-X', 'status' => 'unused']);
        Voucher::create(['voucher_batch_id' => $batch->id, 'shop_id' => $shop->id, 'package_id' => $package->id, 'code' => 'USED-X', 'status' => 'used']);
        Voucher::create(['voucher_batch_id' => $batch->id, 'shop_id' => $shop->id, 'package_id' => $package->id, 'code' => 'VOID-X', 'status' => 'void']);

        $payment = Payment::create([
            'shop_id' => $shop->id,
            'package_id' => $package->id,
            'provider' => 'flutterwave',
            'tx_ref' => 'HSF-SUMMARY-1',
            'status' => 'successful',
            'amount' => 1000,
            'currency' => 'NGN',
        ]);
        $boughtVoucher = Voucher::create(['voucher_batch_id' => $batch->id, 'shop_id' => $shop->id, 'package_id' => $package->id, 'code' => 'BOUGHT-X', 'status' => 'unused']);
        $payment->update(['voucher_id' => $boughtVoucher->id]);

        $response = $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson('/api/voucher-batches')
            ->assertOk();

        $this->assertSame(1, $response->json('meta_summary.unused'));
        $this->assertSame(1, $response->json('meta_summary.used'));
        $this->assertSame(0, $response->json('meta_summary.sold'));
        $this->assertSame(1, $response->json('meta_summary.void'));
        $this->assertSame([$shop->id], collect($response->json('meta_shops'))->pluck('id')->all());
    }

    /**
     * "I also did not see option to archived voucher batch and how to
     * recover it" (2026-12-11, direct live report) -- the web admin's
     * archive/restore lifecycle (VouchersIndex/VoucherManagementService)
     * had no mobile API surface at all until this. These mirror the exact
     * server-side rules VoucherManagementService::archiveBatch() enforces.
     */
    public function test_tenant_admin_can_archive_an_exhausted_voucher_batch(): void
    {
        [$tenant, $shop, $package] = $this->fixture();
        $user = User::factory()->create(['tenant_id' => $tenant->id, 'role' => 'tenant_admin', 'is_active' => true]);
        $token = $user->createToken('Test Device')->plainTextToken;
        $batch = VoucherBatch::create([
            'shop_id' => $shop->id, 'package_id' => $package->id, 'name' => 'Exhausted Batch',
            'quantity' => 1, 'code_length' => 8, 'status' => 'active',
        ]);
        Voucher::create(['voucher_batch_id' => $batch->id, 'shop_id' => $shop->id, 'package_id' => $package->id, 'code' => 'USED-999', 'status' => 'used']);

        $challenge = $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson("/api/voucher-batches/{$batch->id}/archive-challenge")
            ->assertOk()
            ->json();
        $this->assertSame(6, strlen($challenge['code']));

        $response = $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson("/api/voucher-batches/{$batch->id}/archive", [
                'confirmation_code' => $challenge['code'],
                'confirmation_token' => $challenge['token'],
            ]);

        $response->assertOk()
            ->assertJsonPath('data.is_exhausted', true)
            ->assertJsonPath('data.archived_at', fn ($value) => $value !== null);

        $batch->refresh();
        $this->assertNotNull($batch->archived_at);
    }

    public function test_archiving_rejects_a_mismatched_confirmation_code(): void
    {
        [$tenant, $shop, $package] = $this->fixture();
        $user = User::factory()->create(['tenant_id' => $tenant->id, 'role' => 'tenant_admin', 'is_active' => true]);
        $token = $user->createToken('Test Device')->plainTextToken;
        $batch = VoucherBatch::create([
            'shop_id' => $shop->id, 'package_id' => $package->id, 'name' => 'Needs Exact Code',
            'quantity' => 1, 'code_length' => 8, 'status' => 'active',
        ]);
        Voucher::create(['voucher_batch_id' => $batch->id, 'shop_id' => $shop->id, 'package_id' => $package->id, 'code' => 'USED-998', 'status' => 'used']);

        $challenge = $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson("/api/voucher-batches/{$batch->id}/archive-challenge")
            ->json();

        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson("/api/voucher-batches/{$batch->id}/archive", [
                'confirmation_code' => 'WRONG1',
                'confirmation_token' => $challenge['token'],
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('confirmation');

        $batch->refresh();
        $this->assertNull($batch->archived_at);
    }

    public function test_archiving_rejects_a_batch_that_still_has_unused_or_sold_vouchers(): void
    {
        [$tenant, $shop, $package] = $this->fixture();
        $user = User::factory()->create(['tenant_id' => $tenant->id, 'role' => 'tenant_admin', 'is_active' => true]);
        $token = $user->createToken('Test Device')->plainTextToken;
        $batch = VoucherBatch::create([
            'shop_id' => $shop->id, 'package_id' => $package->id, 'name' => 'Still Active',
            'quantity' => 1, 'code_length' => 8, 'status' => 'active',
        ]);
        Voucher::create(['voucher_batch_id' => $batch->id, 'shop_id' => $shop->id, 'package_id' => $package->id, 'code' => 'UNUSED-998', 'status' => 'unused']);

        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson("/api/voucher-batches/{$batch->id}/archive", [
                'confirmation_code' => 'ANYTHING',
                'confirmation_token' => 'anything',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('archive');
    }

    public function test_archived_batches_are_excluded_by_default_and_shown_under_the_archived_filter(): void
    {
        [$tenant, $shop, $package] = $this->fixture();
        $user = User::factory()->create(['tenant_id' => $tenant->id, 'role' => 'tenant_admin', 'is_active' => true]);
        $token = $user->createToken('Test Device')->plainTextToken;
        $active = VoucherBatch::create(['shop_id' => $shop->id, 'package_id' => $package->id, 'name' => 'Active Batch', 'quantity' => 1, 'code_length' => 8, 'status' => 'active']);
        $archived = VoucherBatch::create(['shop_id' => $shop->id, 'package_id' => $package->id, 'name' => 'Archived Batch', 'quantity' => 1, 'code_length' => 8, 'status' => 'active', 'archived_at' => now()]);

        $defaultResponse = $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson('/api/voucher-batches')
            ->assertOk();
        $this->assertSame([$active->name], collect($defaultResponse->json('data'))->pluck('name')->all());

        $archivedResponse = $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson('/api/voucher-batches?status=archived')
            ->assertOk();
        $this->assertSame([$archived->name], collect($archivedResponse->json('data'))->pluck('name')->all());
    }

    public function test_tenant_admin_can_restore_an_archived_voucher_batch(): void
    {
        [$tenant, $shop, $package] = $this->fixture();
        $user = User::factory()->create(['tenant_id' => $tenant->id, 'role' => 'tenant_admin', 'is_active' => true]);
        $token = $user->createToken('Test Device')->plainTextToken;
        $batch = VoucherBatch::create(['shop_id' => $shop->id, 'package_id' => $package->id, 'name' => 'To Restore', 'quantity' => 1, 'code_length' => 8, 'status' => 'active', 'archived_at' => now()]);

        $response = $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson("/api/voucher-batches/{$batch->id}/restore");

        $response->assertOk()->assertJsonPath('data.archived_at', null);

        $batch->refresh();
        $this->assertNull($batch->archived_at);
    }

    public function test_a_tenant_admin_cannot_archive_another_tenants_voucher_batch(): void
    {
        [$tenantOne] = $this->fixture('Tenant One', 'Shop One');
        [$tenantTwo, $shopTwo, $packageTwo] = $this->fixture('Tenant Two', 'Shop Two');
        $batch = VoucherBatch::create(['shop_id' => $shopTwo->id, 'package_id' => $packageTwo->id, 'name' => 'Other Tenant Batch', 'quantity' => 1, 'code_length' => 8, 'status' => 'active']);
        Voucher::create(['voucher_batch_id' => $batch->id, 'shop_id' => $shopTwo->id, 'package_id' => $packageTwo->id, 'code' => 'USED-997', 'status' => 'used']);
        $user = User::factory()->create(['tenant_id' => $tenantOne->id, 'role' => 'tenant_admin', 'is_active' => true]);
        $token = $user->createToken('Test Device')->plainTextToken;

        // Already rejected at the challenge-fetch step -- TenantAccess::
        // assertVoucherBatch() gates archiveChallenge() too, so a
        // cross-tenant attempt never even gets a real code/token pair.
        $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson("/api/voucher-batches/{$batch->id}/archive-challenge")
            ->assertForbidden();

        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson("/api/voucher-batches/{$batch->id}/archive", [
                'confirmation_code' => 'ANYTHING',
                'confirmation_token' => 'anything',
            ])
            ->assertForbidden();
    }

    /**
     * "vouchers unclaimed is showing 6 but when i clicked it's blank"
     * (2026-12-12) -- VoucherRepository.fetchAwaitingRedemption() was
     * hardcoded to the Client-only /client/vouchers/awaiting-redemption
     * route, which AuthorizeClientApi rejects for any non-Client caller.
     * This confirms the new operator-side mirror works end to end: a
     * genuinely paid-for-but-unredeemed voucher shows up, an already-
     * redeemed one and a never-paid-for one don't.
     */
    public function test_tenant_admin_can_list_vouchers_awaiting_redemption(): void
    {
        [$tenant, $shop, $package] = $this->fixture();
        $batch = VoucherBatch::create(['shop_id' => $shop->id, 'package_id' => $package->id, 'name' => 'Online Sales', 'quantity' => 3, 'code_length' => 8, 'status' => 'active']);

        $unclaimed = Voucher::create(['voucher_batch_id' => $batch->id, 'shop_id' => $shop->id, 'package_id' => $package->id, 'code' => 'MMS-UNCLAIMED3', 'status' => 'unused']);
        $unclaimed->payment()->create(['shop_id' => $shop->id, 'package_id' => $package->id, 'provider' => 'flutterwave', 'tx_ref' => 'VCH-UNCLAIMED3', 'amount' => 500, 'currency' => 'NGN', 'status' => 'successful', 'paid_at' => now()->subDay()]);

        $alreadyRedeemed = Voucher::create(['voucher_batch_id' => $batch->id, 'shop_id' => $shop->id, 'package_id' => $package->id, 'code' => 'MMS-REDEEMED1', 'status' => 'used']);
        $alreadyRedeemed->payment()->create(['shop_id' => $shop->id, 'package_id' => $package->id, 'provider' => 'flutterwave', 'tx_ref' => 'VCH-REDEEMED1', 'amount' => 500, 'currency' => 'NGN', 'status' => 'successful', 'paid_at' => now()->subDay()]);

        Voucher::create(['voucher_batch_id' => $batch->id, 'shop_id' => $shop->id, 'package_id' => $package->id, 'code' => 'MMS-NEVERPAID1', 'status' => 'unused']);

        $user = User::factory()->create(['tenant_id' => $tenant->id, 'role' => 'tenant_admin', 'is_active' => true]);
        $token = $user->createToken('Test Device')->plainTextToken;

        $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson('/api/vouchers/awaiting-redemption')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.code', 'MMS-UNCLAIMED3')
            ->assertJsonPath('data.0.amount', 500)
            ->assertJsonPath('data.0.provider', 'flutterwave')
            ->assertJsonPath('data.0.provider_label', 'Flutterwave')
            ->assertJsonPath('data.0.tx_ref', 'VCH-UNCLAIMED3');
    }

    /**
     * "custom hotspot login screen, template builder... web admin AND
     * mobile from day one" (2026-12-12) -- the mobile sibling of
     * AdminHotspotTemplateTest, same HotspotTemplateService/
     * HotspotTemplateCatalog underneath.
     */
    public function test_tenant_admin_can_view_and_save_the_free_hotspot_template(): void
    {
        [$tenant, $shop] = $this->fixture();
        BillingPlan::query()->update(['supports_premium_hotspot_templates' => false]);
        $user = User::factory()->create(['tenant_id' => $tenant->id, 'role' => 'tenant_admin', 'is_active' => true]);
        $token = $user->createToken('Test Device')->plainTextToken;

        $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson("/api/shops/{$shop->id}/hotspot-template")
            ->assertOk()
            ->assertJsonPath('hotspot_template', 'classic_dark')
            ->assertJsonPath('premium_unlocked', false)
            ->assertJsonCount(6, 'templates');

        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson("/api/shops/{$shop->id}/hotspot-template", ['hotspot_template' => 'classic_dark'])
            ->assertOk()
            ->assertJsonPath('hotspot_template', 'classic_dark');
    }

    public function test_tenant_admin_without_a_premium_plan_cannot_save_a_premium_template_via_the_api(): void
    {
        [$tenant, $shop] = $this->fixture();
        BillingPlan::query()->update(['supports_premium_hotspot_templates' => false]);
        $user = User::factory()->create(['tenant_id' => $tenant->id, 'role' => 'tenant_admin', 'is_active' => true]);
        $token = $user->createToken('Test Device')->plainTextToken;

        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson("/api/shops/{$shop->id}/hotspot-template", ['hotspot_template' => 'bright_minimal'])
            ->assertStatus(422);

        $this->assertSame('classic_dark', $shop->fresh()->hotspot_template);
    }

    public function test_tenant_admin_with_a_premium_plan_can_save_a_premium_template_via_the_api(): void
    {
        [$tenant, $shop] = $this->fixture();
        $premiumPlan = BillingPlan::create([
            'name' => 'Premium Templates',
            'slug' => 'premium-templates-'.$tenant->id,
            'monthly_price' => 20000,
            'currency' => 'NGN',
            'supports_premium_hotspot_templates' => true,
            'supports_remove_powered_by' => true,
            'is_active' => true,
        ]);
        TenantBillingSubscription::create([
            'tenant_id' => $tenant->id,
            'billing_plan_id' => $premiumPlan->id,
            'status' => 'active',
            'amount' => $premiumPlan->monthly_price,
            'currency' => $premiumPlan->currency,
            'current_period_starts_at' => now(),
            'current_period_ends_at' => now()->addMonth(),
        ]);
        $user = User::factory()->create(['tenant_id' => $tenant->id, 'role' => 'tenant_admin', 'is_active' => true]);
        $token = $user->createToken('Test Device')->plainTextToken;

        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson("/api/shops/{$shop->id}/hotspot-template", [
                'hotspot_template' => 'bright_minimal',
                'hide_powered_by' => true,
            ])
            ->assertOk()
            ->assertJsonPath('hotspot_template', 'bright_minimal')
            ->assertJsonPath('hide_powered_by', true);
    }

    public function test_a_tenant_admin_cannot_view_another_tenants_hotspot_template(): void
    {
        [$tenantOne] = $this->fixture('Tenant One', 'Shop One');
        [$tenantTwo, $shopTwo] = $this->fixture('Tenant Two', 'Shop Two');
        $user = User::factory()->create(['tenant_id' => $tenantOne->id, 'role' => 'tenant_admin', 'is_active' => true]);
        $token = $user->createToken('Test Device')->plainTextToken;

        $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson("/api/shops/{$shopTwo->id}/hotspot-template")
            ->assertForbidden();
    }

    /**
     * "can we have preview of the template on mobile" (2026-12-12) -- the
     * mint endpoint itself just needs to return a working, correctly
     * signed URL; HotspotPortalTest's own "template_preview" tests cover
     * what that URL actually renders.
     */
    public function test_tenant_admin_can_mint_a_preview_url_and_it_resolves_correctly(): void
    {
        [$tenant, $shop] = $this->fixture();
        $user = User::factory()->create(['tenant_id' => $tenant->id, 'role' => 'tenant_admin', 'is_active' => true]);
        $token = $user->createToken('Test Device')->plainTextToken;

        $response = $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson("/api/shops/{$shop->id}/hotspot-template/preview-url?template=classic_dark")
            ->assertOk();

        $url = $response->json('url');
        $this->assertNotEmpty($url);
        $this->assertStringContainsString('/hotspot-template-preview/'.$shop->id, $url);
        $this->assertStringContainsString('signature=', $url);

        $this->get($url)->assertOk();
    }

    /**
     * "if i clicked preview template i get error 'The hide powered by
     * field must be true or false'" (2026-12-12) -- Dio (the mobile app's
     * HTTP client) serializes a Dart `bool` query parameter as the LITERAL
     * STRING "true"/"false" when building a GET request's query string.
     * Laravel's `boolean` validation rule only ever accepts
     * true/false/0/1/'0'/'1' (see ValidatesAttributes::validateBoolean()),
     * never the strings 'true'/'false' -- so every real mobile preview
     * request was rejected outright, even though the earlier
     * mint-a-preview-url test above never caught this (it omits
     * hide_powered_by entirely, relying on the `nullable` rule, which
     * never exercises what Dio actually sends on the wire). The mobile
     * fix sends 0/1 instead; this locks in both halves -- the literal
     * strings 'true'/'false' are confirmed rejected, 0/1 are confirmed
     * accepted -- so this can't silently regress on either end again.
     */
    public function test_preview_url_minting_rejects_the_literal_strings_true_and_false_but_accepts_zero_and_one(): void
    {
        [$tenant, $shop] = $this->fixture();
        $user = User::factory()->create(['tenant_id' => $tenant->id, 'role' => 'tenant_admin', 'is_active' => true]);
        $token = $user->createToken('Test Device')->plainTextToken;

        $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson("/api/shops/{$shop->id}/hotspot-template/preview-url?template=classic_dark&hide_powered_by=true")
            ->assertStatus(422);

        $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson("/api/shops/{$shop->id}/hotspot-template/preview-url?template=classic_dark&hide_powered_by=1")
            ->assertOk();

        $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson("/api/shops/{$shop->id}/hotspot-template/preview-url?template=classic_dark&hide_powered_by=0")
            ->assertOk();
    }

    /**
     * Live preview (2026-12-18): unsaved design choices travel inside the
     * signed link and show on the preview, without being saved. An invalid
     * value (a script tag as the colour) is dropped rather than rendered.
     */
    public function test_preview_url_carries_unsaved_design_choices_without_saving_them(): void
    {
        [$tenant, $shop] = $this->fixture();
        $user = User::factory()->create(['tenant_id' => $tenant->id, 'role' => 'tenant_admin', 'is_active' => true]);
        $token = $user->createToken('Test Device')->plainTextToken;

        $query = http_build_query([
            'template' => 'classic_dark',
            'design' => [
                'heading' => 'Unsaved Live Heading',
                'accent_color' => '</style><script>alert(1)</script>',
                'show_banner' => 0,
            ],
        ]);

        $url = $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson("/api/shops/{$shop->id}/hotspot-template/preview-url?{$query}")
            ->assertOk()
            ->json('url');

        $this->get($url)
            ->assertOk()
            ->assertSee('Unsaved Live Heading')
            ->assertDontSee('<script>alert(1)</script>', false);

        $this->assertNull($shop->fresh()->portal_settings['heading'] ?? null);
    }

    public function test_preview_url_minting_rejects_an_unknown_template_key(): void
    {
        [$tenant, $shop] = $this->fixture();
        $user = User::factory()->create(['tenant_id' => $tenant->id, 'role' => 'tenant_admin', 'is_active' => true]);
        $token = $user->createToken('Test Device')->plainTextToken;

        $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson("/api/shops/{$shop->id}/hotspot-template/preview-url?template=not-a-real-template")
            ->assertStatus(422);
    }

    public function test_staff_without_hotspot_template_permission_cannot_reach_the_api(): void
    {
        [$tenant, $shop] = $this->fixture();
        $staff = User::factory()->create([
            'tenant_id' => $tenant->id,
            'role' => 'tenant_staff',
            'is_active' => true,
            'permissions' => ['vouchers'],
        ]);
        $token = $staff->createToken('Test Device')->plainTextToken;

        $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson("/api/shops/{$shop->id}/hotspot-template")
            ->assertForbidden();
    }

    private function fixture(string $tenantName = 'Demo Tenant', string $shopName = 'Demo Shop'): array
    {
        $tenant = Tenant::create(['company_name' => $tenantName, 'owner_email' => fake()->unique()->safeEmail()]);
        // 2026-12-11: creating a voucher batch now checks BillingPlanLimits::
        // assertCanManageVouchers() -- an active platform subscription on
        // every tenant this file's voucher tests exercise.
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
        $shop = Shop::create(['tenant_id' => $tenant->id, 'name' => $shopName]);
        $package = Package::create([
            'shop_id' => $shop->id, 'name' => 'Home 10M', 'service_type' => 'hotspot', 'price' => 500,
            'currency' => 'NGN', 'limit_uptime_seconds' => 3600, 'speed_limit_profile' => '5M/5M', 'is_active' => true,
        ]);

        return [$tenant, $shop, $package];
    }
}
