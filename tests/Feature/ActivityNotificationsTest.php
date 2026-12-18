<?php

namespace Tests\Feature;

use App\Models\BillingPlan;
use App\Models\Package;
use App\Models\Payment;
use App\Models\PushDeviceToken;
use App\Models\Shop;
use App\Models\Tenant;
use App\Models\TenantBillingSubscription;
use App\Models\User;
use App\Notifications\EventNotification;
use App\Services\ActivityNotifier;
use App\Support\NotificationEvents;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Phase 4 (2026-12-18): activity notifications, preferences, push tokens. */
class ActivityNotificationsTest extends TestCase
{
    use RefreshDatabase;

    private function fixture(): array
    {
        $tenant = Tenant::create(['company_name' => 'Notify ISP', 'owner_email' => 'n@example.com']);
        $shop = Shop::create(['tenant_id' => $tenant->id, 'name' => 'Main Shop']);
        $other = Shop::create(['tenant_id' => $tenant->id, 'name' => 'Branch']);
        $package = Package::create(['shop_id' => $shop->id, 'name' => 'Daily 5GB', 'price' => 500, 'currency' => 'NGN', 'limit_uptime_seconds' => 86400, 'speed_limit_profile' => '5M/5M', 'is_active' => true]);
        $admin = User::factory()->create(['tenant_id' => $tenant->id, 'role' => 'tenant_admin', 'is_active' => true]);
        $operator = User::factory()->create(['tenant_id' => $tenant->id, 'role' => 'tenant_staff', 'shop_id' => $shop->id, 'is_active' => true]);
        $otherOperator = User::factory()->create(['tenant_id' => $tenant->id, 'role' => 'tenant_staff', 'shop_id' => $other->id, 'is_active' => true]);

        return [$tenant, $shop, $package, $admin, $operator, $otherOperator];
    }

    public function test_an_online_payment_notifies_the_shops_operator_and_admin_without_secrets(): void
    {
        [, $shop, $package, $admin, $operator, $otherOperator] = $this->fixture();
        $payment = Payment::create([
            'shop_id' => $shop->id, 'package_id' => $package->id, 'provider' => 'paystack', 'tx_ref' => 'TX-SECRET-123',
            'amount' => 500, 'currency' => 'NGN', 'status' => 'successful', 'paid_at' => now(),
        ]);

        app(ActivityNotifier::class)->paymentReceived($payment);

        $this->assertSame(1, $admin->notifications()->count());
        $this->assertSame(1, $operator->notifications()->count());
        $this->assertSame(0, $otherOperator->notifications()->count());

        $data = $operator->notifications()->first()->data;
        $this->assertSame(NotificationEvents::PAYMENT_RECEIVED, $data['event']);
        $this->assertSame('Payment received: NGN 500', $data['label']);
        $this->assertStringNotContainsString('TX-SECRET-123', json_encode($data));
    }

    public function test_cash_entries_do_not_notify_and_a_disabled_event_is_skipped(): void
    {
        [, $shop, $package, $admin, $operator] = $this->fixture();
        $operator->forceFill(['notification_preferences' => [NotificationEvents::PAYMENT_RECEIVED => false]])->save();

        $cash = Payment::create(['shop_id' => $shop->id, 'package_id' => $package->id, 'provider' => 'voucher_cash', 'tx_ref' => 'C1', 'amount' => 500, 'currency' => 'NGN', 'status' => 'successful']);
        app(ActivityNotifier::class)->paymentReceived($cash);
        $this->assertSame(0, $admin->notifications()->count());

        $online = Payment::create(['shop_id' => $shop->id, 'package_id' => $package->id, 'provider' => 'monnify', 'tx_ref' => 'O1', 'amount' => 500, 'currency' => 'NGN', 'status' => 'successful']);
        app(ActivityNotifier::class)->paymentReceived($online);
        $this->assertSame(1, $admin->notifications()->count());
        $this->assertSame(0, $operator->notifications()->count());
    }

    public function test_api_lists_marks_read_and_updates_preferences(): void
    {
        [, , , $admin] = $this->fixture();
        $admin->notify(new EventNotification(NotificationEvents::ROUTER_ALERT, 'Router unreachable', 'R1 stopped responding.'));
        $token = $admin->createToken('Phone')->plainTextToken;

        $id = $this->withToken($token)->getJson('/api/notifications')
            ->assertOk()
            ->assertJsonPath('meta.unread_count', 1)
            ->assertJsonPath('data.0.title', 'Router unreachable')
            ->json('data.0.id');

        $this->withToken($token)->postJson("/api/notifications/{$id}/read")->assertOk()->assertJsonPath('unread_count', 0);

        $this->withToken($token)->putJson('/api/notification-preferences', [
            'events' => ['router_alert' => false, 'not_a_real_event' => true],
            'quiet_hours_start' => '22:00',
            'quiet_hours_end' => '07:00',
        ])->assertOk()->assertJsonPath('quiet_hours_start', '22:00');

        $admin->refresh();
        $this->assertFalse(NotificationEvents::enabledFor($admin, 'router_alert'));
        $this->assertArrayNotHasKey('not_a_real_event', $admin->notification_preferences);
        $this->assertTrue(NotificationEvents::inQuietHours($admin, now()->setTime(23, 30)));
        $this->assertFalse(NotificationEvents::inQuietHours($admin, now()->setTime(12, 0)));
    }

    public function test_push_tokens_register_and_are_removed_with_their_login(): void
    {
        [, , , $admin] = $this->fixture();
        $login = $admin->createToken('Phone');

        $this->withToken($login->plainTextToken)->postJson('/api/push-tokens', ['token' => 'fcm-token-abc'])->assertOk();
        $this->assertDatabaseHas('push_device_tokens', ['token' => 'fcm-token-abc', 'personal_access_token_id' => $login->accessToken->id]);

        $login->accessToken->delete();
        $this->assertDatabaseMissing('push_device_tokens', ['token' => 'fcm-token-abc']);
    }

    public function test_push_is_silent_until_configured_and_sends_once_it_is(): void
    {
        [, , , $admin] = $this->fixture();
        PushDeviceToken::create(['user_id' => $admin->id, 'token' => 'device-1']);
        Http::fake([
            'oauth2.googleapis.com/*' => Http::response(['access_token' => 'ya29.test']),
            'fcm.googleapis.com/*' => Http::response(['name' => 'projects/demo-project/messages/1']),
        ]);

        $admin->notify(new EventNotification(NotificationEvents::ROUTER_ALERT, 'Router unreachable', 'R1 stopped responding.'));
        Http::assertNothingSent();
        $this->assertSame(1, $admin->notifications()->count());

        // Configure FCM with a throwaway service-account key.
        // Windows PHP builds can need an explicit openssl.cnf to generate keys.
        $sslConfig = array_filter([getenv('OPENSSL_CONF') ?: null, PHP_BINARY ? dirname(PHP_BINARY).'/extras/ssl/openssl.cnf' : null], fn ($path) => $path && is_file($path));
        $options = ['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA] + ($sslConfig ? ['config' => reset($sslConfig)] : []);
        $key = openssl_pkey_new($options);
        if ($key === false) {
            $this->markTestSkipped('OpenSSL cannot generate a test key on this machine.');
        }
        openssl_pkey_export($key, $privateKey, null, $options);
        $credentials = tempnam(sys_get_temp_dir(), 'fcm');
        file_put_contents($credentials, json_encode(['project_id' => 'demo-project', 'client_email' => 'svc@example.iam.gserviceaccount.com', 'private_key' => $privateKey]));
        config(['services.firebase.credentials' => $credentials]);

        $admin->notify(new EventNotification(NotificationEvents::ROUTER_ALERT, 'Router unreachable', 'R1 stopped responding.'));

        Http::assertSent(fn ($request) => str_contains($request->url(), 'fcm.googleapis.com/v1/projects/demo-project/messages:send')
            && $request['message']['token'] === 'device-1'
            && $request['message']['notification']['title'] === 'Router unreachable');
        @unlink($credentials);
    }

    public function test_billing_expiring_reminder_is_sent_once_per_period(): void
    {
        [$tenant, , , $admin] = $this->fixture();
        $plan = BillingPlan::create(['name' => 'P', 'slug' => 'p', 'monthly_price' => 1000, 'currency' => 'NGN', 'is_active' => true]);
        TenantBillingSubscription::create(['tenant_id' => $tenant->id, 'billing_plan_id' => $plan->id, 'status' => 'active', 'amount' => 1000, 'currency' => 'NGN', 'current_period_starts_at' => now()->subMonth(), 'current_period_ends_at' => now()->addDays(2)]);

        Artisan::call('hotspot:notify-billing-expiring');
        Artisan::call('hotspot:notify-billing-expiring');

        $this->assertSame(1, $admin->notifications()->count());
        $this->assertSame(NotificationEvents::BILLING_EXPIRING, $admin->notifications()->first()->data['event']);
    }
}
