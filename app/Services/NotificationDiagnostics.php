<?php

namespace App\Services;

use App\Models\Payment;
use App\Models\PushDeviceToken;
use App\Models\User;
use App\Models\Voucher;
use App\Support\ClientAccess;
use App\Support\NotificationEvents;
use App\Support\PaymentGatewayCatalog;
use App\Support\TenantAccess;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Explains why a user is or isn't getting notifications (2026-12-21, after
 * a report of no phone notifications despite many sales). Checks each link
 * in the chain -- push configured on the server, a phone registered, the
 * user actually being a recipient, their settings, the queue -- and can
 * send a real test push that reports exactly what Firebase answered.
 * Shared by the hotspot:notifications-check command and the app's
 * "Send test notification" button.
 */
class NotificationDiagnostics
{
    public function __construct(private readonly FcmPushService $push) {}

    /**
     * @return list<array{key: string, label: string, status: 'ok'|'warning'|'problem', detail: string}>
     */
    public function check(User $user, ?bool $showServerSteps = null): array
    {
        // Server instructions only for whoever runs the server: super admins in
        // the app, and always in the hotspot:notifications-check command.
        $showServerSteps ??= $user->isSuperAdmin();

        $checks = [];

        $checks[] = $this->push->isConfigured()
            ? $this->row('push_configured', 'Phone push on the server', 'ok', 'Firebase is configured.')
            : $this->row('push_configured', 'Phone push on the server', 'problem', $showServerSteps
                ? 'Firebase is not configured, so no phone push is sent to anyone. Set FIREBASE_CREDENTIALS in the server .env to the service-account JSON file path.'
                : 'Phone notifications aren\'t switched on for this platform yet. Please tell your platform admin.');

        $tokens = PushDeviceToken::query()->where('user_id', $user->id)->orderByDesc('updated_at')->get();
        $checks[] = $tokens->isEmpty()
            ? $this->row('device_registered', 'This phone registered', 'problem', 'No phone is registered for push on this account. Open the app, allow notifications when asked, then sign out and back in.')
            : $this->row('device_registered', 'This phone registered', 'ok', $tokens->count().' device(s) registered, last on '.$tokens->first()->updated_at?->format('M j, H:i').'.');

        $checks[] = $this->recipientCheck($user);

        $disabled = collect(NotificationEvents::catalogFor($user))
            ->filter(fn (array $event, string $key): bool => ! NotificationEvents::enabledFor($user, $key))
            ->pluck('label');
        $checks[] = $disabled->isEmpty()
            ? $this->row('events_enabled', 'Notification settings', 'ok', 'Every notification type is turned on.')
            : $this->row('events_enabled', 'Notification settings', 'warning', 'Turned off: '.$disabled->implode(', ').'.');

        if (NotificationEvents::inQuietHours($user)) {
            $checks[] = $this->row('quiet_hours', 'Quiet hours', 'warning', "Quiet hours are on now ({$user->quiet_hours_start}-{$user->quiet_hours_end}): phone push is held back, the in-app list still records everything.");
        }

        $checks[] = $this->queueCheck($showServerSteps);
        $checks[] = $this->activityCheck($user);

        return $checks;
    }

    /**
     * Write a test notification to the in-app list and push it straight to
     * every registered phone (not queued, so it also works when the queue
     * worker is the problem).
     *
     * @return list<array{device: string, success: bool, error: ?string}>
     */
    public function sendTest(User $user): array
    {
        $title = 'Test notification';
        $body = 'If you can see this, notifications are working on this phone.';

        $user->notifications()->create([
            'id' => (string) Str::uuid(),
            'type' => 'test',
            'data' => ['event' => 'test', 'label' => $title, 'message' => $body, 'url' => null],
        ]);

        $results = [];
        foreach (PushDeviceToken::query()->where('user_id', $user->id)->get() as $token) {
            $result = $this->push->send($token->token, $title, $body, ['event' => 'test']);
            if ($result['should_prune'] ?? false) {
                $token->delete();
            } elseif ($result['success']) {
                $token->forceFill(['last_used_at' => now()])->save();
            }

            $results[] = [
                'device' => ucfirst((string) $token->platform).' registered '.$token->created_at?->format('M j'),
                'success' => (bool) $result['success'],
                'error' => ($result['should_prune'] ?? false)
                    ? 'This phone is no longer registered with Firebase (app reinstalled or token expired). Removed; open the app again to re-register.'
                    : ($result['error'] ?? null),
            ];
        }

        return $results;
    }

    private function recipientCheck(User $user): array
    {
        $label = 'Who you hear about';

        return match (true) {
            ! $user->is_active => $this->row('recipient', $label, 'problem', 'This account is inactive, so it receives nothing.'),
            $user->isSuperAdmin() => $this->row('recipient', $label, 'warning', 'Super admins only get service alerts (FreeRADIUS, queue, failing logins). Sales and voucher notifications go to each shop\'s tenant admin, operators and Client.'),
            $user->isTenantStaff() && ! $user->shop_id => $this->row('recipient', $label, 'problem', 'This operator has no shop assigned, so no shop notifications reach them. Assign a shop in Users.'),
            default => $this->row('recipient', $label, 'ok', 'Sales and voucher activity for your shops.'),
        };
    }

    private function queueCheck(bool $showServerSteps): array
    {
        $label = 'Background queue';
        // Server commands only mean something to whoever runs the server.
        $ask = 'Please tell your platform admin.';

        if (config('queue.default') === 'sync') {
            return $this->row('queue', $label, 'ok', 'Notifications are sent immediately (sync queue).');
        }

        if (config('queue.default') === 'database' && Schema::hasTable('jobs')) {
            $stuck = DB::table('jobs')->where('available_at', '<', now()->subMinutes(3)->getTimestamp())->count();
            if ($stuck > 0) {
                return $this->row('queue', $label, 'problem', "{$stuck} job(s) waiting over 3 minutes: the queue worker isn't running. Notifications wait here until it does. ".($showServerSteps ? 'On the VPS: sudo systemctl restart hotspotfreerad-worker' : $ask));
            }
        }

        if (Schema::hasTable('failed_jobs')) {
            $failed = DB::table('failed_jobs')
                ->where('failed_at', '>=', now()->subDay())
                ->where('payload', 'like', '%EventNotification%')
                ->count();
            if ($failed > 0) {
                return $this->row('queue', $label, 'problem', "{$failed} notification job(s) failed in the last 24 hours. ".($showServerSteps ? 'On the VPS: php artisan queue:failed' : $ask));
            }
        }

        return $this->row('queue', $label, 'ok', 'No stuck or failed notification jobs.');
    }

    private function activityCheck(User $user): array
    {
        $since = now()->subDay();
        $payments = Payment::query()
            ->where('status', 'successful')
            ->whereIn('provider', PaymentGatewayCatalog::onlineProviderKeys())
            ->where('paid_at', '>=', $since);
        $vouchers = Voucher::query()->where('status', 'used')->where('used_at', '>=', $since);

        if ($user->isClient()) {
            ClientAccess::scopePayments($payments, $user);
            ClientAccess::scopeVouchers($vouchers, $user);
        } else {
            TenantAccess::scopePayments($payments, $user);
            TenantAccess::scopeVouchers($vouchers, $user);
        }

        $received = $user->notifications()->where('created_at', '>=', $since)->count();

        return $this->row(
            'activity',
            'Last 24 hours',
            'ok',
            "{$payments->count()} online payment(s) and {$vouchers->count()} voucher(s) used in your shops; {$received} notification(s) recorded for you. "
                .'Cash/manual sales and vouchers marked sold by staff don\'t notify -- only online payments and voucher activations do.',
        );
    }

    /** @return array{key: string, label: string, status: string, detail: string} */
    private function row(string $key, string $label, string $status, string $detail): array
    {
        return compact('key', 'label', 'status', 'detail');
    }
}
