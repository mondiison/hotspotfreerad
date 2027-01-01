<?php

namespace Tests\Feature\Api\Customer;

use App\Models\Customer;
use App\Models\CustomerAccount;
use App\Models\CustomerNotification;
use App\Models\Package;
use App\Models\Payment;
use App\Models\Shop;
use App\Models\Tenant;
use App\Services\CustomerNotificationService;
use App\Services\FcmPushService;
use App\Services\HotspotPaymentConfirmationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * The FCM/notification backend -- deliberately built without
 * kreait/laravel-firebase (see FcmPushService's own docblock), so these
 * tests exercise the no-credentials no-op path throughout (the test
 * environment never has FIREBASE_CREDENTIALS set, matching production
 * before a real Firebase project exists) plus the device-token and
 * notification-center API surface, which doesn't depend on FCM actually
 * sending anything.
 */
class CustomerNotificationTest extends TestCase
{
    use RefreshDatabase;

    public function test_sending_a_notification_persists_it_even_with_no_device_registered(): void
    {
        $account = $this->verifiedAccount('+2348012345678');

        app(CustomerNotificationService::class)->send($account, 'Payment received', 'Your plan is active.');

        $this->assertDatabaseHas('customer_notifications', [
            'customer_account_id' => $account->id,
            'title' => 'Payment received',
            'sent_via_push' => false,
        ]);
    }

    public function test_fcm_push_service_no_ops_cleanly_when_firebase_is_not_configured(): void
    {
        config(['services.firebase.credentials' => null]);

        $result = app(FcmPushService::class)->send('some-device-token', 'Title', 'Body');

        $this->assertFalse($result['success']);
        $this->assertFalse($result['should_prune']);
    }

    public function test_a_customer_can_register_a_device_token(): void
    {
        $account = $this->verifiedAccount('+2348012345678');
        $token = $account->createToken('Test Phone', ['customer'])->plainTextToken;

        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson('/api/customer/device-tokens', ['token' => 'device-token-abc', 'device_name' => 'Pixel 8'])
            ->assertOk();

        $this->assertDatabaseHas('fcm_tokens', [
            'customer_account_id' => $account->id,
            'token' => 'device-token-abc',
            'device_name' => 'Pixel 8',
        ]);
    }

    public function test_re_registering_an_existing_token_transfers_it_to_the_current_account(): void
    {
        $oldAccount = $this->verifiedAccount('+2348011111111');
        $oldAccount->fcmTokens()->create(['token' => 'shared-device-token']);

        $newAccount = $this->verifiedAccount('+2348022222222');
        $apiToken = $newAccount->createToken('Test Phone', ['customer'])->plainTextToken;

        $this->withHeader('Authorization', "Bearer {$apiToken}")
            ->postJson('/api/customer/device-tokens', ['token' => 'shared-device-token'])
            ->assertOk();

        $this->assertDatabaseCount('fcm_tokens', 1);
        $this->assertDatabaseHas('fcm_tokens', [
            'token' => 'shared-device-token',
            'customer_account_id' => $newAccount->id,
        ]);
    }

    public function test_a_customer_can_remove_their_own_device_token(): void
    {
        $account = $this->verifiedAccount('+2348012345678');
        $account->fcmTokens()->create(['token' => 'device-token-abc']);
        $apiToken = $account->createToken('Test Phone', ['customer'])->plainTextToken;

        $this->withHeader('Authorization', "Bearer {$apiToken}")
            ->deleteJson('/api/customer/device-tokens', ['token' => 'device-token-abc'])
            ->assertOk();

        $this->assertDatabaseCount('fcm_tokens', 0);
    }

    public function test_a_customer_can_list_their_own_notifications(): void
    {
        $account = $this->verifiedAccount('+2348012345678');
        CustomerNotification::create(['customer_account_id' => $account->id, 'title' => 'Payment received', 'body' => 'Body']);
        $apiToken = $account->createToken('Test Phone', ['customer'])->plainTextToken;

        $this->withHeader('Authorization', "Bearer {$apiToken}")
            ->getJson('/api/customer/notifications')
            ->assertOk()
            ->assertJsonPath('notifications.data.0.title', 'Payment received');
    }

    public function test_a_customer_cannot_see_another_accounts_notifications(): void
    {
        $otherAccount = $this->verifiedAccount('+2348011111111');
        CustomerNotification::create(['customer_account_id' => $otherAccount->id, 'title' => 'Not yours', 'body' => 'Body']);

        $account = $this->verifiedAccount('+2348022222222');
        $apiToken = $account->createToken('Test Phone', ['customer'])->plainTextToken;

        $this->withHeader('Authorization', "Bearer {$apiToken}")
            ->getJson('/api/customer/notifications')
            ->assertOk()
            ->assertJsonCount(0, 'notifications.data');
    }

    public function test_a_customer_can_mark_their_own_notification_as_read(): void
    {
        $account = $this->verifiedAccount('+2348012345678');
        $notification = CustomerNotification::create(['customer_account_id' => $account->id, 'title' => 'Payment received', 'body' => 'Body']);
        $apiToken = $account->createToken('Test Phone', ['customer'])->plainTextToken;

        $this->withHeader('Authorization', "Bearer {$apiToken}")
            ->postJson("/api/customer/notifications/{$notification->id}/read")
            ->assertOk();

        $this->assertNotNull($notification->fresh()->read_at);
    }

    public function test_a_customer_cannot_mark_another_accounts_notification_as_read(): void
    {
        $otherAccount = $this->verifiedAccount('+2348011111111');
        $notification = CustomerNotification::create(['customer_account_id' => $otherAccount->id, 'title' => 'Not yours', 'body' => 'Body']);

        $account = $this->verifiedAccount('+2348022222222');
        $apiToken = $account->createToken('Test Phone', ['customer'])->plainTextToken;

        $this->withHeader('Authorization', "Bearer {$apiToken}")
            ->postJson("/api/customer/notifications/{$notification->id}/read")
            ->assertForbidden();

        $this->assertNull($notification->fresh()->read_at);
    }

    public function test_a_confirmed_hotspot_payment_notifies_the_matching_customer_account(): void
    {
        $account = $this->verifiedAccount('+2348012345678');

        $tenant = Tenant::create(['company_name' => 'Demo ISP', 'owner_email' => fake()->unique()->safeEmail()]);
        $shop = Shop::create(['tenant_id' => $tenant->id, 'name' => 'Demo Shop']);
        $package = Package::create(['shop_id' => $shop->id, 'name' => 'Daily', 'price' => 100, 'limit_uptime_seconds' => 86400, 'speed_limit_profile' => '2M/2M']);
        $customer = Customer::create(['shop_id' => $shop->id, 'mac_address' => 'AA:BB:CC:DD:EE:FF', 'phone' => '+2348012345678']);
        $payment = Payment::create([
            'shop_id' => $shop->id,
            'package_id' => $package->id,
            'customer_id' => $customer->id,
            'tx_ref' => 'TEST-REF-1',
            'amount' => 100,
            'currency' => 'NGN',
            'status' => 'pending',
            'payload' => ['mac' => 'AA:BB:CC:DD:EE:FF'],
        ]);

        app(HotspotPaymentConfirmationService::class)->markPaidAndGrantAccess($payment, []);

        $this->assertDatabaseHas('customer_notifications', [
            'customer_account_id' => $account->id,
            'title' => 'Payment received',
        ]);
    }

    public function test_an_unmatched_phone_number_never_blocks_the_payment_grant(): void
    {
        $tenant = Tenant::create(['company_name' => 'Demo ISP', 'owner_email' => fake()->unique()->safeEmail()]);
        $shop = Shop::create(['tenant_id' => $tenant->id, 'name' => 'Demo Shop']);
        $package = Package::create(['shop_id' => $shop->id, 'name' => 'Daily', 'price' => 100, 'limit_uptime_seconds' => 86400, 'speed_limit_profile' => '2M/2M']);
        $customer = Customer::create(['shop_id' => $shop->id, 'mac_address' => 'AA:BB:CC:DD:EE:FF', 'phone' => '+2348099999999']);
        $payment = Payment::create([
            'shop_id' => $shop->id,
            'package_id' => $package->id,
            'customer_id' => $customer->id,
            'tx_ref' => 'TEST-REF-2',
            'amount' => 100,
            'currency' => 'NGN',
            'status' => 'pending',
            'payload' => ['mac' => 'AA:BB:CC:DD:EE:FF'],
        ]);

        $result = app(HotspotPaymentConfirmationService::class)->markPaidAndGrantAccess($payment, []);

        $this->assertNotNull($result);
        $this->assertDatabaseCount('customer_notifications', 0);
    }

    private function verifiedAccount(string $phone): CustomerAccount
    {
        $account = new CustomerAccount(['phone' => $phone, 'email' => 'jane@example.com']);
        $account->forceFill(['email_verified_at' => now(), 'pin_hash' => Hash::make('1234')])->save();

        return $account;
    }
}
