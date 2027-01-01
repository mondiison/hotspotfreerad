<?php

namespace Tests\Feature\Api\Customer;

use App\Mail\CustomerOtpMail;
use App\Models\CustomerAccount;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\Mailer\Exception\TransportException;
use Tests\TestCase;

/**
 * Part B backend foundation: the customer mobile app's own phone+PIN auth,
 * verified by a one-time code emailed at registration (not SMS -- see
 * CustomerAuthService's own docblock for why). Deliberately on a separate
 * route prefix/middleware from the operator app's routes/api.php -- see
 * the cross-guard tests at the bottom for the construction-level guarantee
 * that one token type can never be mistaken for the other.
 */
class CustomerAuthTest extends TestCase
{
    use RefreshDatabase;

    public function test_register_sends_an_otp_email(): void
    {
        Mail::fake();

        $this->postJson('/api/customer/register', [
            'phone' => '+2348012345678',
            'name' => 'Jane Doe',
            'email' => 'jane@example.com',
        ])->assertOk();

        $this->assertDatabaseHas('customer_accounts', ['phone' => '+2348012345678', 'name' => 'Jane Doe']);
        Mail::assertSent(CustomerOtpMail::class);
    }

    /**
     * Confirmed live 2026-12-12: a bad SMTP credential makes
     * Mail::to(...)->send(...) throw a genuine
     * Symfony\Component\Mailer\Exception\TransportException, uncaught --
     * CustomerAuthService::issueOtp() now catches it and rethrows as a
     * ValidationException, the same error shape every other failure in
     * that class already uses, instead of crashing the public register
     * endpoint with a raw 500. `Mail::shouldReceive()` (not Mail::fake(),
     * which only ever prevents sending, never simulates a failure) is
     * what actually reaches CustomerAuthService's own direct
     * Mail::to()->send() call -- `andReturnSelf()` on `to()` keeps both
     * stubbed methods on the one mock object `to()->send()` chains onto.
     */
    public function test_register_returns_a_friendly_error_when_mail_transport_fails(): void
    {
        Mail::shouldReceive('to')->andReturnSelf();
        Mail::shouldReceive('send')->andThrow(
            new TransportException('535 5.7.8 Authentication failed.')
        );

        $this->postJson('/api/customer/register', [
            'phone' => '+2348012345678',
            'name' => 'Jane Doe',
            'email' => 'jane@example.com',
        ])->assertStatus(422)->assertJsonValidationErrors('email');
    }

    public function test_register_rejects_an_invalid_phone_number(): void
    {
        Mail::fake();

        $this->postJson('/api/customer/register', [
            'phone' => '12345',
            'email' => 'jane@example.com',
        ])->assertStatus(422);

        Mail::assertNothingSent();
    }

    public function test_register_rejects_an_already_verified_phone_number(): void
    {
        Mail::fake();
        $this->verifiedAccount('+2348012345678', '1234');

        $this->postJson('/api/customer/register', [
            'phone' => '+2348012345678',
            'email' => 'jane@example.com',
        ])->assertStatus(422);
    }

    public function test_complete_registration_with_correct_otp_activates_account_and_returns_token(): void
    {
        Mail::fake();
        $this->postJson('/api/customer/register', [
            'phone' => '+2348012345678',
            'email' => 'jane@example.com',
        ])->assertOk();

        $account = CustomerAccount::where('phone', '+2348012345678')->first();
        $otp = $this->capturedOtp($account);

        $response = $this->postJson('/api/customer/complete-registration', [
            'phone' => '+2348012345678',
            'otp' => $otp,
            'pin' => '1234',
            'pin_confirmation' => '1234',
            'device_name' => 'Test Phone',
        ]);

        $response->assertOk()->assertJsonStructure(['token', 'account' => ['id', 'phone']]);

        $account->refresh();
        $this->assertNotNull($account->email_verified_at);
        $this->assertNotNull($account->pin_hash);
        $this->assertNull($account->otp_hash);
        $this->assertDatabaseHas('personal_access_tokens', ['tokenable_id' => $account->id]);
    }

    public function test_complete_registration_rejects_wrong_otp(): void
    {
        Mail::fake();
        $this->postJson('/api/customer/register', ['phone' => '+2348012345678', 'email' => 'jane@example.com']);

        $this->postJson('/api/customer/complete-registration', [
            'phone' => '+2348012345678',
            'otp' => '000000',
            'pin' => '1234',
            'pin_confirmation' => '1234',
        ])->assertStatus(422);
    }

    public function test_complete_registration_rejects_an_expired_otp(): void
    {
        Mail::fake();
        $this->postJson('/api/customer/register', ['phone' => '+2348012345678', 'email' => 'jane@example.com']);

        $account = CustomerAccount::where('phone', '+2348012345678')->first();
        $otp = $this->capturedOtp($account);
        $account->forceFill(['otp_expires_at' => now()->subMinute()])->save();

        $this->postJson('/api/customer/complete-registration', [
            'phone' => '+2348012345678',
            'otp' => $otp,
            'pin' => '1234',
            'pin_confirmation' => '1234',
        ])->assertStatus(422);
    }

    public function test_resend_otp_issues_a_new_code(): void
    {
        Mail::fake();
        $this->postJson('/api/customer/register', ['phone' => '+2348012345678', 'email' => 'jane@example.com']);
        $account = CustomerAccount::where('phone', '+2348012345678')->first();
        $firstOtpHash = $account->otp_hash;

        $this->postJson('/api/customer/resend-otp', ['phone' => '+2348012345678'])->assertOk();

        $account->refresh();
        $this->assertNotSame($firstOtpHash, $account->otp_hash);
        Mail::assertSent(CustomerOtpMail::class, 2);
    }

    public function test_login_succeeds_with_the_correct_phone_and_pin(): void
    {
        $this->verifiedAccount('+2348012345678', '1234');

        $response = $this->postJson('/api/customer/login', [
            'phone' => '+2348012345678',
            'pin' => '1234',
            'device_name' => 'Test Phone',
        ]);

        $response->assertOk()->assertJsonStructure(['token', 'account']);
    }

    public function test_login_rejects_the_wrong_pin(): void
    {
        $this->verifiedAccount('+2348012345678', '1234');

        $this->postJson('/api/customer/login', [
            'phone' => '+2348012345678',
            'pin' => '9999',
            'device_name' => 'Test Phone',
        ])->assertStatus(422);
    }

    public function test_login_rejects_an_account_that_never_completed_registration(): void
    {
        Mail::fake();
        $this->postJson('/api/customer/register', ['phone' => '+2348012345678', 'email' => 'jane@example.com']);

        $this->postJson('/api/customer/login', [
            'phone' => '+2348012345678',
            'pin' => '1234',
            'device_name' => 'Test Phone',
        ])->assertStatus(422);
    }

    public function test_logout_deletes_the_current_token(): void
    {
        $account = $this->verifiedAccount('+2348012345678', '1234');
        $token = $account->createToken('Test Phone', ['customer'])->plainTextToken;

        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson('/api/customer/logout')
            ->assertOk();

        $this->assertDatabaseCount('personal_access_tokens', 0);
    }

    public function test_me_returns_the_authenticated_account(): void
    {
        $account = $this->verifiedAccount('+2348012345678', '1234', name: 'Jane Doe');
        $token = $account->createToken('Test Phone', ['customer'])->plainTextToken;

        $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson('/api/customer/me')
            ->assertOk()
            ->assertJsonPath('account.name', 'Jane Doe');
    }

    public function test_an_operator_token_cannot_reach_customer_routes(): void
    {
        $tenant = Tenant::create(['company_name' => 'Demo Tenant', 'owner_email' => fake()->unique()->safeEmail()]);
        $user = User::factory()->create(['tenant_id' => $tenant->id, 'role' => 'tenant_admin', 'is_active' => true]);
        $token = $user->createToken('Test Device')->plainTextToken;

        $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson('/api/customer/me')
            ->assertForbidden();
    }

    public function test_a_customer_token_cannot_reach_operator_routes(): void
    {
        $account = $this->verifiedAccount('+2348012345678', '1234');
        $token = $account->createToken('Test Phone', ['customer'])->plainTextToken;

        $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson('/api/me')
            ->assertForbidden();
    }

    private function verifiedAccount(string $phone, string $pin, ?string $name = null): CustomerAccount
    {
        $account = new CustomerAccount(['phone' => $phone, 'name' => $name, 'email' => 'jane@example.com']);
        $account->forceFill(['email_verified_at' => now(), 'pin_hash' => Hash::make($pin)])->save();

        return $account;
    }

    /**
     * Mail::fake() never actually renders/sends the mailable, so the real
     * code is captured by intercepting the Mailable instance itself via
     * Mail::assertSent()'s closure form -- the same approach any test
     * exercising an OTP-style flow has to use once Mail::fake() is active.
     */
    private function capturedOtp(CustomerAccount $account): string
    {
        $code = null;

        Mail::assertSent(CustomerOtpMail::class, function (CustomerOtpMail $mail) use (&$code): bool {
            $code = $mail->code;

            return true;
        });

        $this->assertNotNull($code);

        return (string) $code;
    }
}
