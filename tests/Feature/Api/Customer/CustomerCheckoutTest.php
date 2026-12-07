<?php

namespace Tests\Feature\Api\Customer;

use App\Models\CustomerAccount;
use App\Models\Package;
use App\Models\Router;
use App\Models\Shop;
use App\Models\Tenant;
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
