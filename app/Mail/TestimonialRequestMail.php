<?php

namespace App\Mail;

use App\Models\TestimonialRequest;
use App\Notifications\Concerns\ThrottlesMail;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;

/** The "please tell us how it's going" email with a one-time testimonial link. */
class TestimonialRequestMail extends Mailable implements ShouldQueue
{
    use Queueable, ThrottlesMail;

    public function __construct(public readonly TestimonialRequest $testimonialRequest) {}

    public function build(): self
    {
        return $this
            ->subject(__('Would you share a few words about :app?', ['app' => config('app.name')]))
            ->markdown('mail.testimonial-request', [
                'name' => $this->testimonialRequest->recipient_name,
                'url' => $this->testimonialRequest->url(),
                'expiresAt' => $this->testimonialRequest->expires_at,
            ]);
    }
}
