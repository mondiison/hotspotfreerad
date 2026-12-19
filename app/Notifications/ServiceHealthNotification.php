<?php

namespace App\Notifications;

use App\Notifications\Channels\FcmChannel;
use App\Support\NotificationEvents;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Early-warning alert from hotspot:health-check (2026-12-19).
 *
 * Deliberately NOT queued, unlike EventNotification: one of the things it
 * reports is the queue worker itself being down, and a queued alert about a
 * dead queue would never be sent. A "problem" alert also ignores quiet
 * hours, since customers can't get online until someone acts.
 */
class ServiceHealthNotification extends Notification
{
    public function __construct(
        public readonly string $title,
        public readonly string $body,
        public readonly bool $resolved = false,
        public readonly ?string $url = null,
    ) {}

    /** @return array<int, string> */
    public function via(object $notifiable): array
    {
        if (! NotificationEvents::enabledFor($notifiable, NotificationEvents::SERVICE_HEALTH)) {
            return [];
        }

        $channels = ['database', FcmChannel::class];
        if ($notifiable->notify_by_email ?? true) {
            $channels[] = 'mail';
        }

        return $channels;
    }

    /** Read by FcmChannel: a live problem is sent even in quiet hours. */
    public function bypassesQuietHours(): bool
    {
        return ! $this->resolved;
    }

    public function toMail(object $notifiable): MailMessage
    {
        $mail = (new MailMessage)
            ->subject(($this->resolved ? 'Resolved: ' : 'Action needed: ').$this->title)
            ->greeting($this->title)
            ->line($this->body);

        return $this->url ? $mail->action('Open', $this->url) : $mail;
    }

    /** @return array<string, mixed> */
    public function toArray(object $notifiable): array
    {
        return [
            'event' => NotificationEvents::SERVICE_HEALTH,
            'label' => $this->title,
            'message' => $this->body,
            'url' => $this->url,
            'resolved' => $this->resolved,
        ];
    }

    /** @return array{title: string, body: string, data: array<string, string>} */
    public function toFcm(object $notifiable): array
    {
        return [
            'title' => $this->title,
            'body' => $this->body,
            'data' => ['event' => NotificationEvents::SERVICE_HEALTH],
        ];
    }
}
