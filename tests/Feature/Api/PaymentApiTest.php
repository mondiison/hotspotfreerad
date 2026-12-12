<?php

namespace Tests\Feature\Api;

use App\Models\Customer;
use App\Models\Package;
use App\Models\Payment;
use App\Models\Shop;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Models\User;
use App\Models\Voucher;
use App\Services\RadiusProvisioningService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * "Transactions is missing in the features, with advance filters and
 * search for each transaction we should be able to check if provisioned
 * have access record or not, phone number should be accessible by icon
 * to send recovery code via whatsapp, message copy it" (2026-12-11,
 * direct request) -- mirrors AdminPaymentIndexTest's own fixture shape
 * and assertions for the equivalent web Livewire actions, just over the
 * new operator mobile API instead.
 */
class PaymentApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_tenant_admin_can_list_payments_scoped_to_their_tenant(): void
    {
        [$payment, $tenant] = $this->paymentFixture('Tenant One', 'owner-one@example.com', 'Shop One', 'HSF-ONE', 'successful');
        $this->paymentFixture('Tenant Two', 'owner-two@example.com', 'Shop Two', 'HSF-TWO', 'successful');
        $user = $this->tenantAdmin($tenant);
        $token = $user->createToken('Test Device')->plainTextToken;

        $response = $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson('/api/payments')
            ->assertOk();

        $txRefs = collect($response->json('data'))->pluck('tx_ref')->all();
        $this->assertSame([$payment->tx_ref], $txRefs);
    }

    public function test_payments_list_surfaces_customer_phone_and_access_record_state(): void
    {
        [$provisioned, $tenant] = $this->paymentFixture('Phone Tenant', 'phone@example.com', 'Phone Shop', 'HSF-PHONE', 'successful');
        [$unprovisioned] = $this->paymentFixture('Phone Tenant', 'phone2@example.com', 'Phone Shop Two', 'HSF-PHONE-2', 'successful', createSubscription: false);
        $unprovisioned->update(['shop_id' => $provisioned->shop_id]);
        $user = $this->tenantAdmin($tenant);
        $token = $user->createToken('Test Device')->plainTextToken;

        $response = $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson('/api/payments')
            ->assertOk();

        $byRef = collect($response->json('data'))->keyBy('tx_ref');
        $this->assertSame('08000000000', $byRef['HSF-PHONE']['customer_phone']);
        $this->assertTrue($byRef['HSF-PHONE']['has_access_record']);
        $this->assertFalse($byRef['HSF-PHONE-2']['has_access_record']);
    }

    public function test_tenant_admin_can_reprovision_a_successful_payment_that_was_never_provisioned(): void
    {
        $this->createRadiusTables();
        [$payment, $tenant, , , $customer] = $this->paymentFixture('Reprovision Tenant', 'reprovision@example.com', 'Reprovision Shop', 'HSF-REPROVISION', 'successful', createSubscription: false);
        $user = $this->tenantAdmin($tenant);
        $token = $user->createToken('Test Device')->plainTextToken;

        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson("/api/payments/{$payment->id}/reprovision")
            ->assertOk();

        $payment->refresh();
        $subscription = $payment->subscription;
        $this->assertNotNull($subscription);
        $this->assertSame($customer->mac_address, $subscription->mac_address);
        $this->assertTrue($subscription->expires_at->isFuture());
    }

    public function test_reprovision_is_refused_for_an_already_provisioned_payment(): void
    {
        [$payment, $tenant] = $this->paymentFixture('Already Provisioned Tenant', 'already@example.com', 'Already Shop', 'HSF-ALREADY', 'successful');
        $user = $this->tenantAdmin($tenant);
        $token = $user->createToken('Test Device')->plainTextToken;

        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson("/api/payments/{$payment->id}/reprovision")
            ->assertStatus(422);
    }

    public function test_tenant_admin_can_generate_a_recovery_voucher_for_a_stuck_payment(): void
    {
        $this->createRadiusTables();
        [$payment, $tenant] = $this->paymentFixture('Recovery Tenant', 'recovery@example.com', 'Recovery Shop', 'HSF-RECOVERY', 'successful');
        app(RadiusProvisioningService::class)->grantSubscriptionAccess($payment->subscription);
        $user = $this->tenantAdmin($tenant);
        $token = $user->createToken('Test Device')->plainTextToken;

        $response = $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson("/api/payments/{$payment->id}/recover-access")
            ->assertOk();

        $this->assertNotNull($response->json('voucher_code'));
        $payment->refresh();
        $this->assertNotNull($payment->voucher_id);
        $this->assertSame('unused', Voucher::findOrFail($payment->voucher_id)->status);
    }

    /**
     * "Pending transaction don't have verify button on mobile app"
     * (2026-12-12, direct report) -- mirrors AdminPaymentIndexTest::
     * test_tenant_admin_can_manually_verify_a_pending_online_payment()
     * exactly, just over the mobile API route instead of the web
     * Livewire action.
     */
    public function test_tenant_admin_can_verify_a_pending_online_payment(): void
    {
        $this->createRadiusTables();
        [$payment, $tenant] = $this->paymentFixture('Mobile Verify Tenant', 'mobile-verify@example.com', 'Mobile Verify Shop', 'HSF-MOBILE-VERIFY', 'pending');
        $payment->update(['provider_reference' => 'ord_mobile_verify_123']);
        $payment->shop->update([
            'flutterwave_client_id' => 'tenant-client-id',
            'flutterwave_client_secret' => 'tenant-client-secret',
        ]);
        config([
            'services.flutterwave.auth_url' => 'https://idp.flutterwave.com/realms/flutterwave/protocol/openid-connect/token',
            'services.flutterwave.base_url' => 'https://developersandbox-api.flutterwave.com',
        ]);
        Http::fake([
            'idp.flutterwave.com/*' => Http::response([
                'access_token' => 'FLW_V4_TOKEN',
                'expires_in' => 600,
            ]),
            'developersandbox-api.flutterwave.com/orders/ord_mobile_verify_123' => Http::response([
                'status' => 'success',
                'data' => [
                    'id' => 'ord_mobile_verify_123',
                    'status' => 'succeeded',
                    'reference' => $payment->tx_ref,
                    'amount' => 500,
                    'currency' => 'NGN',
                ],
            ]),
        ]);
        $user = $this->tenantAdmin($tenant);
        $token = $user->createToken('Test Device')->plainTextToken;

        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson("/api/payments/{$payment->id}/verify")
            ->assertOk()
            ->assertJsonPath('message', 'Payment verified and access provisioned.');

        $this->assertDatabaseHas('payments', [
            'id' => $payment->id,
            'status' => 'successful',
        ]);
    }

    public function test_verify_does_nothing_for_a_manual_bank_transfer(): void
    {
        [$payment, $tenant] = $this->paymentFixture('Mobile Manual Guard Tenant', 'mobile-manual-guard@example.com', 'Mobile Manual Guard Shop', 'HSF-MOBILE-MANUAL-GUARD', 'pending');
        $payment->update([
            'provider' => 'manual_bank',
            'provider_reference' => $payment->tx_ref,
        ]);
        $user = $this->tenantAdmin($tenant);
        $token = $user->createToken('Test Device')->plainTextToken;

        Http::fake();

        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson("/api/payments/{$payment->id}/verify")
            ->assertStatus(422);

        Http::assertNothingSent();
        $this->assertDatabaseHas('payments', [
            'id' => $payment->id,
            'status' => 'pending',
        ]);
    }

    public function test_a_tenant_admin_cannot_verify_another_tenants_payment(): void
    {
        [$payment] = $this->paymentFixture('Other Verify Tenant', 'other-mobile-verify@example.com', 'Other Verify Shop', 'HSF-OTHER-MOBILE-VERIFY', 'pending');
        $payment->update(['provider_reference' => 'ord_other_mobile_verify']);
        $actorTenant = Tenant::create([
            'company_name' => 'Verify Actor Tenant',
            'owner_email' => 'mobile-verify-actor@example.com',
        ]);
        $user = $this->tenantAdmin($actorTenant);
        $token = $user->createToken('Test Device')->plainTextToken;

        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson("/api/payments/{$payment->id}/verify")
            ->assertNotFound();

        $this->assertDatabaseHas('payments', [
            'id' => $payment->id,
            'status' => 'pending',
        ]);
    }

    public function test_a_tenant_admin_cannot_reprovision_another_tenants_payment(): void
    {
        [$payment] = $this->paymentFixture('Other Tenant', 'other@example.com', 'Other Shop', 'HSF-OTHER', 'successful', createSubscription: false);
        $actorTenant = Tenant::create(['company_name' => 'Actor Tenant', 'owner_email' => 'actor@example.com']);
        $user = $this->tenantAdmin($actorTenant);
        $token = $user->createToken('Test Device')->plainTextToken;

        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson("/api/payments/{$payment->id}/reprovision")
            ->assertNotFound();
    }

    private function tenantAdmin(Tenant $tenant): User
    {
        return User::factory()->create([
            'tenant_id' => $tenant->id,
            'role' => 'tenant_admin',
            'is_active' => true,
        ]);
    }

    private function paymentFixture(string $tenantName, string $ownerEmail, string $shopName, string $txRef, string $status, bool $createSubscription = true): array
    {
        $tenant = Tenant::create(['company_name' => $tenantName, 'owner_email' => $ownerEmail]);
        $shop = Shop::create(['tenant_id' => $tenant->id, 'name' => $shopName]);
        $package = Package::create([
            'shop_id' => $shop->id,
            'name' => 'One Hour Ultra',
            'price' => 500,
            'currency' => 'NGN',
            'limit_uptime_seconds' => 3600,
            'speed_limit_profile' => '5M/5M',
            'is_active' => true,
        ]);
        $customer = Customer::create([
            'shop_id' => $shop->id,
            'mac_address' => 'AA:BB:CC:DD:EE:'.substr($txRef, -2),
            'email' => strtolower($txRef).'@example.com',
            'phone' => '08000000000',
        ]);

        $payment = Payment::create([
            'shop_id' => $shop->id,
            'package_id' => $package->id,
            'customer_id' => $customer->id,
            'provider' => 'flutterwave',
            'tx_ref' => $txRef,
            'provider_reference' => $status === 'successful' ? 'ord_'.$txRef : null,
            'amount' => 500,
            'gross_amount' => 500,
            'platform_fee_amount' => 0,
            'tenant_net_amount' => 500,
            'commission_rate' => 0,
            'billing_model' => 'subscription',
            'currency' => 'NGN',
            'status' => $status,
            'paid_at' => $status === 'successful' ? now() : null,
            'payload' => ['mac' => $customer->mac_address],
        ]);

        if ($status === 'successful' && $createSubscription) {
            Subscription::create([
                'shop_id' => $shop->id,
                'package_id' => $package->id,
                'payment_id' => $payment->id,
                'mac_address' => $customer->mac_address,
                'starts_at' => now(),
                'expires_at' => now()->addHour(),
            ]);
        }

        return [$payment, $tenant, $shop, $package, $customer];
    }

    private function createRadiusTables(): void
    {
        if (Schema::hasTable('radcheck')) {
            return;
        }

        Schema::create('radcheck', function (Blueprint $table) {
            $table->id();
            $table->string('username');
            $table->string('attribute');
            $table->string('op', 2);
            $table->string('value');
        });

        Schema::create('radreply', function (Blueprint $table) {
            $table->id();
            $table->string('username');
            $table->string('attribute');
            $table->string('op', 2);
            $table->string('value');
        });

        Schema::create('radusergroup', function (Blueprint $table) {
            $table->string('username');
            $table->string('groupname');
            $table->integer('priority')->default(1);
        });

        Schema::create('radgroupreply', function (Blueprint $table) {
            $table->id();
            $table->string('groupname');
            $table->string('attribute');
            $table->string('op', 2);
            $table->string('value');
        });
    }
}
