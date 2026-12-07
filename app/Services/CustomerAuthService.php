<?php

namespace App\Services;

use App\Mail\CustomerOtpMail;
use App\Models\CustomerAccount;
use App\Rules\NigerianPhoneNumber;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;

/**
 * The customer mobile app's own auth flow -- register (phone+name+email,
 * an OTP gets emailed) -> complete-registration (phone+otp+pin, verifies
 * and activates in one step, since splitting "verify" and "set pin" into
 * two separately-callable endpoints would leave an unprotected window
 * where anyone who intercepted the OTP could set a PIN on someone else's
 * pending registration) -> from then on, login is phone+pin only.
 */
class CustomerAuthService
{
    private const OTP_TTL_MINUTES = 10;

    public function register(string $phone, ?string $name, string $email): CustomerAccount
    {
        $normalizedPhone = NigerianPhoneNumber::normalize($phone);

        $account = CustomerAccount::firstOrNew(['phone' => $normalizedPhone]);

        if ($account->exists && $account->isVerified()) {
            throw ValidationException::withMessages([
                'phone' => 'An account already exists for this phone number. Try logging in instead.',
            ]);
        }

        $account->fill(['name' => $name, 'email' => $email]);
        $this->issueOtp($account);

        return $account;
    }

    public function resendOtp(string $phone): CustomerAccount
    {
        $account = CustomerAccount::where('phone', NigerianPhoneNumber::normalize($phone))->first();

        if (! $account || $account->isVerified()) {
            throw ValidationException::withMessages([
                'phone' => 'No pending registration found for this phone number.',
            ]);
        }

        $this->issueOtp($account);

        return $account;
    }

    public function completeRegistration(string $phone, string $otp, string $pin): CustomerAccount
    {
        $account = CustomerAccount::where('phone', NigerianPhoneNumber::normalize($phone))->first();

        if (! $account || $account->isVerified()) {
            throw ValidationException::withMessages(['phone' => 'No pending registration found for this phone number.']);
        }

        if (! $account->otp_hash || ! $account->otp_expires_at || $account->otp_expires_at->isPast() || ! Hash::check($otp, $account->otp_hash)) {
            throw ValidationException::withMessages(['otp' => 'This code is invalid or has expired.']);
        }

        $account->forceFill([
            'email_verified_at' => now(),
            'pin_hash' => Hash::make($pin),
            'otp_hash' => null,
            'otp_expires_at' => null,
        ])->save();

        return $account;
    }

    public function attemptLogin(string $phone, string $pin): CustomerAccount
    {
        $account = CustomerAccount::where('phone', NigerianPhoneNumber::normalize($phone))->first();

        if (! $account || ! $account->isVerified() || ! Hash::check($pin, $account->pin_hash)) {
            throw ValidationException::withMessages([
                'phone' => 'The provided credentials do not match an active account.',
            ]);
        }

        return $account;
    }

    private function issueOtp(CustomerAccount $account): void
    {
        $code = (string) random_int(100000, 999999);

        $account->forceFill([
            'otp_hash' => Hash::make($code),
            'otp_expires_at' => now()->addMinutes(self::OTP_TTL_MINUTES),
        ])->save();

        Mail::to($account->email)->send(new CustomerOtpMail($code));
    }
}
