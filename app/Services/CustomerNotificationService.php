<?php

namespace App\Services;

use App\Models\CustomerAccount;
use App\Models\CustomerNotification;

/**
 * Every notification is persisted first (the in-app notification-center
 * feed), then pushed to every one of the account's registered devices
 * best-effort -- a customer with no device registered yet (or a push that
 * fails for any reason) still sees it the next time they open the app.
 */
class CustomerNotificationService
{
    public function __construct(private readonly FcmPushService $fcm) {}

    public function send(CustomerAccount $account, string $title, string $body, array $data = []): CustomerNotification
    {
        $tokens = $account->fcmTokens;
        $sentViaPush = false;

        foreach ($tokens as $fcmToken) {
            $result = $this->fcm->send($fcmToken->token, $title, $body, $data);

            if ($result['success']) {
                $sentViaPush = true;
            }

            if ($result['should_prune']) {
                $fcmToken->delete();
            }
        }

        return CustomerNotification::create([
            'customer_account_id' => $account->id,
            'title' => $title,
            'body' => $body,
            'data' => $data,
            'sent_via_push' => $sentViaPush,
        ]);
    }
}
