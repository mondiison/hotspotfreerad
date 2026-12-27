<?php

namespace App\Services;

use App\Models\Shop;
use App\Models\Subscription;
use App\Models\User;
use App\Notifications\ServiceHealthNotification;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Schema;

/**
 * Early-warning checks for anything that stops customers getting online
 * (2026-12-19, prompted by a FreeRADIUS outage that customers noticed
 * before anyone else did: they saw "Access provisioned" but the router's
 * login got no answer). Run every minute by hotspot:health-check.
 *
 * Checks:
 * - freeradius: the FreeRADIUS service is running (systemd);
 * - queue_worker: the queue worker is running, since most notifications
 *   and background jobs go through it;
 * - logins:{shop}: customers granted access recently mostly never started
 *   a RADIUS session -- the symptom itself, whatever the cause (FreeRADIUS,
 *   tunnel, firewall, router, access point).
 *
 * Each check alerts once when it starts failing, reminds every
 * `reminder_minutes` while it keeps failing, and sends a "resolved" note
 * when it recovers. A check that can't run (no systemctl on a dev box) is
 * "unknown" and never alerts.
 */
class ServiceHealthMonitor
{
    private const STATE_PREFIX = 'service-health:';

    /**
     * @return list<array{key: string, status: string, title: string, detail: string, shop_id: ?int}>
     */
    public function checks(): array
    {
        $results = [];

        foreach ([
            'freeradius' => ['FreeRADIUS', (string) config('hotspot.health.freeradius_service')],
            'queue_worker' => ['Queue worker', (string) config('hotspot.health.queue_worker_service')],
        ] as $key => [$label, $unit]) {
            if ($unit === '') {
                continue;
            }
            $results[] = $this->serviceCheck($key, $label, $unit);
        }

        return [...$results, ...$this->loginChecks()];
    }

    /**
     * Run every check and send alerts on changes.
     *
     * @return list<array{key: string, status: string, title: string, detail: string, shop_id: ?int, notified: ?string}>
     */
    public function run(bool $dryRun = false): array
    {
        $results = [];
        $seen = [];

        foreach ($this->checks() as $check) {
            $seen[] = $check['key'];
            $check['notified'] = $dryRun ? null : $this->handle($check);
            $results[] = $check;
        }

        // A shop that was failing but had no grants this window is treated
        // as recovered, so its alert doesn't stay open forever.
        if (! $dryRun) {
            foreach ((array) Cache::get(self::STATE_PREFIX.'open', []) as $key) {
                if (! in_array($key, $seen, true) && str_starts_with($key, 'logins:')) {
                    $this->handle(['key' => $key, 'status' => 'ok', 'title' => '', 'detail' => '', 'shop_id' => (int) substr($key, 7)]);
                }
            }
        }

        return $results;
    }

    /** @return array{key: string, status: string, title: string, detail: string, shop_id: ?int} */
    private function serviceCheck(string $key, string $label, string $unit): array
    {
        try {
            $output = trim(Process::timeout(10)->run(['systemctl', 'is-active', $unit])->output());
        } catch (\Throwable) {
            $output = '';
        }

        $status = match (true) {
            $output === 'active' => 'ok',
            in_array($output, ['inactive', 'failed', 'activating', 'deactivating'], true) => 'failing',
            default => 'unknown',
        };

        $detail = $key === 'freeradius'
            ? "FreeRADIUS is {$output}. Every hotspot login fails until it runs again. On the VPS: sudo journalctl -u {$unit} -n 20 --no-pager"
            : "The queue worker is {$output}. Notifications and background jobs are not being processed. On the VPS: sudo systemctl restart {$unit}";

        return ['key' => $key, 'status' => $status, 'title' => "{$label} is down", 'detail' => $detail, 'shop_id' => null];
    }

    /** @return list<array{key: string, status: string, title: string, detail: string, shop_id: ?int}> */
    private function loginChecks(): array
    {
        if (! Schema::hasTable('radacct')) {
            return [];
        }

        $window = max(5, (int) config('hotspot.health.login_failure_window_minutes', 30));
        $grace = max(1, (int) config('hotspot.health.login_grace_minutes', 5));
        $minGrants = max(1, (int) config('hotspot.health.login_failure_min_grants', 3));
        $ratio = (float) config('hotspot.health.login_failure_ratio', 0.6);

        // Customers given access in the window, old enough that they
        // should have logged in by now.
        $grants = Subscription::query()
            ->whereBetween('starts_at', [now()->subMinutes($window), now()->subMinutes($grace)])
            ->whereNotNull('mac_address')
            ->get(['id', 'shop_id', 'mac_address', 'starts_at']);

        $results = [];

        foreach ($grants->groupBy('shop_id') as $shopId => $shopGrants) {
            if ($shopGrants->count() < $minGrants) {
                continue;
            }

            // 2026-12-27: a customer who was already online when they got
            // access (free trial, or topping up mid-session) keeps their
            // existing session, so a session that is still open, or was
            // updated after access was given, counts as connected too. The
            // first version only accepted a brand-new session and raised a
            // false "can't get online" alert at a busy shop.
            $notConnected = $shopGrants->filter(function (Subscription $grant): bool {
                $since = $grant->starts_at->copy()->subMinutes(2);

                return ! DB::table('radacct')
                    ->where('username', $grant->mac_address)
                    ->where(fn ($session) => $session
                        ->where('acctstarttime', '>=', $since)
                        ->orWhere('acctupdatetime', '>=', $since)
                        ->orWhereNull('acctstoptime'))
                    ->exists();
            });

            $shop = Shop::query()->find($shopId);
            $failing = $notConnected->count() / $shopGrants->count() >= $ratio;

            $results[] = [
                'key' => 'logins:'.$shopId,
                'status' => $failing ? 'failing' : 'ok',
                'title' => 'Customers can\'t get online at '.($shop?->name ?? 'a shop').($shop?->tenant ? ' ('.$shop->tenant->company_name.')' : ''),
                'detail' => "{$notConnected->count()} of {$shopGrants->count()} customers given access in the last {$window} minutes never connected. "
                    .'They see "Access provisioned" but the router\'s login isn\'t going through. '
                    .'Check FreeRADIUS on the VPS and, on the router, /radius monitor 0 and /log print where topics~"hotspot".',
                'shop_id' => (int) $shopId,
            ];
        }

        return $results;
    }

    /**
     * Compare with the stored state and notify on a change (or a reminder).
     * Returns 'problem', 'reminder', 'resolved' or null.
     */
    private function handle(array $check): ?string
    {
        if ($check['status'] === 'unknown') {
            return null;
        }

        $stateKey = self::STATE_PREFIX.$check['key'];
        $state = Cache::get($stateKey);
        $now = now();

        if ($check['status'] === 'failing') {
            $reminderMinutes = max(5, (int) config('hotspot.health.reminder_minutes', 60));
            $kind = match (true) {
                $state === null => 'problem',
                $now->diffInMinutes($state['last_alert'], true) >= $reminderMinutes => 'reminder',
                default => null,
            };

            if ($kind !== null) {
                $title = $kind === 'reminder' ? 'Still failing: '.$check['title'] : $check['title'];
                $this->notify($check, new ServiceHealthNotification($title, $check['detail']));
            }

            Cache::forever($stateKey, [
                'since' => $state['since'] ?? $now,
                'last_alert' => $kind !== null ? $now : $state['last_alert'],
                'title' => $check['title'],
            ]);
            $this->rememberOpen($check['key'], true);

            return $kind;
        }

        if ($state === null) {
            return null;
        }

        $minutes = (int) $now->diffInMinutes($state['since'], true);
        $this->notify($check + ['title' => $state['title']], new ServiceHealthNotification(
            'Resolved: '.$state['title'],
            "Back to normal after about {$minutes} minute".($minutes === 1 ? '' : 's').'.',
            resolved: true,
        ));
        Cache::forget($stateKey);
        $this->rememberOpen($check['key'], false);

        return 'resolved';
    }

    private function rememberOpen(string $key, bool $open): void
    {
        $keys = array_values(array_filter((array) Cache::get(self::STATE_PREFIX.'open', []), fn ($k) => $k !== $key));
        if ($open) {
            $keys[] = $key;
        }
        Cache::forever(self::STATE_PREFIX.'open', $keys);
    }

    private function notify(array $check, ServiceHealthNotification $notification): void
    {
        foreach ($this->recipients() as $user) {
            try {
                $user->notify($notification);
            } catch (\Throwable $e) {
                // Most likely mail (SMTP) failing; the in-app copy and push
                // are sent first, so just log and carry on.
                Log::warning('Service health alert delivery failed', ['user_id' => $user->id, 'error' => $e->getMessage()]);
            }
        }
    }

    /**
     * Super admins only: these alerts are for whoever runs the VPS, who is
     * the one able to fix them (direct request, 2026-12-19).
     *
     * @return Collection<int, User>
     */
    private function recipients(): Collection
    {
        return User::query()->where('is_active', true)->where('role', 'super_admin')->get();
    }
}
