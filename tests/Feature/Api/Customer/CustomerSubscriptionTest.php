<?php

namespace Tests\Feature\Api\Customer;

use App\Models\Customer;
use App\Models\CustomerAccount;
use App\Models\Package;
use App\Models\PppoeSubscriber;
use App\Models\Shop;
use App\Models\Subscription;
use App\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * "Everything belonging to this phone number" -- the whole point of using
 * phone as the account identifier is that a customer's real hotspot/PPPoE
 * history shows up automatically the moment they register with the same
 * number they already used at checkout, no manual linking step.
 */
class CustomerSubscriptionTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_surfaces_a_matching_hotspot_subscription_by_phone(): void
    {
        $shop = $this->makeShop();
        $package = Package::create(['shop_id' => $shop->id, 'name' => 'Daily', 'price' => 100, 'limit_uptime_seconds' => 86400, 'speed_limit_profile' => '2M/2M']);
        Customer::create(['shop_id' => $shop->id, 'mac_address' => 'AA:BB:CC:DD:EE:FF', 'phone' => '08012345678']);
        Subscription::create([
            'shop_id' => $shop->id,
            'mac_address' => 'AA:BB:CC:DD:EE:FF',
            'package_id' => $package->id,
            'starts_at' => now(),
            'expires_at' => now()->addDay(),
        ]);

        $account = $this->verifiedAccount('08012345678');
        $token = $account->createToken('Test Phone', ['customer'])->plainTextToken;

        $response = $this->withHeader('Authorization', "Bearer {$token}")->getJson('/api/customer/subscriptions');

        $response->assertOk()
            ->assertJsonCount(1, 'subscriptions')
            ->assertJsonPath('subscriptions.0.type', 'hotspot')
            ->assertJsonPath('subscriptions.0.shop', $shop->name)
            ->assertJsonPath('subscriptions.0.package', 'Daily');
    }

    public function test_it_surfaces_a_matching_pppoe_subscriber_by_phone(): void
    {
        $shop = $this->makeShop();
        $package = Package::create(['shop_id' => $shop->id, 'name' => 'Monthly PPPoE', 'price' => 5000, 'limit_uptime_seconds' => 2592000, 'speed_limit_profile' => '5M/5M']);
        PppoeSubscriber::create([
            'shop_id' => $shop->id,
            'package_id' => $package->id,
            'username' => 'subscriber1',
            'password' => 'secret',
            'phone' => '08012345678',
            'starts_at' => now(),
            'expires_at' => now()->addMonth(),
        ]);

        $account = $this->verifiedAccount('08012345678');
        $token = $account->createToken('Test Phone', ['customer'])->plainTextToken;

        $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson('/api/customer/subscriptions')
            ->assertOk()
            ->assertJsonCount(1, 'subscriptions')
            ->assertJsonPath('subscriptions.0.type', 'pppoe')
            ->assertJsonPath('subscriptions.0.package', 'Monthly PPPoE');
    }

    public function test_it_never_surfaces_another_phone_numbers_subscription(): void
    {
        $shop = $this->makeShop();
        $package = Package::create(['shop_id' => $shop->id, 'name' => 'Daily', 'price' => 100, 'limit_uptime_seconds' => 86400, 'speed_limit_profile' => '2M/2M']);
        Customer::create(['shop_id' => $shop->id, 'mac_address' => 'AA:BB:CC:DD:EE:FF', 'phone' => '08099999999']);
        Subscription::create([
            'shop_id' => $shop->id,
            'mac_address' => 'AA:BB:CC:DD:EE:FF',
            'package_id' => $package->id,
            'starts_at' => now(),
            'expires_at' => now()->addDay(),
        ]);

        $account = $this->verifiedAccount('08012345678');
        $token = $account->createToken('Test Phone', ['customer'])->plainTextToken;

        $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson('/api/customer/subscriptions')
            ->assertOk()
            ->assertJsonCount(0, 'subscriptions');
    }

    private function makeShop(): Shop
    {
        $tenant = Tenant::create(['company_name' => 'Demo ISP', 'owner_email' => fake()->unique()->safeEmail()]);

        return Shop::create(['tenant_id' => $tenant->id, 'name' => 'Demo Shop']);
    }

    private function verifiedAccount(string $phone): CustomerAccount
    {
        $account = new CustomerAccount(['phone' => $phone, 'email' => 'jane@example.com']);
        $account->forceFill(['email_verified_at' => now(), 'pin_hash' => Hash::make('1234')])->save();

        return $account;
    }
}
