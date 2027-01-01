<?php

namespace App\Services;

use App\Mail\CustomerOtpMail;
use App\Models\CustomerAccount;
use App\Support\PhoneNumbers;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;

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
        $normalizedPhone = (PhoneNumbers::normalize($phone) ?? $phone);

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
        $account = CustomerAccount::where('phone', (PhoneNumbers::normalize($phone) ?? $phone))->first();

        if (! $account || $account->isVerified()) {
            throw ValidationException::withMessages([
                'phone' => 'No pending registration found for this phone number.',
            ]);
        }

        $this->issueOtp($account);

        return $account;
    }

    /**
     * Verifying the account and issuing its first login token are one
     * atomic unit, not two separate steps the controller used to chain --
     * confirmed live: a failure creating the token (e.g. a genuinely
     * missing personal_access_tokens table) used to still leave the
     * account committed as verified-with-a-PIN-set, with no token ever
     * returned -- stuck in limbo, since a retry then correctly said "no
     * pending registration" (it wasn't pending anymore) with no way back
     * in except realizing the PIN had actually already been saved and
     * using the ordinary login screen instead. Wrapping both in one
     * transaction means any failure in either half now rolls the whole
     * thing back, leaving the account genuinely still pending and the
     * same OTP retryable, rather than silently advancing to a half-done
     * state the API response never even confirmed.
     *
     * @return array{account: CustomerAccount, token: string}
     */
    public function completeRegistration(string $phone, string $otp, string $pin, string $deviceName): array
    {
        return DB::transaction(function () use ($phone, $otp, $pin, $deviceName): array {
            $account = CustomerAccount::where('phone', (PhoneNumbers::normalize($phone) ?? $phone))->first();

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

            $token = $account->createToken($deviceName, ['customer']);

            return ['account' => $account, 'token' => $token->plainTextToken];
        });
    }

    public function attemptLogin(string $phone, string $pin): CustomerAccount
    {
        $account = CustomerAccount::where('phone', (PhoneNumbers::normalize($phone) ?? $phone))->first();

        if (! $account || ! $account->isVerified() || ! Hash::check($pin, $account->pin_hash)) {
            throw ValidationException::withMessages([
                'phone' => 'The provided credentials do not match an active account.',
            ]);
        }

        return $account;
    }

    /**
     * Confirmed live 2026-12-12: a bad SMTP credential makes Mail::send()
     * throw a genuine Symfony TransportException here, uncaught -- this
     * crashed a customer's own registration/resend-OTP request on this
     * app's public API with a raw 500 instead of the clean ValidationException
     * every other failure in this class already throws.
     */
    private function issueOtp(CustomerAccount $account): void
    {
        $code = (string) random_int(100000, 999999);

        $account->forceFill([
            'otp_hash' => Hash::make($code),
            'otp_expires_at' => now()->addMinutes(self::OTP_TTL_MINUTES),
        ])->save();

        try {
            Mail::to($account->email)->send(new CustomerOtpMail($code));
        } catch (TransportExceptionInterface $exception) {
            Log::error('Customer OTP email could not be sent (mail transport failure).', [
                'customer_account_id' => $account->id,
                'email' => $account->email,
                'exception' => $exception->getMessage(),
            ]);

            throw ValidationException::withMessages([
                'email' => 'Could not send the verification code right now -- please try again shortly.',
            ]);
        }
    }
}
