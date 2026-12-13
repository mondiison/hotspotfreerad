<?php

namespace App\Services;

use App\Jobs\CaptureSubscriptionDeviceHostname;
use App\Models\Package;
use App\Models\PosDevice;
use App\Models\PppoeSubscriber;
use App\Models\Router;
use App\Models\Subscription;
use App\Models\TrustedWifiDevice;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;

class RadiusProvisioningService
{
    /**
     * Confirmed live 2026-09-23: provisionPosDevice() used to store each
     * device's own MAC as its Cleartext-Password too (matching the
     * username), relying on RouterOS's `mac-auth-password=""` default to
     * send that same MAC back as the CHAP password. It doesn't -- RouterOS
     * hashes whatever it actually sends with the CHAP-Challenge, and
     * FreeRADIUS's re-computed hash from the stored Cleartext-Password never
     * matched, rejecting every MAC-auth attempt with "password is
     * incorrect" even though the username/group lookup succeeded correctly.
     * grantSubscriptionAccess() below already uses this exact same fixed,
     * non-MAC password for the customer hotspot's own MAC-cookie RADIUS
     * flow (confirmed working) -- POS now matches it, with
     * MikroTikProvisioningService/RouterOsConnectionService setting this
     * same value as mms-pos-profile's explicit mac-auth-password instead of
     * leaving it blank, so RouterOS is never guessing what to send. Not a
     * meaningful secret -- the MAC-as-username is what actually identifies
     * the device; RADIUS just requires some password value for CHAP/PAP.
     */
    public const POS_MAC_AUTH_PASSWORD = 'MmsPosMacAuth2026!';

    /**
     * Confirmed live 2026-09-23: generateStaffScript()'s new MAC-auth
     * hotspot for the Staff/Management VLANs (mirroring POS's own, bound to
     * vlan-staff/vlan-mgmt so trusted-device enforcement works whether a
     * device reaches those VLANs via built-in Wi-Fi, an external AP, or a
     * directly wired port) needs the exact same fixed, non-MAC
     * Cleartext-Password POS_MAC_AUTH_PASSWORD above does, for the identical
     * CHAP-hash reason. provisionTrustedWifiDevice() used to store the
     * device's own MAC as its Cleartext-Password too -- fine for the
     * external-AP RADIUS MAC-auth path this app never directly drives
     * (docs/staff-wifi-access.md), which typically sends the MAC as a plain
     * PAP password an AP controller can usually be told to send instead as
     * a fixed shared value, but wrong for RouterOS's own hotspot CHAP
     * exchange the same way POS's MAC-as-password was. Since radcheck only
     * holds one Cleartext-Password per username, this fixed value now wins
     * for both paths -- an external AP controller doing RADIUS MAC-auth
     * against this app's RADIUS server should be configured to send this
     * fixed password for MAC-auth requests instead of the device's own MAC.
     */
    public const TRUSTED_WIFI_MAC_AUTH_PASSWORD = 'MmsTrustedWifi2026!';

    public function syncRouter(Router $router): void
    {
        DB::table('nas')->updateOrInsert(
            ['nasname' => $router->wireguard_internal_ip],
            [
                'shortname' => $router->nas_identifier,
                'type' => 'mikrotik',
                'ports' => null,
                'secret' => $router->shared_secret,
                'server' => null,
                'community' => null,
                'description' => $router->name.' (services: hotspot, ppp)',
            ]
        );

        // FreeRADIUS matches an incoming request to a NAS/client definition by the
        // packet's source IP -- a router with a ZeroTier fallback might send RADIUS
        // traffic from either its WireGuard IP or its ZeroTier IP, so it needs a
        // second nas row too, both keyed to the same secret. Harmless to leave the
        // row above in place even for a zerotier-only router (tunnel_mode='zerotier');
        // FreeRADIUS just never sees traffic from an IP that never connects.
        if (in_array($router->tunnel_mode, ['wireguard_zerotier', 'zerotier'], true) && filled($router->zerotier_ip)) {
            DB::table('nas')->updateOrInsert(
                ['nasname' => $router->zerotier_ip],
                [
                    'shortname' => $router->nas_identifier.'-zt',
                    'type' => 'mikrotik',
                    'ports' => null,
                    'secret' => $router->shared_secret,
                    'server' => null,
                    'community' => null,
                    'description' => $router->name.' (ZeroTier fallback)',
                ]
            );
        }

        // 2026-12-14: always call sync(), not just when RADIUS_MANAGE_CLIENTS
        // is on -- sync() itself now decides what to do (a full managed
        // rewrite when enabled, or proactively clearing any stale leftover
        // content when disabled). Gating this call on the flag used to mean
        // a router created/recreated while the flag was off never touched
        // this file at all, letting a stale entry from an earlier era
        // silently shadow the correct `nas` table row FreeRADIUS actually
        // reads from -- confirmed live, see FreeRadiusClientSyncService::
        // clearStaleFileIfPresent()'s own docblock for the full incident.
        $result = app(FreeRadiusClientSyncService::class)->sync(reload: true);

        if (! empty($result['errors'])) {
            Log::warning('FreeRADIUS client file sync failed after router sync', [
                'router_id' => $router->id,
                'errors' => $result['errors'],
            ]);
        }
    }

    public function deleteRouter(Router $router): void
    {
        DB::table('nas')
            ->where('nasname', $router->wireguard_internal_ip)
            ->orWhere('shortname', $router->nas_identifier)
            ->orWhere('shortname', $router->nas_identifier.'-zt')
            ->when(filled($router->zerotier_ip), fn ($query) => $query->orWhere('nasname', $router->zerotier_ip))
            ->delete();

        // See the matching comment in syncRouter() above -- same reasoning,
        // same incident.
        $result = app(FreeRadiusClientSyncService::class)->sync(reload: true);

        if (! empty($result['errors'])) {
            Log::warning('FreeRADIUS client file sync failed after router deletion', [
                'router_id' => $router->id,
                'errors' => $result['errors'],
            ]);
        }
    }

    /**
     * "Hoping adding or deleting router would not break it again"
     * (2026-12-11, direct follow-up to a live production outage) --
     * FreeRADIUS's SQL-dynamic client loading (read_clients=yes) only
     * reads the `nas` table once, at its own startup, so a router this
     * app just added or removed there has no effect on an already-running
     * process until it's restarted. Deliberately called only from
     * RouterManagementService::create()/delete(), never update() -- most
     * updates (renaming a router, editing settings) don't change whether
     * FreeRADIUS recognizes its IP at all, so restarting on every edit
     * would be a worse default than what was actually asked for.
     *
     * Opt-in (services.radius.auto_restart, default false) and strictly
     * best-effort, mirroring delete()'s own "a controller that's
     * unreachable right now shouldn't block deleting the router record
     * itself" reasoning above -- a missing sudoers rule, or simply a
     * local/dev environment with no freeradius service at all, must never
     * block the actual router create/delete, only log a warning.
     */
    public function restartServiceAfterRouterChange(): void
    {
        if (! (bool) config('services.radius.auto_restart', false)) {
            return;
        }

        try {
            $result = Process::run((array) config('services.radius.auto_restart_command'));

            if (! $result->successful()) {
                Log::warning('FreeRADIUS auto-restart failed after a router change.', [
                    'error' => trim($result->errorOutput() ?: $result->output()),
                ]);
            }
        } catch (\Throwable $exception) {
            Log::warning('FreeRADIUS auto-restart threw an exception after a router change.', [
                'error' => $exception->getMessage(),
            ]);
        }
    }

    public function syncPackageProfile(Package $package): string
    {
        $groupName = $package->radius_group_name ?: $this->makeGroupName($package);

        if ($package->radius_group_name !== $groupName) {
            $package->forceFill(['radius_group_name' => $groupName])->save();
        }

        $this->upsertGroupReply($groupName, 'Mikrotik-Rate-Limit', $package->speed_limit_profile);
        $this->upsertGroupReply($groupName, 'Session-Timeout', (string) $package->limit_uptime_seconds);

        if ($package->data_limit_bytes) {
            [$totalLimit, $totalLimitGigawords] = $this->splitBytesForMikroTikLimit((int) $package->data_limit_bytes);

            $this->upsertGroupReply($groupName, 'Mikrotik-Total-Limit', (string) $totalLimit);
            $this->upsertGroupReply($groupName, 'Mikrotik-Total-Limit-Gigawords', (string) $totalLimitGigawords);
        } else {
            DB::table('radgroupreply')
                ->where('groupname', $groupName)
                ->whereIn('attribute', ['Mikrotik-Total-Limit', 'Mikrotik-Total-Limit-Gigawords'])
                ->delete();
        }

        return $groupName;
    }

    public function grantSubscriptionAccess(Subscription $subscription, string $password = 'authenticated_device_pass'): void
    {
        $subscription->loadMissing('package');

        $groupName = $this->syncPackageProfile($subscription->package);

        DB::table('radcheck')->updateOrInsert(
            [
                'username' => $subscription->mac_address,
                'attribute' => 'Cleartext-Password',
            ],
            [
                'op' => ':=',
                'value' => $password,
            ]
        );

        DB::table('radusergroup')->updateOrInsert(
            ['username' => $subscription->mac_address],
            [
                'groupname' => $groupName,
                'priority' => 1,
            ]
        );

        // 2026-10-17: queued, not awaited -- see CaptureSubscriptionDeviceHostname's
        // own docblock for why this has to be async (never block/slow down the
        // customer-facing grant request) and why it's keyed off the subscription's
        // shop rather than a specific router (a Subscription has no router_id of
        // its own). This one call site covers every grant path, including a MAC
        // change, since all of them funnel through here. Gated by config/hotspot.php's
        // capture_device_hostname (on by default, off in the test environment -- see
        // that config file's own comment for why).
        if (config('hotspot.capture_device_hostname')) {
            CaptureSubscriptionDeviceHostname::dispatch($subscription->id);
        }
    }

    /**
     * 2026-10-09, direct request: iOS/Android's per-network MAC
     * randomization can present a genuinely different MAC address on a
     * later reconnect than the one a customer originally paid under,
     * leaving them staring at a payment page again for access they
     * already own. Retargets an already-saved subscription at the
     * device's new MAC instead of the customer paying twice -- grants
     * RADIUS access to the new MAC via the same syncPackageProfile() path
     * a fresh purchase already uses (skipped for an already-expired
     * subscription, since there's nothing live to grant), then revokes the
     * old MAC's rows via the existing revokeMacAccess() guard, so a MAC
     * still legitimately shared with a PosDevice/TrustedWifiDevice is left
     * alone rather than wiped as a side effect.
     *
     * This one method backs both the admin-facing "Change device" action
     * and PortalController's automated recovery, so any change here --
     * whichever path it came from -- clears a stale mac_recovered_from/
     * mac_auto_recovered_at note from an EARLIER automated recovery, since
     * that note describes a state this call is about to replace. The
     * automated caller re-sets both fields itself right after this
     * returns if that's what triggered the move; a manual "Change device"
     * never does, so this is also what makes a stale note disappear once
     * staff has since intervened by hand.
     */
    public function changeSubscriptionMacAddress(Subscription $subscription, string $newMacAddress): void
    {
        $oldMacAddress = $subscription->mac_address;
        $newMacAddress = $this->normalizeMacAddress($newMacAddress);

        if ($newMacAddress === $oldMacAddress) {
            return;
        }

        $subscription->forceFill([
            'mac_address' => $newMacAddress,
            'mac_recovered_from' => null,
            'mac_auto_recovered_at' => null,
        ])->save();

        if ($subscription->expires_at->isFuture()) {
            $this->grantSubscriptionAccess($subscription);
        }

        $this->revokeMacAccess($oldMacAddress);
    }

    /**
     * Confirmed live 2026-09-23: radcheck/radreply/radusergroup are keyed
     * purely by username (a MAC address string), with no feature/type
     * discriminator -- a single MAC can simultaneously back a hotspot
     * Subscription, a PosDevice, and/or a TrustedWifiDevice. The scheduled
     * hotspot:sync-expired-hotspot command revoked every expired
     * subscription's MAC unconditionally, which silently deleted a
     * still-valid PosDevice's radcheck rows too whenever the same phone had
     * both an expired hotspot subscription and an active POS registration --
     * reported live as a POS device's radcheck row "disappearing" every few
     * minutes despite the device itself showing a future expiry, requiring a
     * manual Renew/Sync click to restore it (which just re-ran
     * provisionPosDevice()). Fixed by refusing to actually delete a MAC's
     * RADIUS rows while any other feature still currently claims that same
     * MAC -- $exceptPosDeviceId/$exceptTrustedWifiDeviceId let
     * revokePosDevice()/revokeTrustedWifiDevice() exclude the very device
     * they're revoking access for (otherwise a device that's still active
     * right up until its own delete() call would block its own revoke).
     */
    public function revokeMacAccess(string $macAddress, ?int $exceptPosDeviceId = null, ?int $exceptTrustedWifiDeviceId = null): void
    {
        if ($this->macStillClaimedElsewhere($macAddress, $exceptPosDeviceId, $exceptTrustedWifiDeviceId)) {
            return;
        }

        DB::table('radcheck')->where('username', $macAddress)->delete();
        DB::table('radreply')->where('username', $macAddress)->delete();
        DB::table('radusergroup')->where('username', $macAddress)->delete();
    }

    /**
     * Widened from private (2026-12-13, direct live report: a scheduled
     * hotspot:sync-expired-hotspot run was repeatedly ripping out a
     * management-network device's own current, legitimate DHCP lease) --
     * RouterOsConnectionService::disconnectHotspotUser() matches purely by
     * MAC address across a router's entire /ip/hotspot/active and
     * /ip/dhcp-server/lease tables, with no awareness of whether that mac
     * is also a currently-active TrustedWifiDevice/PosDevice/other
     * Subscription, the exact same collision this guard already prevents
     * for the RADIUS-table side via revokeMacAccess() above. A mac whose
     * hotspot Subscription just expired but that's also a legitimate
     * Trusted Wi-Fi Device (or still has an active PosDevice/Subscription)
     * must never have its current session/lease torn down just because
     * the unrelated hotspot record expired -- see the console command's
     * own call site for the full reasoning.
     */
    public function macStillClaimedElsewhere(string $macAddress, ?int $exceptPosDeviceId = null, ?int $exceptTrustedWifiDeviceId = null): bool
    {
        $hasActiveSubscription = Subscription::query()
            ->where('mac_address', $macAddress)
            ->where('expires_at', '>', now())
            ->exists();

        if ($hasActiveSubscription) {
            return true;
        }

        $hasActivePosDevice = PosDevice::query()
            ->where('mac_address', $macAddress)
            ->when($exceptPosDeviceId, fn ($query) => $query->whereKeyNot($exceptPosDeviceId))
            ->get()
            ->contains(fn (PosDevice $device) => $device->isCurrentlyActive());

        if ($hasActivePosDevice) {
            return true;
        }

        return TrustedWifiDevice::query()
            ->where('mac_address', $macAddress)
            ->when($exceptTrustedWifiDeviceId, fn ($query) => $query->whereKeyNot($exceptTrustedWifiDeviceId))
            ->get()
            ->contains(fn (TrustedWifiDevice $device) => $device->isCurrentlyActive());
    }

    /**
     * Confirmed live 2026-09-23: this used to also write a second radcheck
     * row with attribute=Calling-Station-Id, on top of Cleartext-Password.
     * FreeRADIUS treats every radcheck row for a username as a check-item
     * the Access-Request must satisfy -- so that row wasn't just metadata,
     * it required the request's own Calling-Station-Id attribute (as
     * RouterOS actually sends it) to exactly match $macAddress too, a
     * format never verified against real hardware (unlike username, which
     * RouterOS's own radius-mac-format setting explicitly governs).
     * Confirmed live via RouterOS's hotspot log ("trying to log in by mac" /
     * "login failed: invalid username or password") and a direct radcheck
     * query showing the row was present with the expected value -- the
     * reject was real, not a missing-data issue, and removing this second
     * check-item is what fixed it. provisionTrustedWifiDevice() below
     * already uses the simpler, proven-working shape (Cleartext-Password
     * only) for the exact same MAC-as-username-and-password RADIUS MAC-auth
     * pattern, just for a different network -- this now matches it.
     */
    public function provisionPosDevice(PosDevice $device): void
    {
        $device->loadMissing('package');

        $groupName = $this->syncPackageProfile($device->package);
        $macAddress = $this->normalizeMacAddress($device->mac_address);

        DB::table('radcheck')->updateOrInsert(
            [
                'username' => $macAddress,
                'attribute' => 'Cleartext-Password',
            ],
            [
                'op' => ':=',
                'value' => self::POS_MAC_AUTH_PASSWORD,
            ]
        );

        DB::table('radusergroup')->updateOrInsert(
            ['username' => $macAddress],
            [
                'groupname' => $groupName,
                'priority' => 1,
            ]
        );

        $device->forceFill([
            'mac_address' => $macAddress,
            'last_provisioned_at' => now(),
        ])->save();
    }

    public function revokePosDevice(PosDevice $device): void
    {
        $this->revokeMacAccess($this->normalizeMacAddress($device->mac_address), exceptPosDeviceId: $device->id);
    }

    public function provisionTrustedWifiDevice(TrustedWifiDevice $device): void
    {
        $macAddress = $this->normalizeMacAddress($device->mac_address);

        DB::table('radcheck')->updateOrInsert(
            [
                'username' => $macAddress,
                'attribute' => 'Cleartext-Password',
            ],
            [
                'op' => ':=',
                'value' => self::TRUSTED_WIFI_MAC_AUTH_PASSWORD,
            ]
        );

        $device->forceFill([
            'mac_address' => $macAddress,
            'last_provisioned_at' => now(),
        ])->save();
    }

    public function revokeTrustedWifiDevice(TrustedWifiDevice $device): void
    {
        $this->revokeMacAccess($this->normalizeMacAddress($device->mac_address), exceptTrustedWifiDeviceId: $device->id);
    }

    public function provisionPppoeSubscriber(PppoeSubscriber $subscriber): void
    {
        $subscriber->loadMissing('package');

        $groupName = $this->syncPackageProfile($subscriber->package);

        DB::table('radcheck')->updateOrInsert(
            [
                'username' => $subscriber->username,
                'attribute' => 'Cleartext-Password',
            ],
            [
                'op' => ':=',
                'value' => $subscriber->password,
            ]
        );

        DB::table('radusergroup')->updateOrInsert(
            ['username' => $subscriber->username],
            [
                'groupname' => $groupName,
                'priority' => 1,
            ]
        );

        $subscriber->forceFill(['last_provisioned_at' => now()])->save();
    }

    public function revokePppoeSubscriber(PppoeSubscriber $subscriber): void
    {
        DB::table('radcheck')->where('username', $subscriber->username)->delete();
        DB::table('radreply')->where('username', $subscriber->username)->delete();
        DB::table('radusergroup')->where('username', $subscriber->username)->delete();
    }

    private function upsertGroupReply(string $groupName, string $attribute, string $value): void
    {
        DB::table('radgroupreply')->updateOrInsert(
            [
                'groupname' => $groupName,
                'attribute' => $attribute,
            ],
            [
                'op' => ':=',
                'value' => $value,
            ]
        );
    }

    private function makeGroupName(Package $package): string
    {
        $package->loadMissing('shop');

        return Str::of("tenant_{$package->shop->tenant_id}_shop_{$package->shop_id}_{$package->name}")
            ->lower()
            ->replaceMatches('/[^a-z0-9]+/', '_')
            ->trim('_')
            ->limit(64, '')
            ->toString();
    }

    private function splitBytesForMikroTikLimit(int $bytes): array
    {
        $gigaword = 4294967296;

        return [
            $bytes % $gigaword,
            intdiv($bytes, $gigaword),
        ];
    }

    public function normalizeMacAddress(string $macAddress): string
    {
        $hex = Str::of($macAddress)
            ->upper()
            ->replaceMatches('/[^A-F0-9]/', '')
            ->toString();

        return collect(str_split($hex, 2))->take(6)->implode(':');
    }
}
