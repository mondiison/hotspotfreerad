<?php

namespace App\Services;

use App\Models\PosDevice;
use App\Models\Router;
use App\Models\TrustedWifiDevice;
use Illuminate\Support\Facades\Cache;

/**
 * Kicks an expired or disabled POS / Staff / Mgmt device off its shop's
 * routers, once per expiry. Removing its RADIUS rows alone isn't enough:
 * RouterOS only asks RADIUS at login, so a connected device keeps browsing
 * until it reconnects (confirmed live 2026-12-31). disconnectHotspotUser()
 * ends the hotspot session and DHCP lease, so the next request shows the
 * expired page.
 *
 * The "once" is a cache marker keyed on the device, its expiry and its
 * active flag, set only after a router actually answered -- an unreachable
 * router is retried next run, and a renewal followed by a fresh expiry
 * disconnects again. A MAC still claimed by something else active is left
 * alone.
 */
class ExpiredMacDeviceDisconnector
{
    public function __construct(
        private readonly RadiusProvisioningService $radius,
        private readonly RouterOsConnectionService $routerOs,
    ) {}

    /** Returns how many routers answered the disconnect. */
    public function disconnectOnce(PosDevice|TrustedWifiDevice $device): int
    {
        $kind = $device instanceof PosDevice ? 'pos' : 'trusted-wifi';
        $marker = "{$kind}-expiry-disconnected:{$device->id}:".($device->expires_at?->timestamp ?? 'none').':'.(int) $device->is_active;

        if (Cache::has($marker)) {
            return 0;
        }

        $stillClaimed = $device instanceof PosDevice
            ? $this->radius->macStillClaimedElsewhere($device->mac_address, exceptPosDeviceId: $device->id)
            : $this->radius->macStillClaimedElsewhere($device->mac_address, exceptTrustedWifiDeviceId: $device->id);

        if ($stillClaimed) {
            return 0;
        }

        $reached = 0;

        Router::query()->where('shop_id', $device->shop_id)->get()->each(function (Router $router) use ($device, &$reached): void {
            if ($this->routerOs->disconnectHotspotUser($router, $device->mac_address)['success'] ?? false) {
                $reached++;
            }
        });

        if ($reached > 0) {
            Cache::put($marker, true, now()->addDays(30));
        }

        return $reached;
    }
}
