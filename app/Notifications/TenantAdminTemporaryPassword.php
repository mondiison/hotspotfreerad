<?php

namespace App\Notifications;

use App\Models\Tenant;
use App\Notifications\Concerns\ThrottlesMail;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class TenantAdminTemporaryPassword extends Notification implements ShouldQueue
{
    use Queueable, ThrottlesMail;

    public function __construct(
        private readonly Tenant $tenant,
        private readonly string $temporaryPassword,
    ) {}

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject('Your '.config('app.name').' tenant admin access')
            ->greeting('Hello '.$this->tenant->company_name.' Admin,')
            ->line('Your tenant admin account has been created.')
            ->line('Email: '.$notifiable->email)
            ->line('Temporary password: '.$this->temporaryPassword)
            ->action('Sign in', route('login'))
            ->line('You will be required to change this temporary password before using the workspace.');
    }
}
