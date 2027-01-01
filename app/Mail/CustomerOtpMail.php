<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;

/**
 * The customer mobile app's registration/PIN-reset verification step --
 * deliberately email, not SMS: this app already has working mail
 * configured in production, so this needed zero new provider signup,
 * unlike an SMS gateway (Termii/Africa's Talking) or WhatsApp OTP (needs
 * Meta Business verification either way). Phone stays the real login
 * identifier; email only ever proves the registrant controls something
 * real at this one moment.
 *
 * Deliberately NOT ShouldQueue -- this carries a 10-minute-expiry code in
 * the middle of an interactive signup flow, so it needs to arrive
 * promptly and predictably rather than wait on however backed-up the
 * queue worker happens to be, unlike a non-urgent reminder email.
 */
class CustomerOtpMail extends Mailable
{
    public function __construct(public readonly string $code) {}

    public function build(): self
    {
        return $this
            ->subject(__('Your verification code'))
            ->view('mail.customer-otp');
    }
}
