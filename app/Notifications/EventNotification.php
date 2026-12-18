<?php

namespace App\Notifications;

use App\Notifications\Channels\FcmChannel;
use App\Support\NotificationEvents;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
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
    use Queueable;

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

        return ['database', FcmChannel::class];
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
