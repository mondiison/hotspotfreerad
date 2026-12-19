<?php

namespace App\Notifications\Channels;

use App\Models\PushDeviceToken;
use App\Services\FcmPushService;
use App\Support\NotificationEvents;
use Illuminate\Notifications\Notification;

/**
 * Pushes a notification to each of the user's registered phones (2026-12-18,
 * Phase 4), through the same FcmPushService the customer app already uses
 * -- one Firebase sender and one FIREBASE_CREDENTIALS setting for both
 * apps. A silent no-op until Firebase is configured, during the user's
 * quiet hours, or when they have no registered device.
 */
class FcmChannel
{
    public function __construct(private readonly FcmPushService $push) {}

    public function send(object $notifiable, Notification $notification): void
    {
        if (! method_exists($notification, 'toFcm')) {
            return;
        }

        $bypassQuietHours = method_exists($notification, 'bypassesQuietHours') && $notification->bypassesQuietHours();
        if (! $bypassQuietHours && NotificationEvents::inQuietHours($notifiable)) {
            return;
        }

        $tokens = PushDeviceToken::query()->where('user_id', $notifiable->getKey())->get();
        if ($tokens->isEmpty()) {
            return;
        }

        $message = $notification->toFcm($notifiable);

        foreach ($tokens as $token) {
            $result = $this->push->send($token->token, $message['title'], $message['body'], $message['data'] ?? []);

            if ($result['should_prune']) {
                // Uninstalled app or rotated token -- stop sending to it.
                $token->delete();
            } elseif ($result['success']) {
                $token->forceFill(['last_used_at' => now()])->save();
            }
        }
    }
}
