<?php

namespace Tests\Feature\Api\Customer;

use App\Models\BillingPlan;
use App\Models\CustomerAccount;
use App\Models\Package;
use App\Models\Payment;
use App\Models\Router;
use App\Models\Shop;
use App\Models\Tenant;
use App\Models\TenantBillingSubscription;
use App\Models\Voucher;
use App\Models\VoucherBatch;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Part B phase 4: browsing shops/packages, buying a package as a voucher
 * (an app purchase is never tied to "the device currently on this
 * hotspot's captive portal" the way the web portal is -- see
 * CheckoutController's own docblock), and redeeming a voucher code
 * afterward. Mirrors the equivalent web-portal flows in
 * tests/Feature/HotspotPortalTest.php wherever the underlying mechanism
 * is actually shared (Payment creation, HotspotHostedCheckoutManager,
 * VoucherManagementService::redeem()).
 */
class CustomerCheckoutTest extends TestCase
{
    use RefreshDatabase;

    public function test_customer_can_list_active_shops(): void
    {
        $shop = $this->makeShop();
        Shop::create(['tenant_id' => $shop->tenant_id, 'name' => 'Inactive Shop', 'is_active' => false]);

        $token = $this->tokenFor($this->verifiedAccount('08012345678'));

        $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson('/api/customer/shops')
            ->assertOk()
            ->assertJsonCount(1, 'shops')
            ->assertJsonPath('shops.0.name', $shop->name);
    }

    public function test_customer_can_list_a_shops_active_hotspot_packages(): void
    {
        $shop = $this->makeShop();
        $active = $this->makePackage($shop, 'Daily', 100);
        Package::create(['shop_id' => $shop->id, 'name' => 'Inactive', 'price' => 50, 'currency' => 'NGN', 'limit_uptime_seconds' => 3600, 'speed_limit_profile' => '1M/1M', 'is_active' => false]);
        Package::create(['shop_id' => $shop->id, 'name' => 'PPPoE Only', 'price' => 5000, 'currency' => 'NGN', 'limit_uptime_seconds' => 2592000, 'speed_limit_profile' => '5M/5M', 'is_active' => true, 'service_type' => 'pppoe']);

        $token = $this->tokenFor($this->verifiedAccount('08012345678'));

        $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson("/api/customer/shops/{$shop->id}/packages")
            ->assertOk()
            ->assertJsonCount(1, 'packages')
            ->assertJsonPath('packages.0.id', $active->id);
    }

    public function test_checkout_creates_a_voucher_purchase_and_returns_a_checkout_url(): void
    {
        config(['services.monnify.base_url' => 'https://sandbox.monnify.com']);
        Http::fake([
            'sandbox.monnify.com/api/v1/auth/login' => Http::response([
                'requestSuccessful' => true,
                'responseBody' => ['accessToken' => 'MONNIFY_TOKEN'],
            ]),
            'sandbox.monnify.com/api/v1/merchant/transactions/init-transaction' => Http::response([
                'requestSuccessful' => true,
                'responseBody' => [
                    'transactionReference' => 'MNFY|1',
                    'paymentReference' => 'pending',
                    'checkoutUrl' => 'https://sandbox.sdk.monnify.com/checkout/demo',
                ],
            ]),
        ]);

        $shop = $this->makeShop(['payment_gateway_settings' => [
            'monnify' => ['public_key' => 'MK_TEST', 'secret_key' => 'MSK_TEST', 'contract_code' => '123'],
        ]]);
        $shop->update(['payment_gateway' => 'monnify']);
        $package = $this->makePackage($shop, 'Daily', 100);

        $account = $this->verifiedAccount('08012345678');
        $token = $this->tokenFor($account);

        $response = $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson('/api/customer/checkout', ['shop_id' => $shop->id, 'package_id' => $package->id]);

        $response->assertOk()->assertJsonPath('checkout_url', 'https://sandbox.sdk.monnify.com/checkout/demo');

        $this->assertDatabaseHas('payments', [
            'shop_id' => $shop->id,
            'package_id' => $package->id,
            'status' => 'pending',
        ]);
    }

    public function test_checkout_returns_manual_bank_details_when_shop_uses_manual_bank(): void
    {
        $shop = $this->makeShop(['payment_gateway_settings' => [
            'manual_bank' => [
                'bank_name' => 'MMS Microfinance Bank',
                'account_name' => 'MMS Shop Collections',
                'account_number' => '1234567890',
            ],
        ]]);
        $shop->update(['payment_gateway' => 'manual_bank']);
        $package = $this->makePackage($shop, 'Daily', 100);

        $token = $this->tokenFor($this->verifiedAccount('08012345678'));

        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson('/api/customer/checkout', ['shop_id' => $shop->id, 'package_id' => $package->id])
            ->assertOk()
            ->assertJsonPath('manual_bank_transfer.account_number', '1234567890');
    }

    public function test_voucher_redeem_succeeds_and_creates_a_subscription(): void
    {
        $shop = $this->makeShop();
        Router::create([
            'shop_id' => $shop->id,
            'name' => 'Main Router',
            'nas_identifier' => 'demo-router',
            'wireguard_internal_ip' => '10.8.0.20',
            'shared_secret' => 'radius-secret',
        ]);
        $package = $this->makePackage($shop, 'Daily', 100);
        $batch = VoucherBatch::create([
            'shop_id' => $shop->id,
            'package_id' => $package->id,
            'name' => 'Batch',
            'quantity' => 1,
        ]);
        $voucher = Voucher::create([
            'voucher_batch_id' => $batch->id,
            'shop_id' => $shop->id,
            'package_id' => $package->id,
            'code' => 'ABC12345',
            'status' => 'unused',
        ]);

        $token = $this->tokenFor($this->verifiedAccount('08012345678'));

        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson('/api/customer/vouchers/redeem', ['code' => 'abc 12345', 'mac_address' => 'AA:BB:CC:DD:EE:FF'])
            ->assertOk()
            ->assertJsonPath('subscription.shop', $shop->name);

        $this->assertSame('used', $voucher->fresh()->status);
    }

    /**
     * 2026-12-11, direct request ("end users able to buy voucher on their
     * app and it's stored there until when they use it"): confirms the
     * Payment.payload->customer_account_id link CheckoutController::store()
     * already writes is actually queryable (this is also the first thing
     * in this codebase to filter on a JSON payload column against the
     * SQLite test database, not just MySQL).
     */
    public function test_customer_can_list_their_own_purchased_vouchers(): void
    {
        $shop = $this->makeShop();
        $package = $this->makePackage($shop, 'Daily', 100);
        $account = $this->verifiedAccount('08012345678');
        $otherAccount = $this->verifiedAccount('08099998888');

        $batch = VoucherBatch::create(['shop_id' => $shop->id, 'package_id' => $package->id, 'name' => 'App Batch', 'quantity' => 2]);
        $myVoucher = Voucher::create(['voucher_batch_id' => $batch->id, 'shop_id' => $shop->id, 'package_id' => $package->id, 'code' => 'MMS-MINE01', 'status' => 'unused']);
        $othersVoucher = Voucher::create(['voucher_batch_id' => $batch->id, 'shop_id' => $shop->id, 'package_id' => $package->id, 'code' => 'MMS-THEIRS', 'status' => 'unused']);

        Payment::create([
            'shop_id' => $shop->id, 'package_id' => $package->id, 'voucher_id' => $myVoucher->id,
            'provider' => 'monnify', 'tx_ref' => 'HSF-MINE', 'amount' => 100, 'currency' => 'NGN',
            'status' => 'successful', 'paid_at' => now(),
            'payload' => ['as_voucher' => true, 'customer_account_id' => $account->id],
        ]);
        Payment::create([
            'shop_id' => $shop->id, 'package_id' => $package->id, 'voucher_id' => $othersVoucher->id,
            'provider' => 'monnify', 'tx_ref' => 'HSF-THEIRS', 'amount' => 100, 'currency' => 'NGN',
            'status' => 'successful', 'paid_at' => now(),
            'payload' => ['as_voucher' => true, 'customer_account_id' => $otherAccount->id],
        ]);

        $token = $this->tokenFor($account);

        $response = $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson('/api/customer/vouchers');

        $response->assertOk()->assertJsonCount(1, 'vouchers');
        $this->assertSame('MMS-MINE01', $response->json('vouchers.0.code'));
        $this->assertSame('unused', $response->json('vouchers.0.status'));
    }

    public function test_voucher_redeem_rejects_an_unknown_code(): void
    {
        $token = $this->tokenFor($this->verifiedAccount('08012345678'));

        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson('/api/customer/vouchers/redeem', ['code' => 'NOPE1234', 'mac_address' => 'AA:BB:CC:DD:EE:FF'])
            ->assertStatus(422);
    }

    private function makeShop(array $tenantOverrides = []): Shop
    {
        $tenant = Tenant::create(array_merge([
            'company_name' => 'Demo ISP',
            'owner_email' => fake()->unique()->safeEmail(),
        ], $tenantOverrides));

        // 2026-12-11: voucher redemption now checks BillingPlanLimits::
        // tenantHasUsableBillingAccess() -- an active platform subscription
        // on every tenant this file's redemption tests exercise.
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

        return Shop::create(['tenant_id' => $tenant->id, 'name' => 'Demo Shop']);
    }

    private function makePackage(Shop $shop, string $name, float $price): Package
    {
        return Package::create([
            'shop_id' => $shop->id,
            'name' => $name,
            'price' => $price,
            'currency' => 'NGN',
            'limit_uptime_seconds' => 86400,
            'speed_limit_profile' => '2M/2M',
            'is_active' => true,
        ]);
    }

    private function verifiedAccount(string $phone): CustomerAccount
    {
        $account = new CustomerAccount(['phone' => $phone, 'email' => 'jane@example.com']);
        $account->forceFill(['email_verified_at' => now(), 'pin_hash' => Hash::make('1234')])->save();

        return $account;
    }

    private function tokenFor(CustomerAccount $account): string
    {
        return $account->createToken('Test Phone', ['customer'])->plainTextToken;
    }
}
