<?php

namespace App\Support;

use App\Models\PosDevice;
use App\Models\PppoeSubscriber;
use App\Models\Router;
use App\Models\Subscription;
use App\Models\TrustedWifiDevice;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * "Under router We should be able to see no of clients connected to
 * management network and hotspot or pppoe/pos/staff base on the tenant
 * plans. when the stat is clicked it should also pull list/details of the
 * devices" (2026-12-12).
 *
 * `radacct` has no "which network role is this session on" column at all --
 * every currently-authenticated device (hotspot, POS, Staff, Management,
 * PPPoE) is just a row keyed by `username` (a MAC address for every
 * MAC-auth network, a real PPPoE username for that one). This class
 * classifies each currently-OPEN session by cross-referencing its username
 * against the one management table that actually owns that identity --
 * the same "which table legitimately claims this MAC" question
 * `RadiusProvisioningService::macStillClaimedElsewhere()` already answers
 * for revocation, just read-only here. A MAC that's genuinely registered
 * under more than one network at once (the same real-world collision that
 * method exists to guard against) can be counted in more than one bucket --
 * accepted as the same honest ambiguity this codebase already lives with
 * elsewhere, not something this read-only stat tries to arbitrate.
 *
 * Deliberately a separate class from RadiusAccountingStats -- that one is
 * about router-wide health/online aggregates, this one is about
 * classifying individual sessions by network role, a genuinely different
 * concern (mirrors this codebase's existing habit of a dedicated Support
 * class per concern, e.g. RouterAvailabilityHistory/RouterPortLayout).
 */
class RouterNetworkClients
{
    /**
     * LAN is deliberately excluded -- it's "other routers/devices plugging
     * in," not a client network in the same sense as the five below, and
     * wasn't part of the request.
     *
     * @var array<string, string>
     */
    public const NETWORK_LABELS = [
        'mgmt' => 'Management',
        'hotspot' => 'Hotspot',
        'staff' => 'Staff',
        'pos' => 'POS',
        'pppoe' => 'PPPoE',
    ];

    /**
     * @return array<string, array{label: string, enabled: bool, count: int}>
     */
    public function summary(Router $router, User $user): array
    {
        $sessions = $this->openSessionsByUsername($router);
        $usernames = $sessions->keys();
        $settings = (array) ($router->provisioning_settings ?? []);

        $staffEnabled = (bool) ($settings['enable_staff'] ?? false)
            && BillingPlanLimits::planSupportsFeature($user, 'staff_wifi');
        $posEnabled = (bool) ($settings['enable_pos'] ?? false)
            && BillingPlanLimits::planSupportsFeature($user, 'pos');
        $pppoeEnabled = (bool) ($settings['enable_pppoe'] ?? false)
            && BillingPlanLimits::planSupportsFeature($user, 'pppoe');

        $enabled = [
            'mgmt' => true,
            'hotspot' => true,
            'staff' => $staffEnabled,
            'pos' => $posEnabled,
            'pppoe' => $pppoeEnabled,
        ];

        $counts = $usernames->isEmpty() ? array_fill_keys(array_keys(self::NETWORK_LABELS), 0) : [
            'mgmt' => TrustedWifiDevice::where('shop_id', $router->shop_id)
                ->where('network', 'mgmt')
                ->whereIn('mac_address', $usernames)
                ->count(),
            'hotspot' => Subscription::where('shop_id', $router->shop_id)
                ->whereIn('mac_address', $usernames)
                ->count(),
            'staff' => ! $staffEnabled ? 0 : TrustedWifiDevice::where('shop_id', $router->shop_id)
                ->where('network', 'staff')
                ->whereIn('mac_address', $usernames)
                ->count(),
            'pos' => ! $posEnabled ? 0 : PosDevice::where('shop_id', $router->shop_id)
                ->whereIn('mac_address', $usernames)
                ->count(),
            'pppoe' => ! $pppoeEnabled ? 0 : PppoeSubscriber::where('shop_id', $router->shop_id)
                ->whereIn('username', $usernames)
                ->count(),
        ];

        $result = [];
        foreach (self::NETWORK_LABELS as $network => $label) {
            $result[$network] = [
                'label' => $label,
                'enabled' => $enabled[$network],
                'count' => $counts[$network],
            ];
        }

        return $result;
    }

    /**
     * Drill-down: every currently-connected device on one network, with its
     * live session's connected-since time and usage merged in.
     *
     * @return Collection<int, array<string, mixed>>
     */
    public function devices(Router $router, string $network): Collection
    {
        $sessions = $this->openSessionsByUsername($router);
        $usernames = $sessions->keys();

        if ($usernames->isEmpty() || ! array_key_exists($network, self::NETWORK_LABELS)) {
            return collect();
        }

        $shopId = $router->shop_id;

        $rows = match ($network) {
            'mgmt' => TrustedWifiDevice::where('shop_id', $shopId)->where('network', 'mgmt')->whereIn('mac_address', $usernames)->get()
                ->map(fn (TrustedWifiDevice $d) => [
                    'identifier' => $d->mac_address,
                    'name' => $d->device_name,
                    'owner_name' => $d->owner_name,
                ]),
            'staff' => TrustedWifiDevice::where('shop_id', $shopId)->where('network', 'staff')->whereIn('mac_address', $usernames)->get()
                ->map(fn (TrustedWifiDevice $d) => [
                    'identifier' => $d->mac_address,
                    'name' => $d->device_name,
                    'owner_name' => $d->owner_name,
                ]),
            'hotspot' => Subscription::where('shop_id', $shopId)->whereIn('mac_address', $usernames)->get()
                ->map(fn (Subscription $s) => [
                    'identifier' => $s->mac_address,
                    'name' => $s->device_hostname,
                    'owner_name' => null,
                ]),
            'pos' => PosDevice::where('shop_id', $shopId)->whereIn('mac_address', $usernames)->get()
                ->map(fn (PosDevice $d) => [
                    'identifier' => $d->mac_address,
                    'name' => $d->device_name,
                    'owner_name' => $d->owner_name,
                ]),
            'pppoe' => PppoeSubscriber::where('shop_id', $shopId)->whereIn('username', $usernames)->get()
                ->map(fn (PppoeSubscriber $s) => [
                    'identifier' => $s->username,
                    'name' => $s->full_name,
                    'owner_name' => null,
                ]),
            default => collect(),
        };

        return $rows->map(function (array $row) use ($sessions) {
            $session = $sessions->get($row['identifier']);
            $row['connected_since'] = $session?->acctstarttime;
            $row['total_bytes'] = (int) ($session->acctinputoctets ?? 0) + (int) ($session->acctoutputoctets ?? 0);

            return $row;
        })->values();
    }

    /** Networks whose devices are registered by MAC (POS devices, trusted Wi-Fi devices). */
    public const REGISTRABLE_NETWORKS = ['pos', 'staff', 'mgmt'];

    /**
     * "can we register it from connected devices list" (2026-12-30): of a
     * router's live DHCP leases on one network, the ones whose MAC isn't
     * registered for that network yet -- the devices that plugged in and
     * are waiting to be let through. POS MACs are unique platform-wide
     * (PosDeviceManagementService's unique rule), so any existing POS row
     * counts; trusted Wi-Fi devices are per shop and network.
     *
     * @param  list<array<string, mixed>>  $leases  RouterOsConnectionService::mapLeaseRows() output
     * @return list<array<string, mixed>>
     */
    public function unregisteredLeases(Router $router, string $network, array $leases): array
    {
        if (! in_array($network, self::REGISTRABLE_NETWORKS, true)) {
            return [];
        }

        $normalize = fn (string $mac): string => collect(str_split(
            preg_replace('/[^A-F0-9]/', '', strtoupper($mac)), 2
        ))->take(6)->implode(':');

        $registered = ($network === 'pos'
            ? PosDevice::query()->pluck('mac_address')
            : TrustedWifiDevice::where('shop_id', $router->shop_id)->where('network', $network)->pluck('mac_address'))
            ->map(fn ($mac) => $normalize((string) $mac))
            ->flip();

        return collect($leases)
            ->map(fn (array $lease) => [...$lease, 'mac_address' => $normalize((string) $lease['mac_address'])])
            ->reject(fn (array $lease) => $registered->has($lease['mac_address']))
            ->unique('mac_address')
            ->values()
            ->all();
    }

    /**
     * @return Collection<string, object> every currently-open radacct
     *                                    session for this router, keyed by
     *                                    username (its MAC or PPPoE login)
     */
    private function openSessionsByUsername(Router $router): Collection
    {
        if (! Schema::hasTable('radacct')) {
            return collect();
        }

        $nasIps = array_values(array_filter([$router->wireguard_internal_ip, $router->zerotier_ip]));

        if ($nasIps === []) {
            return collect();
        }

        return DB::table('radacct')
            ->whereIn('nasipaddress', $nasIps)
            ->whereNull('acctstoptime')
            ->get()
            ->keyBy('username');
    }
}
