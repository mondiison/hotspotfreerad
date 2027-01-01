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
            ->subject(__('Your :app admin access', ['app' => config('app.name')]))
            ->greeting(__('Hello :company admin,', ['company' => $this->tenant->company_name]))
            ->line(__('Your admin account has been created.'))
            ->line(__('Email: :email', ['email' => $notifiable->email]))
            ->line(__('Temporary password: :password', ['password' => $this->temporaryPassword]))
            ->action(__('Sign in'), route('login'))
            ->line(__('You will be asked to change this temporary password the first time you sign in.'));
    }
}
