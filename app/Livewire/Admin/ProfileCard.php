<?php

namespace App\Livewire\Admin;

use App\Models\User;
use App\Services\ProfileService;
use App\Services\SecurityActivityService;
use App\Services\SessionSecurityService;
use App\Services\TwoFactorService;
use App\Support\Locales;
use Livewire\Component;
use Livewire\WithFileUploads;

class ProfileCard extends Component
{
    use WithFileUploads;

    public User $user;

    public string $name = '';

    public $avatar = null;

    public bool $remove_avatar = false;

    public string $current_password = '';

    public string $password = '';

    public string $password_confirmation = '';

    public ?string $savedMessage = null;

    public string $two_factor_code = '';

    public string $two_factor_disable_password = '';

    public string $logout_other_sessions_password = '';

    public ?string $twoFactorSetupSecret = null;

    public ?string $twoFactorProvisioningUri = null;

    public ?string $twoFactorQrCodeSvg = null;

    public array $plainRecoveryCodes = [];

    public function mount(): void
    {
        $this->user = auth()->user()->load('tenant');
        $this->name = $this->user->name;
    }

    public function save(ProfileService $profiles, SecurityActivityService $activity): void
    {
        $data = $this->validate($profiles->rules());
        $passwordChanged = filled($data['password'] ?? null);

        $this->user = $profiles->update($this->user, $data)->load('tenant');

        $this->reset([
            'current_password',
            'password',
            'password_confirmation',
            'avatar',
            'remove_avatar',
        ]);

        $this->savedMessage = __('Profile updated.');
        session()->flash('status', __('Profile updated.'));
        $activity->log(
            $this->user,
            $passwordChanged ? 'password_updated' : 'profile_updated',
            $passwordChanged ? 'Password changed from profile.' : 'Profile details updated.'
        );
    }

    /**
     * The user's own language for the web admin (international step 5).
     * Reloads the page so everything, including the menu, switches at once.
     */
    public function setLocale(string $code)
    {
        $code = strtolower($code);
        abort_unless($code === 'auto' || Locales::isSupported($code), 422);
        $this->user->forceFill(['locale' => $code === 'auto' ? null : $code])->save();

        // Reload the page this card is on (admin or Client profile) in the new language.
        return $this->redirect(request()->header('Referer') ?: route('admin.profile.edit'));
    }

    public function toggleEmailNotifications(): void
    {
        $this->user->forceFill([
            'notify_by_email' => ! $this->user->notify_by_email,
        ])->save();

        $this->user->refresh();
        $this->savedMessage = $this->user->notify_by_email
            ? 'Email notifications turned on.'
            : 'Email notifications turned off. You will still see alerts in the notification bell.';
    }

    public function removeAvatar(ProfileService $profiles, SecurityActivityService $activity): void
    {
        $this->remove_avatar = true;

        $this->user = $profiles->update($this->user, [
            'name' => $this->name,
            'remove_avatar' => true,
        ])->load('tenant');

        $this->reset(['avatar', 'remove_avatar']);

        $this->savedMessage = __('Profile photo removed.');
        session()->flash('status', __('Profile photo removed.'));
        $activity->log($this->user, 'profile_updated', 'Profile photo removed.');
    }

    public function startTwoFactorSetup(TwoFactorService $twoFactor, SecurityActivityService $activity): void
    {
        $secret = $twoFactor->generateSecret();

        $this->user->forceFill([
            'two_factor_secret' => $secret,
            'two_factor_recovery_codes' => null,
            'two_factor_confirmed_at' => null,
        ])->save();

        $this->user->refresh();
        $this->twoFactorSetupSecret = $secret;
        $this->twoFactorProvisioningUri = $twoFactor->provisioningUri($this->user, $secret);
        $this->twoFactorQrCodeSvg = $twoFactor->qrCodeSvg($this->twoFactorProvisioningUri);
        $this->two_factor_code = '';
        $this->plainRecoveryCodes = [];
        $this->savedMessage = null;
        $activity->log($this->user, 'two_factor_setup_started', 'Two-factor setup started.');
    }

    public function confirmTwoFactor(TwoFactorService $twoFactor, SecurityActivityService $activity): void
    {
        $this->validate([
            'two_factor_code' => ['required', 'digits:6'],
        ]);

        if (! $this->user->two_factor_secret || ! $twoFactor->verifyCode($this->user->two_factor_secret, $this->two_factor_code)) {
            $this->addError('two_factor_code', __('The authentication code is invalid.'));

            return;
        }

        $codes = $twoFactor->recoveryCodes();

        $this->user->forceFill([
            'two_factor_recovery_codes' => $twoFactor->hashRecoveryCodes($codes),
            'two_factor_confirmed_at' => now(),
        ])->save();

        $this->user->refresh();
        $this->two_factor_code = '';
        $this->twoFactorSetupSecret = null;
        $this->twoFactorProvisioningUri = null;
        $this->twoFactorQrCodeSvg = null;
        $this->plainRecoveryCodes = $codes;
        $this->savedMessage = __('Two-factor authentication is enabled.');
        session()->flash('status', __('Two-factor authentication is enabled.'));
        $activity->log($this->user, 'two_factor_enabled', 'Two-factor authentication enabled.');
    }

    public function regenerateRecoveryCodes(TwoFactorService $twoFactor, SecurityActivityService $activity): void
    {
        abort_unless($this->user->hasTwoFactorEnabled(), 403);

        $codes = $twoFactor->recoveryCodes();

        $this->user->forceFill([
            'two_factor_recovery_codes' => $twoFactor->hashRecoveryCodes($codes),
        ])->save();

        $this->user->refresh();
        $this->plainRecoveryCodes = $codes;
        $this->savedMessage = __('Recovery codes regenerated.');
        $activity->log($this->user, 'recovery_codes_regenerated', 'Two-factor recovery codes regenerated.');
    }

    public function disableTwoFactor(ProfileService $profiles, SecurityActivityService $activity): void
    {
        $this->validate([
            'two_factor_disable_password' => $profiles->currentPasswordRule(),
        ]);

        $this->user->forceFill([
            'two_factor_secret' => null,
            'two_factor_recovery_codes' => null,
            'two_factor_confirmed_at' => null,
        ])->save();

        $this->user->refresh();
        $this->reset([
            'two_factor_disable_password',
            'two_factor_code',
            'twoFactorSetupSecret',
            'twoFactorProvisioningUri',
            'twoFactorQrCodeSvg',
            'plainRecoveryCodes',
        ]);
        $this->savedMessage = __('Two-factor authentication is disabled.');
        session()->flash('status', __('Two-factor authentication is disabled.'));
        $activity->log($this->user, 'two_factor_disabled', 'Two-factor authentication disabled.');
    }

    /**
     * Security audit (2026-12-12) -- the web-side sibling of
     * Api\DeviceController::destroy(): a lost/stolen phone's mobile bearer
     * token can be revoked straight from the web admin, which matters
     * precisely because the phone itself may not be in hand to use its
     * own "revoke" button. Mirrors that endpoint's own two guards: only
     * this user's own tokens, and never the token this very web request
     * happens to be authenticated with (moot in practice, since this page
     * is reached via the session guard, not a Sanctum token -- but kept
     * for parity and in case that ever changes).
     */
    public function revokeDevice(int $tokenId): void
    {
        $token = $this->user->tokens()->whereKey($tokenId)->first();

        abort_unless($token, 404);

        $deviceName = $token->name;
        $token->delete();

        $this->savedMessage = __('Revoked mobile app access for ":device".', ['device' => $deviceName]);
        session()->flash('status', $this->savedMessage);
        app(SecurityActivityService::class)->log($this->user, 'api_device_revoked', "Revoked mobile app access for device \"{$deviceName}\".", ['device_name' => $deviceName]);
    }

    public function logoutOtherSessions(ProfileService $profiles, SessionSecurityService $sessions, SecurityActivityService $activity): void
    {
        $this->validate([
            'logout_other_sessions_password' => $profiles->currentPasswordRule(),
        ]);

        $count = $sessions->logoutOtherSessions($this->user, session()->getId());

        $this->logout_other_sessions_password = '';
        $this->savedMessage = $count === 1
            ? 'Signed out 1 other session.'
            : 'Signed out '.$count.' other sessions.';
        session()->flash('status', $this->savedMessage);
        $activity->log($this->user, 'other_sessions_logged_out', $this->savedMessage, [
            'session_count' => $count,
        ]);
    }

    public function render(SessionSecurityService $sessions, SecurityActivityService $activity)
    {
        return view('livewire.admin.profile-card', [
            'activeSessions' => $sessions->sessionsFor($this->user, session()->getId()),
            'mobileDevices' => $this->user->tokens()->orderByDesc('last_used_at')->get(),
            'securityActivities' => $activity->recentFor($this->user),
            'sessionDriverSupported' => config('session.driver') === 'database',
            'passkeyCount' => $this->user->passkeys()->count(),
        ]);
    }
}
