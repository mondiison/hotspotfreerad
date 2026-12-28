<?php

namespace App\Notifications;

use App\Notifications\Channels\FcmChannel;
use App\Notifications\Concerns\ThrottlesMail;
use App\Services\PlatformEmailSettingsService;
use App\Support\NotificationEvents;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * One notification type for every Phase 4 event (2026-12-18). Stored in
 * the existing notifications table (so the web bell shows it too, via the
 * same label/message/url keys RouterAlertNotification uses) and pushed to
 * phones when push is configured.
 *
 * The title and body are written to be safe on a lock screen: amounts,
 * plan and shop names only -- never voucher codes, phone numbers, emails
 * or transaction references. Details load inside the app after unlock.
 */
class EventNotification extends Notification implements ShouldQueue
{
    use Queueable, ThrottlesMail;

    public function __construct(
        public readonly string $event,
        public readonly string $title,
        public readonly string $body,
        public readonly ?string $url = null,
        public readonly array $context = [],
    ) {}

    /** @return array<int, string> */
    public function via(object $notifiable): array
    {
        if (! NotificationEvents::enabledFor($notifiable, $this->event)) {
            return [];
        }

        $channels = ['database', FcmChannel::class];

        // Subscription reminders are also emailed (2026-12-28), throttled by
        // ThrottlesMail so they never trip the mail provider's limit.
        if ($this->event === NotificationEvents::BILLING_EXPIRING && ($notifiable->notify_by_email ?? true) && filled($notifiable->email ?? null)
            && app(PlatformEmailSettingsService::class)->enabled(PlatformEmailSettingsService::BILLING_REMINDERS)) {
            $channels[] = 'mail';
        }

        return $channels;
    }

    public function toMail(object $notifiable): MailMessage
    {
        $mail = (new MailMessage)->subject($this->title)->line($this->body);

        return $this->url ? $mail->action('Renew now', $this->url) : $mail;
    }

    /** @return array<string, mixed> */
    public function toArray(object $notifiable): array
    {
        return [
            'event' => $this->event,
            'label' => $this->title,
            'message' => $this->body,
            'url' => $this->url,
            ...$this->context,
        ];
    }

    /** @return array{title: string, body: string, data: array<string, string>} */
    public function toFcm(object $notifiable): array
    {
        return [
            'title' => $this->title,
            'body' => $this->body,
            'data' => ['event' => $this->event],
        ];
    }
}
