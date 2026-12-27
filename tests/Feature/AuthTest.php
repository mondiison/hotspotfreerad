<?php

namespace Tests\Feature;

use App\Livewire\Admin\PasskeysCard;
use App\Mail\HotspotTestMail;
use App\Models\Tenant;
use App\Models\User;
use App\Services\TwoFactorService;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Contracts\Mail\Factory;
use Illuminate\Contracts\Mail\Mailer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Laravel\Passkeys\Contracts\PasskeyUser;
use Laravel\Passkeys\Events\PasskeyRegistered;
use Laravel\Passkeys\Events\PasskeyVerified;
use Livewire\Livewire;
use Symfony\Component\Mailer\Exception\TransportException;
use Tests\TestCase;

class AuthTest extends TestCase
{
    use RefreshDatabase;

    public function test_active_user_can_login(): void
    {
        $user = User::factory()->create([
            'email' => 'admin@example.com',
            'password' => 'secret-password',
            'role' => 'super_admin',
            'is_active' => true,
        ]);

        $this->post('/login', [
            'email' => $user->email,
            'password' => 'secret-password',
        ])
            ->assertRedirect(route('redirect-after-login'));

        $this->assertAuthenticatedAs($user);

        $this->get(route('redirect-after-login'))
            ->assertRedirect(route('admin.dashboard'));

        $this->assertDatabaseHas('security_activities', [
            'user_id' => $user->id,
            'action' => 'login',
            'label' => 'Signed in successfully.',
        ]);
    }

    /**
     * Security audit (2026-12-12): "unlimited password guessing against
     * admin accounts" -- confirmed there was zero rate limiting on this
     * route before AppServiceProvider::registerRateLimiters()'s
     * email+IP-keyed `login` limiter was added. A sixth wrong-password
     * attempt in the same minute, for the same email, is now rejected
     * with a 429 before the credentials are even checked.
     */
    public function test_login_is_rate_limited_after_five_failed_attempts(): void
    {
        $user = User::factory()->create([
            'email' => 'admin@example.com',
            'password' => 'secret-password',
            'role' => 'super_admin',
            'is_active' => true,
        ]);

        for ($i = 0; $i < 5; $i++) {
            $this->post('/login', [
                'email' => $user->email,
                'password' => 'wrong-password',
            ])->assertSessionHasErrors('email');
        }

        $this->post('/login', [
            'email' => $user->email,
            'password' => 'secret-password',
        ])->assertStatus(429);

        $this->assertGuest();
    }

    public function test_user_with_two_factor_must_complete_challenge_before_admin_redirect(): void
    {
        $twoFactor = app(TwoFactorService::class);
        $secret = $twoFactor->generateSecret();
        $user = User::factory()->create([
            'password' => 'current-password',
            'role' => 'super_admin',
            'is_active' => true,
            'two_factor_secret' => $secret,
            'two_factor_recovery_codes' => $twoFactor->hashRecoveryCodes(['ABCDE-12345']),
            'two_factor_confirmed_at' => now(),
        ]);

        $this->post(route('login.store'), [
            'email' => $user->email,
            'password' => 'current-password',
        ])
            ->assertRedirect(route('two-factor.login'));

        $this->assertGuest();
        $this->assertDatabaseHas('security_activities', [
            'user_id' => $user->id,
            'action' => 'two_factor_challenge_started',
        ]);

        $this->post(route('two-factor.login'), [
            'code' => $twoFactor->currentCode($secret),
        ])
            ->assertRedirect(route('redirect-after-login'));

        $this->assertAuthenticatedAs($user);
        $this->assertDatabaseHas('security_activities', [
            'user_id' => $user->id,
            'action' => 'two_factor_login',
            'label' => 'Signed in with two-factor authentication.',
        ]);
    }

    public function test_two_factor_recovery_code_can_only_be_used_once(): void
    {
        $twoFactor = app(TwoFactorService::class);
        $secret = $twoFactor->generateSecret();
        $user = User::factory()->create([
            'password' => 'current-password',
            'role' => 'super_admin',
            'is_active' => true,
            'two_factor_secret' => $secret,
            'two_factor_recovery_codes' => $twoFactor->hashRecoveryCodes(['ABCDE-12345']),
            'two_factor_confirmed_at' => now(),
        ]);

        $this->post(route('login.store'), [
            'email' => $user->email,
            'password' => 'current-password',
        ]);

        $this->post(route('two-factor.login'), [
            'recovery_code' => 'ABCDE-12345',
        ])
            ->assertRedirect(route('redirect-after-login'));

        $this->assertAuthenticatedAs($user);
        $this->assertCount(0, $user->fresh()->two_factor_recovery_codes);
        $this->assertDatabaseHas('security_activities', [
            'user_id' => $user->id,
            'action' => 'two_factor_login',
            'label' => 'Signed in with a recovery code.',
        ]);

        $this->post(route('logout'));

        $this->post(route('login.store'), [
            'email' => $user->email,
            'password' => 'current-password',
        ]);

        $this->post(route('two-factor.login'), [
            'recovery_code' => 'ABCDE-12345',
        ])
            ->assertSessionHasErrors('code');
    }

    public function test_tenant_admin_uses_shared_login_and_redirects_to_admin_dashboard(): void
    {
        $tenant = Tenant::create([
            'company_name' => 'Mondi Internet',
            'owner_email' => 'owner@example.com',
        ]);
        $user = User::factory()->create([
            'tenant_id' => $tenant->id,
            'email' => 'tenant@example.com',
            'password' => 'secret-password',
            'role' => 'tenant_admin',
            'is_active' => true,
        ]);

        $this->post('/login', [
            'email' => $user->email,
            'password' => 'secret-password',
        ])
            ->assertRedirect(route('redirect-after-login'));

        $this->assertAuthenticatedAs($user);

        $this->get(route('redirect-after-login'))
            ->assertRedirect(route('admin.dashboard'));
    }

    public function test_tenant_admin_must_enable_two_factor_when_tenant_policy_requires_it(): void
    {
        $tenant = Tenant::create([
            'company_name' => 'Secure Tenant',
            'owner_email' => 'owner@example.com',
            'require_two_factor' => true,
        ]);
        $user = User::factory()->create([
            'tenant_id' => $tenant->id,
            'email' => 'tenant@example.com',
            'password' => 'secret-password',
            'role' => 'tenant_admin',
            'is_active' => true,
            'must_change_password' => false,
        ]);

        $this->post('/login', [
            'email' => $user->email,
            'password' => 'secret-password',
        ])
            ->assertRedirect(route('redirect-after-login'));

        $this->actingAs($user)
            ->get(route('admin.dashboard'))
            ->assertRedirect(route('admin.profile.edit'))
            ->assertSessionHas('status', 'Your tenant requires two-factor authentication. Enable 2FA before continuing.');

        $this->actingAs($user)
            ->get(route('admin.profile.edit'))
            ->assertOk()
            ->assertSee('Two-Factor Authentication');
    }

    public function test_tenant_admin_with_required_two_factor_can_access_dashboard_after_enabling_it(): void
    {
        $twoFactor = app(TwoFactorService::class);
        $secret = $twoFactor->generateSecret();
        $tenant = Tenant::create([
            'company_name' => 'Secure Tenant',
            'owner_email' => 'owner@example.com',
            'require_two_factor' => true,
        ]);
        $user = User::factory()->create([
            'tenant_id' => $tenant->id,
            'email' => 'tenant@example.com',
            'password' => 'secret-password',
            'role' => 'tenant_admin',
            'is_active' => true,
            'must_change_password' => false,
            'two_factor_secret' => $secret,
            'two_factor_recovery_codes' => $twoFactor->hashRecoveryCodes(['ABCDE-12345']),
            'two_factor_confirmed_at' => now(),
        ]);

        $this->actingAs($user)
            ->get(route('admin.dashboard'))
            ->assertOk();
    }

    public function test_tenant_admin_login_ignores_intended_admin_url_and_redirects_to_admin_dashboard(): void
    {
        $tenant = Tenant::create([
            'company_name' => 'Mondi Internet',
            'owner_email' => 'owner@example.com',
        ]);
        $user = User::factory()->create([
            'tenant_id' => $tenant->id,
            'email' => 'tenant@example.com',
            'password' => 'secret-password',
            'role' => 'tenant_admin',
            'is_active' => true,
        ]);

        $this->get(route('admin.payment-settings.index'))
            ->assertRedirect(route('login'));

        $this->post('/login', [
            'email' => $user->email,
            'password' => 'secret-password',
        ])
            ->assertRedirect(route('redirect-after-login'));

        $this->get(route('redirect-after-login'))
            ->assertRedirect(route('admin.dashboard'));
    }

    public function test_tenant_admin_with_temporary_password_must_change_password_before_workspace(): void
    {
        $tenant = Tenant::create([
            'company_name' => 'Mondi Internet',
            'owner_email' => 'owner@example.com',
        ]);
        $user = User::factory()->create([
            'tenant_id' => $tenant->id,
            'email' => 'tenant@example.com',
            'password' => 'temporary-password',
            'role' => 'tenant_admin',
            'is_active' => true,
            'must_change_password' => true,
        ]);

        $this->post('/login', [
            'email' => $user->email,
            'password' => 'temporary-password',
        ])
            ->assertRedirect(route('redirect-after-login'));

        $this->get(route('redirect-after-login'))
            ->assertRedirect(route('password.force-change'));

        $this->actingAs($user)
            ->get(route('admin.dashboard'))
            ->assertRedirect(route('password.force-change'));
    }

    public function test_tenant_admin_can_change_temporary_password_and_continue(): void
    {
        $tenant = Tenant::create([
            'company_name' => 'Mondi Internet',
            'owner_email' => 'owner@example.com',
        ]);
        $user = User::factory()->create([
            'tenant_id' => $tenant->id,
            'email' => 'tenant@example.com',
            'password' => 'temporary-password',
            'role' => 'tenant_admin',
            'is_active' => true,
            'must_change_password' => true,
        ]);

        $this->actingAs($user)
            ->put(route('password.force-update'), [
                'current_password' => 'temporary-password',
                'password' => 'private-password',
                'password_confirmation' => 'private-password',
            ])
            ->assertRedirect(route('admin.dashboard'));

        $this->assertFalse($user->fresh()->must_change_password);
        $this->assertTrue(Hash::check('private-password', $user->fresh()->password));
    }

    public function test_inactive_user_cannot_login(): void
    {
        User::factory()->create([
            'email' => 'inactive@example.com',
            'password' => 'secret-password',
            'is_active' => false,
        ]);

        $this->post('/login', [
            'email' => 'inactive@example.com',
            'password' => 'secret-password',
        ])
            ->assertSessionHasErrors('email');

        $this->assertGuest();
    }

    public function test_login_page_links_to_forgot_password(): void
    {
        $this->get('/login')
            ->assertOk()
            ->assertSee('Forgot password?')
            ->assertSee(route('password.request'), false)
            ->assertSee('Sign in with a passkey')
            ->assertSee('autocomplete="email webauthn"', false);
    }

    public function test_user_model_supports_passkeys(): void
    {
        $user = User::factory()->create([
            'role' => 'super_admin',
            'is_active' => true,
        ]);

        $this->assertInstanceOf(PasskeyUser::class, $user);

        $user->passkeys()->create([
            'name' => 'Office laptop',
            'credential_id' => 'credential-one',
            'credential' => ['aaguid' => '00000000-0000-0000-0000-000000000000'],
        ]);

        $this->assertTrue($user->hasPasskeysEnabled());
        $this->assertDatabaseHas('passkeys', [
            'user_id' => $user->id,
            'name' => 'Office laptop',
        ]);
    }

    public function test_admin_can_view_passkey_management_page(): void
    {
        $user = User::factory()->create([
            'role' => 'super_admin',
            'is_active' => true,
        ]);

        $user->passkeys()->create([
            'name' => 'Office laptop',
            'credential_id' => 'credential-two',
            'credential' => ['aaguid' => '00000000-0000-0000-0000-000000000000'],
        ]);

        $this->actingAs($user)
            ->get(route('admin.passkeys.index'))
            ->assertOk()
            ->assertSee('Add a trusted device')
            ->assertSee('Office laptop')
            ->assertSee('Passkeys need a secure')
            ->assertDontSee('localhost');
    }

    public function test_passkey_registration_is_logged_to_security_activity(): void
    {
        $user = User::factory()->create([
            'role' => 'super_admin',
            'is_active' => true,
        ]);

        $passkey = $user->passkeys()->create([
            'name' => 'Office laptop',
            'credential_id' => 'credential-three',
            'credential' => ['aaguid' => '00000000-0000-0000-0000-000000000000'],
        ]);

        $this->actingAs($user);

        PasskeyRegistered::dispatch($user, $passkey);

        $this->assertDatabaseHas('security_activities', [
            'user_id' => $user->id,
            'action' => 'passkey_registered',
            'label' => 'Passkey registered: Office laptop.',
        ]);
    }

    public function test_passkey_verification_is_logged_with_device_context(): void
    {
        $user = User::factory()->create([
            'role' => 'super_admin',
            'is_active' => true,
        ]);

        $passkey = $user->passkeys()->create([
            'name' => 'Office laptop',
            'credential_id' => 'credential-five',
            'credential' => ['aaguid' => '00000000-0000-0000-0000-000000000000'],
        ]);

        $this->actingAs($user);

        PasskeyVerified::dispatch($user, $passkey);

        $this->assertDatabaseHas('security_activities', [
            'user_id' => $user->id,
            'action' => 'passkey_login',
            'label' => 'Signed in with passkey: Office laptop.',
        ]);
    }

    public function test_passkey_removal_is_logged_to_security_activity(): void
    {
        $user = User::factory()->create([
            'role' => 'super_admin',
            'is_active' => true,
        ]);

        $passkey = $user->passkeys()->create([
            'name' => 'Office laptop',
            'credential_id' => 'credential-four',
            'credential' => ['aaguid' => '00000000-0000-0000-0000-000000000000'],
        ]);

        Livewire::actingAs($user)
            ->test(PasskeysCard::class)
            ->call('deletePasskey', $passkey->id)
            ->assertDispatched('notify');

        $this->assertDatabaseMissing('passkeys', [
            'id' => $passkey->id,
        ]);
        $this->assertDatabaseHas('security_activities', [
            'user_id' => $user->id,
            'action' => 'passkey_deleted',
            'label' => 'Passkey removed: Office laptop.',
        ]);
    }

    public function test_tenant_admin_cannot_login_when_tenant_is_inactive(): void
    {
        $tenant = Tenant::create([
            'company_name' => 'Mondi Internet',
            'owner_email' => 'owner@example.com',
            'is_active' => false,
        ]);
        $user = User::factory()->create([
            'tenant_id' => $tenant->id,
            'email' => 'admin@example.com',
            'password' => 'secret-password',
            'role' => 'tenant_admin',
            'is_active' => true,
        ]);

        $this->post('/login', [
            'email' => $user->email,
            'password' => 'secret-password',
        ])
            ->assertSessionHasErrors('email');

        $this->assertGuest();
    }

    public function test_forgot_password_sends_reset_notification(): void
    {
        Notification::fake();

        $user = User::factory()->create([
            'email' => 'admin@example.com',
            'role' => 'super_admin',
            'is_active' => true,
        ]);

        $this->post(route('password.email'), [
            'email' => $user->email,
        ])
            ->assertSessionHas('status');

        Notification::assertSentTo($user, ResetPassword::class);
    }

    /**
     * Confirmed live 2026-12-12: a bad SMTP credential makes
     * Password::sendResetLink() throw a genuine
     * Symfony\Component\Mailer\Exception\TransportException (an
     * authentication failure here, but any transport-layer failure throws
     * the same way), uncaught -- this crashed the whole request with a
     * raw 500 on this public, unauthenticated page. Mocking
     * Illuminate\Contracts\Mail\Factory is what actually reaches that
     * failure: MailChannel::send() (what Illuminate\Auth\Notifications\
     * ResetPassword ultimately dispatches through) calls
     * $this->mailer->mailer($name)->send(...), so the thrown exception
     * has to come from the Mailer this factory's own mailer() call
     * returns, not from Mail::fake() (which only ever prevents sending,
     * never simulates a failure).
     */
    public function test_forgot_password_shows_a_friendly_error_when_mail_transport_fails(): void
    {
        $user = User::factory()->create([
            'email' => 'admin@example.com',
            'role' => 'super_admin',
            'is_active' => true,
        ]);

        $this->mock(Factory::class, function ($mock) {
            $mailer = \Mockery::mock(Mailer::class);
            $mailer->shouldReceive('send')->andThrow(
                new TransportException('535 5.7.8 Authentication failed.')
            );
            $mock->shouldReceive('mailer')->andReturn($mailer);
        });

        $this->post(route('password.email'), [
            'email' => $user->email,
        ])
            ->assertSessionHasErrors('email')
            ->assertStatus(302);
    }

    public function test_user_can_reset_password(): void
    {
        $user = User::factory()->create([
            'email' => 'admin@example.com',
            'password' => 'old-password',
            'role' => 'super_admin',
            'is_active' => true,
            'must_change_password' => true,
        ]);
        $token = Password::createToken($user);

        $this->post(route('password.update'), [
            'token' => $token,
            'email' => $user->email,
            'password' => 'new-password',
            'password_confirmation' => 'new-password',
        ])
            ->assertRedirect(route('login'));

        $this->assertTrue(Hash::check('new-password', $user->fresh()->password));
        $this->assertFalse($user->fresh()->must_change_password);
    }

    public function test_default_super_admin_command_creates_mondiison_account(): void
    {
        $this->artisan('hotspot:seed-super-admin just-password')
            ->assertSuccessful();

        $this->assertDatabaseHas('users', [
            'email' => 'mondiison@yahoo.com',
            'role' => 'super_admin',
            'tenant_id' => null,
            'is_active' => true,
        ]);

        $this->assertTrue(Hash::check('just-password', User::where('email', 'mondiison@yahoo.com')->first()->password));
    }

    public function test_tenant_admin_command_creates_login_for_existing_tenant(): void
    {
        $tenant = Tenant::create([
            'company_name' => 'Mondi Internet',
            'owner_email' => 'mondiison@gmail.com',
        ]);

        $this->artisan('hotspot:create-tenant-admin mondiison@gmail.com tenant-password --name="Mondi Admin"')
            ->assertSuccessful();

        $user = User::where('email', 'mondiison@gmail.com')->first();

        $this->assertSame('Mondi Admin', $user->name);
        $this->assertSame('tenant_admin', $user->role);
        $this->assertSame($tenant->id, $user->tenant_id);
        $this->assertTrue(Hash::check('tenant-password', $user->password));
    }

    public function test_mail_test_command_hands_message_to_mailer(): void
    {
        Mail::fake();

        $this->artisan('hotspot:test-mail mondiison@yahoo.com')
            ->assertSuccessful();

        Mail::assertSent(HotspotTestMail::class);
    }
}
