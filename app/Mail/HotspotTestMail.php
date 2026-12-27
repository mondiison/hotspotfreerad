<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;

class HotspotTestMail extends Mailable
{
    public function build(): self
    {
        return $this
            ->subject(config('app.name').' mail test')
            ->view('mail.test-html')
            ->text('mail.test');
    }
}
