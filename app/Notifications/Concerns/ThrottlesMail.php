<?php

namespace App\Notifications\Concerns;

use DateTimeInterface;
use Illuminate\Queue\Middleware\RateLimited;

/**
 * Keep queued email under the mail provider's sending limit (2026-12-28).
 *
 * Hostinger refuses mail past a per-mailbox rate ("451 Ratelimit
 * exceeded"), and the refused email was simply lost. Email jobs now go
 * through the `outgoing-mail` limiter (see AppServiceProvider): over the
 * limit, the job waits and is retried instead of failing. A refused send
 * (any mail error) is also retried, with back-off, for up to 6 hours.
 * In-app and push notifications are not throttled.
 */
trait ThrottlesMail
{
    /** @return array<int, object> */
    public function middleware(?object $notifiable = null, ?string $channel = null): array
    {
        // Notifications pass the channel; a queued mailable passes nothing.
        return $channel === null || $channel === 'mail' ? [new RateLimited('outgoing-mail')] : [];
    }

    /** @return array<int, int> */
    public function backoff(): array
    {
        return [60, 300, 900];
    }

    public function retryUntil(): DateTimeInterface
    {
        return now()->addHours(6);
    }
}
