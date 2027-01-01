<?php

namespace App\Services;

use App\Models\PppoeSubscriber;
use App\Models\Router;
use App\Models\TrustedWifiDevice;
use App\Support\ContentFilter;
use App\Support\PaymentGatewayCatalog;
use App\Support\RouterPortLayout;

class MikroTikProvisioningService
{
    public function infrastructureProfiles(): array
    {
        return [
            'starlink_plaza' => [
                'name' => 'Starlink plaza / high concurrency',
                'summary' => 'RB5009-style core with VLANs, POS network, PCQ fairness, and realtime voice/video protection.',
                'capacity' => '100-500+ users with additional APs and WAN links',
            ],
            'small_hotspot' => [
                'name' => 'Small hotspot',
                'summary' => 'Simpler VLAN hotspot layout for cafes, small offices, and single-shop deployments.',
                'capacity' => '20-100 users',
            ],
            'pppoe_isp' => [
                'name' => 'PPPoE ISP access',
                'summary' => 'Subscriber VLAN and PPPoE server foundation for CPE-based customers.',
                'capacity' => 'Fixed subscribers with package bandwidth from RADIUS',
            ],
        ];
    }

    /**
     * The minimum a brand-new router needs pasted by hand: WireGuard
     * connectivity plus the RouterOS API user. Everything else (RADIUS
     * client, hotspot/PPPoE profiles, walled-garden, etc.) can then be
     * pushed live via RouterOsConnectionService::provisionHotspot()/
     * provisionPppoe() once this has run and the router is reachable over
     * the API -- there's no way to reach the API before this runs, since
     * the API user itself is created by these lines.
     */
    /**
     * Confirmed live 2026-09-21: this never set up WAN/internet access at all --
     * on a genuinely fresh/reset router (no default bridge or DHCP client left
     * over from the factory config) neither WireGuard nor ZeroTier had any path
     * out, so a router pasted with just this script alone could never actually
     * reach the Pi or ZeroTier's own root servers. Fixed by getting wan1 online
     * first, exactly the way generateFreshInfrastructureScript() already does,
     * mirrored here since bootstrap is meant to stand entirely on its own on a
     * blank router rather than assume the full script runs afterward -- DNS
     * included, not just the DHCP client/default route: `use-peer-dns=no` alone
     * leaves the router with no DNS at all, which matters for real whenever
     * services.wireguard.endpoint_host is a DDNS hostname rather than a raw IP
     * (a live report caught this missing the same day, right after the first
     * fix). The interface-list creation is guarded idempotently (unlike the
     * full script's unguarded version) since a router that gets the full script
     * pasted after this would otherwise hit a duplicate-list error re-running
     * it. Masquerade is deliberately NOT added here -- it only rewrites traffic
     * the router forwards on behalf of something else (LAN/hotspot clients),
     * and bootstrap has no client networks configured yet; every packet
     * bootstrap's own tunnels send already originates from the router itself.
     */
    public function generateBootstrapScript(Router $router, string $profile = 'starlink_plaza'): string
    {
        $settings = $this->provisioningSettings($router, $profile);
        $nasIdentifier = $router->nas_identifier;
        $wan1 = $settings['wan1'];
        $tunnelLines = implode("\n", array_merge($this->wireguardProvisioningLines($router), $this->zeroTierLines($router)));
        // Never disable the factory admin account here: the phone pushes this
        // script over REST logged in AS admin, so disabling it mid-run kills
        // that session ("Session closed", confirmed live 2026-12-30 on an
        // RB951Ui). Fresh Infrastructure Script disables it later, running
        // as mmsradius-api.
        $apiUserLines = implode("\n", $this->apiUserProvisioningLines($router, disableFactoryAdmin: false));
        $firewallLines = implode("\n", $this->bootstrapFirewallLines($router));

        return <<<SCRIPT
:global wan1 "{$wan1}"
/system identity set name="{$nasIdentifier}"
/ip dns set allow-remote-requests=yes servers=1.1.1.1,8.8.8.8
:if ([:len [/interface list find name=WAN]] = 0) do={ /interface list add name=WAN comment="Internet uplinks such as Starlink" }
:if ([:len [/interface list member find list=WAN interface=\$wan1]] = 0) do={ /interface list member add list=WAN interface=\$wan1 }
/ip dhcp-client remove [find interface=\$wan1]
/ip dhcp-client add interface=\$wan1 add-default-route=yes use-peer-dns=no disabled=no comment="Get WAN IP/default route so the tunnel below can actually dial out"
{$tunnelLines}
{$apiUserLines}
{$firewallLines}
SCRIPT;
    }

    /**
     * Confirmed live 2026-11-14, from the first real zero-touch-via-
     * ZeroTier router provisioned end to end: the ZeroTier interface
     * showed genuinely authorized (STATUS: OK) and had its address
     * correctly bound, yet the backend's RouterOS API connection still
     * timed out. Root cause: generateBootstrapScript() never touches
     * /ip firewall filter at all -- that's generateFreshInfrastructureScript()'s
     * job, which already has the right accept rules for wg-saas/zerotier1
     * (see its own docblock), but which the zero-touch flow never pushes
     * at all (it's a separate, super_admin-only "Push via API" action, not
     * part of hotspot:auto-provision-routers). A router straight off a
     * normal RouterOS reset (i.e. NOT `no-defaults=yes`) still has
     * MikroTik's own factory "defconf" firewall active -- confirmed live
     * directly via `/ip firewall filter print` on the test router -- whose
     * standard input chain ends in `action=drop in-interface-list=!LAN`. A
     * newly-created tunnel interface is never a member of "LAN", so every
     * inbound connection to it (including this app's own RouterOS API
     * dial) was silently dropped, producing exactly a timeout rather than
     * a refusal.
     *
     * A first version of this fix added the accept rule and then ran
     * `move ... destination=0` to force it to the very front -- also
     * confirmed live, this fails outright ("cannot move builtin") whenever
     * a fasttrack-connection rule exists anywhere in the filter table
     * (which defconf's own forward chain always has): RouterOS
     * auto-generates a non-removable, non-movable dynamic "fasttrack
     * counter" rule that permanently occupies position 0 in that case, so
     * nothing can ever be moved to or before it. Targeting the *specific*
     * known defconf drop rule directly with `place-before=` sidesteps
     * that, but a second attempt matching on `action=drop
     * in-interface-list=!LAN` also failed live with "no such item" even
     * though that rule genuinely exists and `print` shows it with exactly
     * those properties -- RouterOS's `find` apparently can't match a
     * negated interface-list property ("!LAN") as a literal string the
     * way `print` displays it. Matching on the rule's own `comment`
     * instead (confirmed live to work: "defconf: drop all not coming from
     * LAN", MikroTik's own fixed defconf wording) sidesteps that too. A
     * router with no such rule (e.g. a "no-defaults=yes" reset, or
     * defconf's own rule already removed/renamed some other way) just
     * appends normally instead, which is already correct there since
     * nothing exists to block it in the first place. Deliberately not
     * scoped more narrowly than "accept everything on this interface"
     * (e.g. just the API port) -- a tunnel interface this app creates has
     * no other legitimate inbound traffic to worry about restricting
     * further here.
     *
     * A FOURTH issue, confirmed live 2026-12-10 on a real L009 board:
     * `:local` on the variable below is the bug -- every other variable in
     * this app's generated scripts uses `:global`, and this was the one
     * place that didn't. Bootstrap Script is delivered by pasting it
     * directly into Winbox's interactive terminal (unlike Fresh
     * Infrastructure Script, normally pushed as one atomic
     * `/system script run` object via "Push via API"), and a `:local`
     * variable does not reliably survive from one pasted line to the next
     * in that interactive-console context -- confirmed directly with a
     * two-line live test (`:local testVar "hello"` then, as a separate
     * line, `:put $testVar`), which printed nothing. By the time the
     * `:if ([:len $mmsZeroTouchLanDrop] > 0)` line ran, the variable had
     * already gone empty, silently taking the `else` branch (a plain
     * append, no `place-before` at all) every single time -- which is
     * exactly why the accept rule kept landing at the END of the filter
     * list, after the defconf drop, rather than before it: every inbound
     * connection over the tunnel (including this app's own RouterOS API
     * dial) was silently dropped by that earlier catch-all rule, producing
     * a connection timeout even though `wg show` confirmed the WireGuard
     * tunnel itself was healthy and ping worked fine (ICMP has its own
     * earlier defconf accept rule, ahead of the catch-all drop).
     *
     * @return list<string>
     */
    private function bootstrapFirewallLines(Router $router): array
    {
        $tunnelInterfaces = array_filter([
            $this->includesWireguard($router) ? ['wg-saas', 'wg'] : null,
            $this->includesZeroTier($router) ? ['zerotier1', 'zt'] : null,
        ]);

        if ($tunnelInterfaces === []) {
            return [];
        }

        $lines = [
            ':global mmsZeroTouchLanDrop [/ip firewall filter find comment="defconf: drop all not coming from LAN"]',
        ];

        foreach ($tunnelInterfaces as [$interface, $shortName]) {
            $comment = 'mms-zero-touch-'.$shortName.'-accept';
            $addRule = '/ip firewall filter add chain=input in-interface='.$interface.' action=accept comment="'.$comment.'"';
            // Skipped when the rule is already there (a repeat setup on a
            // router that wasn't reset added it twice, 2026-12-30).
            $lines[] = ':if ([:len [/ip firewall filter find comment="'.$comment.'"]] = 0) do={ '
                .':if ([:len $mmsZeroTouchLanDrop] > 0) do={ '.$addRule.' place-before=$mmsZeroTouchLanDrop } else={ '.$addRule.' } }';
        }

        return $lines;
    }

    public function generateScript(Router $router): string
    {
        $router->loadMissing('shop');

        $nasIdentifier = $router->nas_identifier;
        $tunnelLines = implode("\n", array_merge($this->wireguardProvisioningLines($router), $this->zeroTierLines($router)));
        $apiUserLines = implode("\n", $this->apiUserProvisioningLines($router));
        $radiusLines = implode("\n", $this->radiusClientLines($router));
        $portalUrl = $this->portalUrl();
        $portalHost = parse_url($portalUrl, PHP_URL_HOST) ?: config('services.mikrotik.hotspot_dns_name');
        $hotspotDnsName = config('services.mikrotik.hotspot_dns_name');
        $walledGardenLines = implode("\n", $this->walledGardenLines($router, $portalHost));
        $htmlDirectory = $this->hotspotLoginDirectory($router);

        return <<<SCRIPT
/system identity set name="{$nasIdentifier}"
{$tunnelLines}
{$apiUserLines}
{$radiusLines}
/ip hotspot profile add name=saas-prof use-radius=yes login-by=http-pap,http-chap,cookie,mac-cookie html-directory={$htmlDirectory} dns-name={$hotspotDnsName}
/ip hotspot profile set saas-prof radius-accounting=yes
# Points any existing hotspot server at this profile. If none exists yet, this is a no-op --
# run "/ip hotspot setup" first (or select saas-prof as its profile), then re-run this line.
/ip hotspot set [find] profile=saas-prof
{$walledGardenLines}
SCRIPT;
    }

    /**
     * Confirmed live 2026-09-21 originally, and again 2026-09-23 from a
     * router (bebeji-router01) where enable_pos was flipped on *after* Fresh
     * Infrastructure Script had already been applied once: since that script
     * is explicitly not safe to re-run (duplicates everything else already
     * there), a router in that state had no VLAN/pool/DHCP for POS at all,
     * and this script's own `/ip hotspot add ... interface=vlan-pos` line
     * failed outright with "input does not match any value of interface" --
     * confirmed only recoverable by hand-deriving and pasting the missing
     * pieces individually. Fixed by making this script fully self-sufficient
     * -- it now creates the VLAN interface, virtual POS Wi-Fi (when built-in
     * Wi-Fi is enabled), any extra untagged POS ports, the bridge-vlan entry,
     * and the IP/pool/DHCP objects itself, duplicating the equivalent lines
     * in generateFreshInfrastructureScript()'s own POS section rather than
     * extracting a shared helper -- refactoring that heavily-tested method
     * carried more risk than the duplication does, and this codebase already
     * accepts this same tradeoff elsewhere (see the walled-garden-host note
     * in CLAUDE.md: "has to go in both places, they're not one shared source
     * of truth"). Like Fresh Infrastructure Script itself, this is NOT
     * idempotent -- do not paste it twice on a router that already has these
     * objects (e.g. one whose Fresh Infrastructure Script already included
     * POS), or it will create duplicates. Deliberately still does NOT add
     * its own `/radius` client line, unlike generateScript()/
     * generatePppoeScript() -- POS's hotspot server uses the "hotspot"
     * RADIUS service, which generateScript()'s own line (or the Bootstrap/
     * Fresh Infrastructure scripts) already covers, and RouterOS doesn't
     * dedupe `/radius add` entries on its own.
     */
    public function generatePosScript(Router $router, string $profile = 'starlink_plaza'): string
    {
        $nasIdentifier = $router->nas_identifier;
        $tunnelLines = implode("\n", array_merge($this->wireguardProvisioningLines($router), $this->zeroTierLines($router)));
        $apiUserLines = implode("\n", $this->apiUserProvisioningLines($router));
        $settings = $this->provisioningSettings($router, $profile);
        $lanBridgeName = 'bridge-lan';
        // array_filter (2026-12-13, skip_vlan_trunk) stops a blank
        // trunkPortsCsv() from leaving a trailing comma in "tagged=" --
        // the bridge itself still has to be a tagged member of every VLAN
        // (that's what lets the L3 VLAN interface/IP exist at all), only
        // the physical trunk port's own tagged membership is optional.
        $taggedPorts = implode(',', array_filter([$lanBridgeName, $this->trunkPortsCsv($settings)]));
        $enableBuiltinWifi = (bool) $settings['enable_builtin_wifi'];
        $extraPosPorts = $this->extraPortInterfaces($settings, 'extra_pos_ports');

        $wifiLines = $enableBuiltinWifi ? [
            $this->wifiSecurityAdd($settings, 'mms-pos-sec', $settings['pos_wifi_password']),
            $this->wifiConfigurationAdd($settings, 'mms-pos-cfg', $settings['pos_ssid'], 'mms-pos-sec'),
            $this->virtualWifiAdd($settings, 'wifi-pos', $settings['builtin_wifi_interface'], 'mms-pos-cfg', $settings['pos_ssid'], 'mms-pos-sec'),
            '/interface bridge port add bridge='.$lanBridgeName.' interface=wifi-pos pvid='.$settings['pos_vlan'].' comment="Virtual POS Wi-Fi for terminal testing"',
        ] : [];

        $extraPortLines = array_map(
            fn (string $port): string => '/interface bridge port add bridge='.$lanBridgeName.' interface='.$port.' pvid='.$settings['pos_vlan'].' comment="Extra POS access port"',
            $extraPosPorts
        );

        $untaggedMembers = implode(',', array_filter([$enableBuiltinWifi ? 'wifi-pos' : null, ...$extraPosPorts]));
        $bridgeVlanLine = $untaggedMembers !== ''
            ? '/interface bridge vlan add bridge='.$lanBridgeName.' tagged='.$taggedPorts.' untagged='.$untaggedMembers.' vlan-ids='.$settings['pos_vlan']
            : '/interface bridge vlan add bridge='.$lanBridgeName.' tagged='.$taggedPorts.' vlan-ids='.$settings['pos_vlan'];

        $infraLines = implode("\n", array_merge(
            ['/interface vlan add interface='.$lanBridgeName.' name=vlan-pos vlan-id='.$settings['pos_vlan']],
            $wifiLines,
            $extraPortLines,
            [$bridgeVlanLine],
            [
                '/ip address add address='.$settings['pos_gateway'].' interface=vlan-pos comment="POS SSID VLAN, registered devices, no shared customer password"',
                '/ip pool add name=pool-pos ranges='.$settings['pos_pool'],
                '/ip dhcp-server add name=dhcp-pos interface=vlan-pos address-pool=pool-pos lease-time=12h disabled=no',
                '/ip dhcp-server network add address='.$settings['pos_network'].' gateway='.str($settings['pos_gateway'])->before('/').' dns-server='.str($settings['pos_gateway'])->before('/'),
            ]
        ));
        $macAuthPassword = $this->quote(RadiusProvisioningService::POS_MAC_AUTH_PASSWORD);

        return <<<SCRIPT
/system identity set name="{$nasIdentifier}"
{$tunnelLines}
{$apiUserLines}
# Creates the POS VLAN/Wi-Fi/ports/addressing -- NOT idempotent, same as the
# Fresh Infrastructure Script itself. Do not paste this twice, or if this
# router's Fresh Infrastructure Script has already included POS (enable_pos
# was already on when it was last generated/applied).
{$infraLines}
# Requires a RADIUS client for the "hotspot" service already added (Hotspot
# Script tab, or the Bootstrap/Fresh Infrastructure scripts) -- POS shares
# that RADIUS client, so this script does not add a second one.
# mac-auth-password is set explicitly rather than left blank -- confirmed
# live 2026-09-23 that RouterOS's own "defaults to the client's MAC" blank
# behavior doesn't actually send a CHAP-hashable password matching the MAC
# in radcheck, rejecting every MAC-auth attempt. This fixed value matches
# what RadiusProvisioningService::provisionPosDevice() now stores as every
# POS device's Cleartext-Password -- not a meaningful secret, since the MAC
# (the username) is what actually identifies the device.
/ip hotspot profile add name=mms-pos-profile use-radius=yes login-by=mac mac-auth-password="{$macAuthPassword}" html-directory=flash/pos radius-accounting=yes
/ip hotspot add name=mms-pos interface=vlan-pos address-pool=pool-pos profile=mms-pos-profile disabled=no
# Best-effort firewall rules -- the input-chain accept is placed before this
# router's own WAN-only catch-all input drop rule if one exists (confirmed
# live 2026-09-23 this is required: RouterOS evaluates filter rules in list
# order, and a plain `add` appends to the end, after that catch-all, where it
# would never be reached). Not yet confirmed this `place-before=[find ...]`
# syntax behaves safely on a router with no such catch-all rule at all.
/ip firewall address-list add list=mms-pos-subnets address={$settings['pos_network']}
/ip firewall filter add chain=input in-interface=vlan-pos protocol=tcp dst-port=80,443,64872-64875 action=accept comment="Allow POS MAC-auth hotspot services" place-before=[find action=drop in-interface-list=!WAN]
/ip firewall filter add chain=forward src-address={$settings['pos_network']} dst-address=10.0.0.0/8 action=drop comment="POS cannot reach private client/management networks"
SCRIPT;
    }

    /**
     * The "pure LAN" port (2026-11-06, direct request): a plain routed
     * network for other routers/devices to plug directly into -- open and
     * plug-and-go (no MAC registration, no captive portal, unlike POS/Staff),
     * trusted because it's a physical cable into a dedicated port/VLAN.
     * Each connected device is throttled INDEPENDENTLY to the same cap via a
     * PCQ (Per-Connection Queue) targeting the whole LAN subnet -- MikroTik's
     * own documented "limit each user on a shared network" pattern, not
     * something invented for this app: pcq-rate on each of the two queue
     * types (one classified by src-address for upload, one by dst-address
     * for download) is the per-device ceiling, so three downstream routers
     * each get up to the configured rate independently rather than splitting
     * one shared pipe three ways.
     *
     * Mirrors generatePosScript()'s self-sufficiency and NOT-idempotent
     * caveats exactly, minus everything POS needs that LAN doesn't: no
     * RADIUS client, no hotspot profile/server, no MAC-auth, no virtual
     * Wi-Fi SSID (wired-only, like PPPoE) -- this is plain DHCP + routed
     * internet access with a bandwidth cap, nothing else.
     */
    public function generateLanScript(Router $router, string $profile = 'starlink_plaza'): string
    {
        $nasIdentifier = $router->nas_identifier;
        $tunnelLines = implode("\n", array_merge($this->wireguardProvisioningLines($router), $this->zeroTierLines($router)));
        $apiUserLines = implode("\n", $this->apiUserProvisioningLines($router));
        $settings = $this->provisioningSettings($router, $profile);
        $lanBridgeName = 'bridge-lan';
        // array_filter (2026-12-13, skip_vlan_trunk) stops a blank
        // trunkPortsCsv() from leaving a trailing comma in "tagged=" --
        // the bridge itself still has to be a tagged member of every VLAN
        // (that's what lets the L3 VLAN interface/IP exist at all), only
        // the physical trunk port's own tagged membership is optional.
        $taggedPorts = implode(',', array_filter([$lanBridgeName, $this->trunkPortsCsv($settings)]));
        $extraLanPorts = $this->extraPortInterfaces($settings, 'extra_lan_ports');

        $extraPortLines = array_map(
            fn (string $port): string => '/interface bridge port add bridge='.$lanBridgeName.' interface='.$port.' pvid='.$settings['lan_vlan'].' comment="Extra LAN access port"',
            $extraLanPorts
        );

        $bridgeVlanLine = $extraLanPorts !== []
            ? '/interface bridge vlan add bridge='.$lanBridgeName.' tagged='.$taggedPorts.' untagged='.implode(',', $extraLanPorts).' vlan-ids='.$settings['lan_vlan']
            : '/interface bridge vlan add bridge='.$lanBridgeName.' tagged='.$taggedPorts.' vlan-ids='.$settings['lan_vlan'];

        $infraLines = implode("\n", array_merge(
            ['/interface vlan add interface='.$lanBridgeName.' name=vlan-lan vlan-id='.$settings['lan_vlan']],
            $extraPortLines,
            [$bridgeVlanLine],
            [
                '/ip address add address='.$settings['lan_gateway'].' interface=vlan-lan comment="Routed LAN -- other routers/devices plug in here for shared, throttled internet access"',
                '/ip pool add name=pool-lan ranges='.$settings['lan_pool'],
                '/ip dhcp-server add name=dhcp-lan interface=vlan-lan address-pool=pool-lan lease-time=12h disabled=no',
                '/ip dhcp-server network add address='.$settings['lan_network'].' gateway='.str($settings['lan_gateway'])->before('/').' dns-server='.str($settings['lan_gateway'])->before('/'),
            ]
        ));

        return <<<SCRIPT
/system identity set name="{$nasIdentifier}"
{$tunnelLines}
{$apiUserLines}
# Creates the LAN VLAN/ports/addressing -- NOT idempotent, same as the Fresh
# Infrastructure Script itself. Do not paste this twice, or if this router's
# Fresh Infrastructure Script has already included the LAN port (enable_lan
# was already on when it was last generated/applied).
{$infraLines}
# PCQ caps each connected device independently to the rate below -- e.g.
# three downstream routers each get up to {$settings['lan_download_limit']}/{$settings['lan_upload_limit']},
# not one shared pipe split three ways. This is MikroTik's own documented
# "limit each user on a shared network" pattern (queue type=pcq, classified
# by src/dst address), not something invented for this app.
/queue type add name=lan-pcq-download kind=pcq pcq-rate={$settings['lan_download_limit']} pcq-classifier=dst-address
/queue type add name=lan-pcq-upload kind=pcq pcq-rate={$settings['lan_upload_limit']} pcq-classifier=src-address
/queue simple add name=mms-lan-throttle target={$settings['lan_network']} queue=lan-pcq-upload/lan-pcq-download comment="Per-device bandwidth cap for the routed LAN port"
# Open/plug-and-go by design -- no RADIUS, no MAC-auth, no login page.
# Trusted because it's a physical cable into a dedicated port/VLAN.
/ip firewall address-list add list=mms-lan-subnets address={$settings['lan_network']}
/ip firewall filter add chain=forward src-address={$settings['lan_network']} dst-address=192.168.0.0/16 action=drop comment="LAN clients cannot reach private management/hotspot/staff/POS networks"
SCRIPT;
    }

    /**
     * Mirrors generatePosScript()'s self-sufficiency reasoning, for the same
     * reason: enable_staff can be flipped on after Fresh Infrastructure
     * Script was last applied, leaving vlan-staff/pool-staff/dhcp-staff
     * missing entirely. Management is treated differently, deliberately --
     * vlan-mgmt/pool-mgmt/dhcp-mgmt (and its own extra untagged ports) are
     * core infrastructure Fresh Infrastructure Script always creates
     * unconditionally (the Pi itself needs an address on that VLAN
     * regardless of wireless), so re-creating any of that here on the
     * common, already-provisioned case would just fail noisily for no
     * benefit or create genuine duplicates.
     *
     * Confirmed live 2026-09-23: this used to gate the ENTIRE method behind
     * enable_builtin_wifi, returning only an explanatory comment when a
     * router had no built-in Wi-Fi radio -- even though an admin had
     * legitimately configured an extra Staff access port specifically to
     * test with a wired device or external AP bridged into vlan-staff.
     * Unlike POS, whose VLAN/addressing/MAC-auth hotspot were always
     * self-sufficient regardless of wireless, Staff's entire section was
     * wrongly treated as wireless-only. Fixed to match POS's shape exactly:
     * the VLAN/addressing/extra-ports/MAC-auth hotspot below are now always
     * created whenever enable_staff is on, with ONLY the virtual Wi-Fi SSID
     * itself (security/configuration/interface/bridge port) staying
     * conditional on enable_builtin_wifi, since that part is genuinely
     * wireless-specific. Management gets the same treatment for its own
     * MAC-auth hotspot, unconditionally -- its VLAN is core/always present,
     * so there's no reason its trusted-device enforcement should depend on
     * wireless either.
     *
     * The MAC-auth hotspot mechanism (mirroring POS's mms-pos-profile/
     * mms-pos exactly, just bound to vlan-staff/vlan-mgmt) is what actually
     * makes "with or without built-in Wi-Fi" meaningful here -- it works
     * whether a device reaches the VLAN via the router's own radio, an
     * external AP bridged into an extra access port, or a directly wired
     * connection, the same way POS's already does. The /interface wifi
     * access-list section stays wireless-radio-only by nature (RouterOS has
     * no equivalent for a wired port), so it's still skipped -- with an
     * explanatory note that the MAC-auth hotspot above is still enforcing
     * regardless -- when there's no built-in Wi-Fi. Not yet confirmed
     * against real hardware, in particular that adding a hotspot server on
     * vlan-mgmt doesn't interfere with the router's own Winbox/SSH/API
     * management access on that same VLAN -- verify before relying on this
     * in production, the same caution this codebase applies to other
     * freshly-added RouterOS behavior.
     *
     * The trailing access-list section is deliberately its own safely
     * re-pastable block (clears both SSIDs' existing entries, then rebuilds
     * from MMS Radius's current Trusted Wi-Fi Devices), unlike every other
     * section of this script and of generateFreshInfrastructureScript()
     * itself -- this is the section meant to be re-run every time a device
     * is registered, edited, or removed, so it can't carry the same
     * "NOT idempotent, do not paste twice" caveat the VLAN/Wi-Fi creation
     * sections above it do.
     */
    public function generateStaffScript(Router $router, string $profile = 'starlink_plaza'): string
    {
        $nasIdentifier = $router->nas_identifier;
        $settings = $this->provisioningSettings($router, $profile);
        $lanBridgeName = 'bridge-lan';
        // array_filter (2026-12-13, skip_vlan_trunk) stops a blank
        // trunkPortsCsv() from leaving a trailing comma in "tagged=" --
        // the bridge itself still has to be a tagged member of every VLAN
        // (that's what lets the L3 VLAN interface/IP exist at all), only
        // the physical trunk port's own tagged membership is optional.
        $taggedPorts = implode(',', array_filter([$lanBridgeName, $this->trunkPortsCsv($settings)]));
        $enableBuiltinWifi = (bool) $settings['enable_builtin_wifi'];
        $enableStaff = (bool) $settings['enable_staff'];
        $enableMgmtWifi = (bool) $settings['enable_mgmt_wifi'];
        $enableMgmtMacAuth = (bool) $settings['enable_mgmt_mac_auth'];

        $tunnelLines = implode("\n", array_merge($this->wireguardProvisioningLines($router), $this->zeroTierLines($router)));
        $apiUserLines = implode("\n", $this->apiUserProvisioningLines($router));

        $extraStaffPorts = $enableStaff ? $this->extraPortInterfaces($settings, 'extra_staff_ports') : [];
        $trustedWifiMacAuthPassword = $this->quote(RadiusProvisioningService::TRUSTED_WIFI_MAC_AUTH_PASSWORD);

        $staffWifiLines = ($enableStaff && $enableBuiltinWifi) ? [
            $this->wifiSecurityAdd($settings, 'mms-staff-sec', $settings['staff_wifi_password']),
            $this->wifiConfigurationAdd($settings, 'mms-staff-cfg', 'MMS Staff', 'mms-staff-sec'),
            $this->virtualWifiAdd($settings, 'wifi-staff', $settings['builtin_wifi_interface'], 'mms-staff-cfg', 'MMS Staff', 'mms-staff-sec'),
            '/interface bridge port add bridge='.$lanBridgeName.' interface=wifi-staff pvid='.$settings['staff_vlan'].' comment="Virtual staff/admin Wi-Fi"',
        ] : [];

        $staffExtraPortLines = array_map(
            fn (string $port): string => '/interface bridge port add bridge='.$lanBridgeName.' interface='.$port.' pvid='.$settings['staff_vlan'].' comment="Extra staff access port"',
            $extraStaffPorts
        );

        $staffUntaggedMembers = implode(',', array_filter([($enableStaff && $enableBuiltinWifi) ? 'wifi-staff' : null, ...$extraStaffPorts]));
        $staffBridgeVlanLine = $staffUntaggedMembers !== ''
            ? '/interface bridge vlan add bridge='.$lanBridgeName.' tagged='.$taggedPorts.' untagged='.$staffUntaggedMembers.' vlan-ids='.$settings['staff_vlan']
            : '/interface bridge vlan add bridge='.$lanBridgeName.' tagged='.$taggedPorts.' vlan-ids='.$settings['staff_vlan'];

        $staffSectionLines = $enableStaff ? array_merge(
            ['/interface vlan add interface='.$lanBridgeName.' name=vlan-staff vlan-id='.$settings['staff_vlan']],
            $staffWifiLines,
            $staffExtraPortLines,
            [$staffBridgeVlanLine],
            [
                '/ip address add address='.$settings['staff_gateway'].' interface=vlan-staff comment="Password staff/admin SSID VLAN"',
                '/ip pool add name=pool-staff ranges='.$settings['staff_pool'],
                '/ip dhcp-server add name=dhcp-staff interface=vlan-staff address-pool=pool-staff lease-time=8h disabled=no',
                '/ip dhcp-server network add address='.$settings['staff_network'].' gateway='.str($settings['staff_gateway'])->before('/').' dns-server='.str($settings['staff_gateway'])->before('/'),
                '# MAC-auth hotspot: only a MAC address registered as an active Trusted Wi-Fi',
                '# Device (network=staff) is granted access past this VLAN -- works whether the',
                '# device reaches vlan-staff via built-in Wi-Fi, an external AP bridged into an',
                '# extra staff port, or a directly wired connection, the same way POS already',
                '# works with or without wireless. mac-auth-password is explicit, not left blank,',
                '# for the same reason POS needs it (RouterOS\'s "defaults to the client\'s MAC"',
                '# blank behavior does not send a CHAP-hashable password matching the MAC).',
                '/ip hotspot profile add name=mms-staff-profile use-radius=yes login-by=mac mac-auth-password="'.$trustedWifiMacAuthPassword.'" html-directory=flash/staff radius-accounting=yes',
                '/ip hotspot add name=mms-staff interface=vlan-staff address-pool=pool-staff profile=mms-staff-profile disabled=no',
                '/ip firewall filter add chain=input in-interface=vlan-staff protocol=tcp dst-port=80,443,64872-64875 action=accept comment="Allow Staff MAC-auth hotspot services" place-before=[find action=drop in-interface-list=!WAN]',
            ]
        ) : ['# Staff VLAN/SSID is disabled for this router profile.'];
        $staffSection = implode("\n", $staffSectionLines);

        $mgmtWifiLines = ($enableMgmtWifi && $enableBuiltinWifi) ? [
            $this->wifiSecurityAdd($settings, 'mms-mgmt-sec', $settings['mgmt_wifi_password']),
            $this->wifiConfigurationAdd($settings, 'mms-mgmt-cfg', $settings['mgmt_wifi_ssid'] ?? 'MMS Mgmt', 'mms-mgmt-sec'),
            $this->virtualWifiAdd($settings, 'wifi-mgmt', $settings['builtin_wifi_interface'], 'mms-mgmt-cfg', $settings['mgmt_wifi_ssid'] ?? 'MMS Mgmt', 'mms-mgmt-sec'),
            '/interface bridge port add bridge='.$lanBridgeName.' interface=wifi-mgmt pvid='.$settings['mgmt_vlan'].' comment="Virtual management Wi-Fi for lab testing"',
        ] : ['# Management Wi-Fi SSID is disabled for this router profile (Network plan\'s "Enable management Wi-Fi").'];

        // Confirmed live 2026-09-24: this used to be unconditional (bound to
        // vlan-mgmt regardless of any toggle), which turned out to be a real
        // problem -- an admin plugging a laptop into a wired mgmt access
        // port for a quick test lost general internet access outright,
        // since RouterOS's hotspot subsystem intercepts traffic from ANY
        // unauthenticated client on an interface with an active hotspot
        // server, and the laptop's MAC was never registered under Trusted
        // Wi-Fi Devices. Unlike Staff (a network that's meaningless without
        // its own MAC-auth enforcement, since that's the whole reason a
        // separate Staff SSID/VLAN exists), Management is core
        // infrastructure every router already has before this feature
        // existed -- forcing MAC-auth on it by default risks locking out
        // the Pi's own port (pi_port) if its MAC is ever missing/out of
        // sync, which would sever the tunnel this whole app depends on with
        // no remote way to fix it. enable_mgmt_mac_auth (default false) now
        // gates this deliberately, matching the same opt-in shape
        // route_lan_through_tunnel already uses for another mgmt-network
        // behavior change.
        $mgmtHotspotLines = $enableMgmtMacAuth ? [
            '# MAC-auth hotspot for the management VLAN -- same mechanism as Staff above,',
            '# scoped to network=mgmt Trusted Wi-Fi Devices. Management VLAN/addressing is',
            '# core infrastructure created unconditionally elsewhere, so only the MAC-auth',
            '# hotspot itself is added here, not the VLAN.',
            '/ip hotspot profile add name=mms-mgmt-profile use-radius=yes login-by=mac mac-auth-password="'.$trustedWifiMacAuthPassword.'" html-directory=flash/mgmt radius-accounting=yes',
            '/ip hotspot add name=mms-mgmt interface=vlan-mgmt address-pool=pool-mgmt profile=mms-mgmt-profile disabled=no',
            '/ip firewall filter add chain=input in-interface=vlan-mgmt protocol=tcp dst-port=80,443,64872-64875 action=accept comment="Allow Management MAC-auth hotspot services" place-before=[find action=drop in-interface-list=!WAN]',
        ] : [
            '# Management MAC-auth hotspot is disabled for this router (Network plan\'s',
            '# "Enable management MAC-auth" toggle) -- devices on the management VLAN get',
            '# full access once they know the Wi-Fi password / have physical port access,',
            '# with no additional Trusted Wi-Fi Device registration required.',
        ];

        $mgmtSection = implode("\n", array_merge($mgmtWifiLines, $mgmtHotspotLines));

        $accessListLines = array_merge(
            ($enableStaff && $enableBuiltinWifi) ? $this->wifiAccessListLines($router, $settings, 'wifi-staff', 'MMS Staff', TrustedWifiDevice::NETWORK_STAFF) : [
                $enableStaff
                    ? '# No built-in Wi-Fi radio on this router, so there\'s no wifi access-list to manage for Staff -- the MAC-auth hotspot above is still enforcing regardless.'
                    : '# Staff SSID is disabled -- no access list to generate.',
            ],
            ($enableMgmtWifi && $enableBuiltinWifi && $enableMgmtMacAuth) ? $this->wifiAccessListLines($router, $settings, 'wifi-mgmt', 'MMS Mgmt', TrustedWifiDevice::NETWORK_MGMT) : [
                $enableMgmtMacAuth
                    ? '# No built-in Wi-Fi radio on this router, so there\'s no wifi access-list to manage for Management -- the MAC-auth hotspot above is still enforcing regardless.'
                    : '# Management MAC-auth is disabled for this router -- no access list to generate.',
            ]
        );
        $accessListSection = implode("\n", $accessListLines);
        $accessListMenu = $this->wirelessMenu($settings);

        return <<<SCRIPT
        /system identity set name="{$nasIdentifier}"
        {$tunnelLines}
        {$apiUserLines}
        # Requires a RADIUS client for the "hotspot" service already added (Hotspot
        # Script tab, or the Bootstrap/Fresh Infrastructure scripts) -- Staff/Management
        # share that RADIUS client, so this script does not add a second one.
        # Creates the Staff VLAN/Wi-Fi/ports/addressing/MAC-auth hotspot -- NOT
        # idempotent, same as the Fresh Infrastructure Script itself. Do not paste
        # this twice, or if this router's Fresh Infrastructure Script has already
        # included Staff (enable_staff was already on when it was last
        # generated/applied).
        {$staffSection}
        {$mgmtSection}
        # Re-run everything below any time a Trusted Wi-Fi Device is added, edited, or
        # removed to pick up the change -- clears and rebuilds each SSID's access list
        # from scratch, so unlike the sections above, re-pasting this part is safe.
        {$accessListMenu} access-list remove [find interface=wifi-staff]
        {$accessListMenu} access-list remove [find interface=wifi-mgmt]
        {$accessListSection}
        SCRIPT;
    }

    /**
     * Confirmed live 2026-09-23, following the same self-sufficiency gap
     * already fixed for POS and Staff: this used to assume
     * generateFreshInfrastructureScript()'s PPPoE section had already
     * created vlan-pppoe, meaning a router with enable_pppoe flipped on
     * after that script was last applied had nothing for the PPPoE server
     * to bind to. Fixed to match generatePosScript()'s shape -- the VLAN,
     * any extra untagged PPPoE access ports, and addressing are all created
     * here now, NOT idempotent, same "do not paste twice" caveat as POS/
     * Fresh Infrastructure Script.
     *
     * PPP assigns each subscriber's IP itself via IPCP, not DHCP -- there
     * was previously no pool/addressing mechanism for PPPoE clients at all
     * (`mms-pppoe-profile` set neither `local-address` nor
     * `remote-address`). `pool-pppoe` (a real `/ip pool`, not an
     * `/ip dhcp-server`, which PPPoE has no use for) is the actual "DHCP
     * equivalent" here, bound via the profile's `remote-address=`;
     * `local-address=` is that VLAN's own bare gateway IP, borrowed from
     * `pppoe_gateway`'s configured value -- confirmed live 2026-09-26 that
     * RouterOS's `local-address` property only accepts an IP address or an
     * `/ip pool` name, never a bare interface name the way an early version
     * of this line assumed (`local-address=vlan-pppoe` failed outright with
     * "input does not match any value of pool" / "invalid value for
     * argument address"). No firewall input-chain accept rule
     * is needed here the way POS's MAC-auth hotspot needs one -- PPPoE
     * discovery/session negotiation is Ethernet-level (EtherType
     * 0x8863/0x8864), never passes through `/ip firewall filter` (which
     * only sees IP packets) at all, so there's nothing to accept.
     */
    public function generatePppoeScript(Router $router, string $profile = 'starlink_plaza'): string
    {
        $nasIdentifier = $router->nas_identifier;
        $tunnelLines = implode("\n", array_merge($this->wireguardProvisioningLines($router), $this->zeroTierLines($router)));
        $apiUserLines = implode("\n", $this->apiUserProvisioningLines($router));
        $radiusLines = implode("\n", $this->radiusClientLines($router));
        $settings = $this->provisioningSettings($router, $profile);
        $lanBridgeName = 'bridge-lan';
        // array_filter (2026-12-13, skip_vlan_trunk) stops a blank
        // trunkPortsCsv() from leaving a trailing comma in "tagged=" --
        // the bridge itself still has to be a tagged member of every VLAN
        // (that's what lets the L3 VLAN interface/IP exist at all), only
        // the physical trunk port's own tagged membership is optional.
        $taggedPorts = implode(',', array_filter([$lanBridgeName, $this->trunkPortsCsv($settings)]));
        $extraPppoePorts = $this->extraPortInterfaces($settings, 'extra_pppoe_ports');
        $pppoeInterface = 'vlan-pppoe';
        $pppoeLocalAddress = (string) str($settings['pppoe_gateway'])->before('/');

        $extraPortLines = array_map(
            fn (string $port): string => '/interface bridge port add bridge='.$lanBridgeName.' interface='.$port.' pvid='.$settings['pppoe_vlan'].' comment="Extra PPPoE access port"',
            $extraPppoePorts
        );

        $bridgeVlanLine = $extraPppoePorts !== []
            ? '/interface bridge vlan add bridge='.$lanBridgeName.' tagged='.$taggedPorts.' untagged='.implode(',', $extraPppoePorts).' vlan-ids='.$settings['pppoe_vlan']
            : '/interface bridge vlan add bridge='.$lanBridgeName.' tagged='.$taggedPorts.' vlan-ids='.$settings['pppoe_vlan'];

        $infraLines = implode("\n", array_merge(
            ['/interface vlan add interface='.$lanBridgeName.' name='.$pppoeInterface.' vlan-id='.$settings['pppoe_vlan']],
            $extraPortLines,
            [$bridgeVlanLine],
            [
                '/ip address add address='.$settings['pppoe_gateway'].' interface='.$pppoeInterface.' comment="Optional PPPoE/CPE VLAN"',
                '/ip pool add name=pool-pppoe ranges='.$settings['pppoe_pool'],
            ]
        ));

        return <<<SCRIPT
        /system identity set name="{$nasIdentifier}"
        {$tunnelLines}
        {$apiUserLines}
        {$radiusLines}
        # Creates the PPPoE VLAN/ports/addressing -- NOT idempotent, same as the
        # Fresh Infrastructure Script itself. Do not paste this twice, or if this
        # router's Fresh Infrastructure Script has already included PPPoE
        # (enable_pppoe was already on when it was last generated/applied).
        {$infraLines}
        /ppp aaa set use-radius=yes accounting=yes interim-update=5m
        # PPPoE bandwidth is controlled by MMS Radius packages through Mikrotik-Rate-Limit.
        # Keep this profile generic; do not hard-code rate-limit here unless you want a
        # router-side override. remote-address hands each PPP session an IP from
        # pool-pppoe (PPP's own IPCP addressing, not DHCP); local-address is
        # {$pppoeInterface}'s own bare gateway IP (RouterOS's local-address
        # property only accepts an IP address or pool name, never an
        # interface name -- confirmed live 2026-09-26, "input does not match
        # any value of pool" / "invalid value for argument address").
        /ppp profile add name=mms-pppoe-profile only-one=yes change-tcp-mss=yes local-address={$pppoeLocalAddress} remote-address=pool-pppoe
        /interface pppoe-server server add interface={$pppoeInterface} service-name=mms-radius default-profile=mms-pppoe-profile authentication=pap,chap,mschap1,mschap2 disabled=no
        SCRIPT;
    }

    /**
     * $trunkPort's bridge port is added with `frame-types=admit-only-vlan-tagged`
     * -- confirmed live 2026-09-19: without this, RouterOS still accepts
     * untagged frames on the port (via its default PVID=1, since nothing
     * else was ever set), and `vlan-filtering=yes` auto-creates a dynamic
     * VLAN 1 entry to keep that legal rather than rejecting it outright.
     * The trunk port is meant to carry ONLY tagged VLAN traffic from an
     * external AP/switch -- if that device's own VLAN config isn't actually
     * applied yet (a very real failure mode while bootstrapping a switch,
     * confirmed live), its still-untagged traffic would otherwise silently
     * land on VLAN 1 (which has no DHCP server, no L3 interface, nothing)
     * instead of being cleanly and visibly dropped, making "is my switch
     * sending tagged traffic yet?" much harder to diagnose than it needs to
     * be. This property makes RouterOS drop untagged frames on this port
     * outright, which is the actually-correct behavior for a pure trunk.
     */
    public function generateFreshInfrastructureScript(Router $router, string $profile = 'starlink_plaza'): string
    {
        $router->loadMissing('shop.tenant');

        $settings = $this->provisioningSettings($router, $profile);
        $profile = $settings['profile'];
        $portHygieneLines = $this->portHygieneLines($settings);
        $routerIdentity = $this->quote($router->nas_identifier);
        $wgEndpoint = $this->wireguardEndpoint($router);
        $wgEndpointHost = $wgEndpoint['host'];
        $wgEndpointPort = $wgEndpoint['port'];
        $wgEndpointSource = $wgEndpoint['source'];
        $wgPublicKey = $this->quote(config('services.wireguard.public_key'));
        $portalUrl = $this->portalUrl();
        $portalHost = parse_url($portalUrl, PHP_URL_HOST) ?: config('services.mikrotik.hotspot_dns_name');
        $hotspotDnsName = config('services.mikrotik.hotspot_dns_name');
        $enableBuiltinWifi = (bool) $settings['enable_builtin_wifi'];
        $builtinWifiInterface = $settings['builtin_wifi_interface'];
        // 2026-12-13, direct live report on a dual-band hAP ax²: a second
        // physical radio (e.g. a 2.4GHz board's 5GHz sibling) was left
        // entirely untouched by this flow -- not just unconfigured, but
        // never even considered -- since every setting here only ever
        // modeled ONE physical radio. Blank for every single-radio router
        // (the common case, no change to their script at all). Non-blank
        // $hotspotSsid2 means "separate name" (its own SSID/configuration
        // object); blank means "merge" (reuse the primary radio's own
        // mms-open-hotspot-cfg, giving both bands the identical SSID so a
        // client sees one network name and roams between them).
        $secondBuiltinWifiInterface = (string) $settings['builtin_wifi_interface_2'];
        $hotspotSsid2 = (string) $settings['hotspot_ssid_2'];
        $staffWifiInterface = 'wifi-staff';
        $posWifiInterface = 'wifi-pos';
        $mgmtWifiInterface = 'wifi-mgmt';

        $allVlans = array_filter([
            $settings['mgmt_vlan'],
            $settings['hotspot_vlan'],
            $settings['enable_staff'] ? $settings['staff_vlan'] : null,
            $settings['enable_pppoe'] ? $settings['pppoe_vlan'] : null,
            $settings['enable_pos'] ? $settings['pos_vlan'] : null,
            $settings['enable_lan'] ? $settings['lan_vlan'] : null,
        ]);

        $lanBridgeName = 'bridge-lan';
        // array_filter (2026-12-13, skip_vlan_trunk) stops a blank
        // trunkPortsCsv() from leaving a trailing comma in "tagged=" --
        // the bridge itself still has to be a tagged member of every VLAN
        // (that's what lets the L3 VLAN interface/IP exist at all), only
        // the physical trunk port's own tagged membership is optional.
        $taggedPorts = implode(',', array_filter([$lanBridgeName, $this->trunkPortsCsv($settings)]));

        $extraMgmtPorts = $this->extraPortInterfaces($settings, 'extra_mgmt_ports');
        $extraTrunkPorts = $this->extraPortInterfaces($settings, 'extra_trunk_ports');
        $extraHotspotPorts = $this->extraPortInterfaces($settings, 'extra_hotspot_ports');
        $extraStaffPorts = $settings['enable_staff'] ? $this->extraPortInterfaces($settings, 'extra_staff_ports') : [];
        $extraPosPorts = $settings['enable_pos'] ? $this->extraPortInterfaces($settings, 'extra_pos_ports') : [];
        $extraPppoePorts = $settings['enable_pppoe'] ? $this->extraPortInterfaces($settings, 'extra_pppoe_ports') : [];
        $extraLanPorts = $settings['enable_lan'] ? $this->extraPortInterfaces($settings, 'extra_lan_ports') : [];

        // Every VLAN below normally rides tagged-only on the shared catch-all line (no
        // dedicated untagged member) -- pulling a VLAN's ID OUT of that shared line only
        // when it actually has extra untagged ports keeps this byte-identical to the old
        // output whenever no extras are configured, and avoids ever emitting the same
        // "vlan-ids=" value on two separate bridge-vlan-table lines in the same script.
        $taggedVlans = implode(',', array_filter($allVlans, function ($vlan) use ($settings, $extraHotspotPorts, $extraStaffPorts, $extraPosPorts, $extraPppoePorts, $extraLanPorts): bool {
            if ((string) $vlan === (string) $settings['mgmt_vlan']) {
                return false;
            }
            if ($extraHotspotPorts !== [] && (string) $vlan === (string) $settings['hotspot_vlan']) {
                return false;
            }
            if ($extraStaffPorts !== [] && (string) $vlan === (string) $settings['staff_vlan']) {
                return false;
            }
            if ($extraPosPorts !== [] && (string) $vlan === (string) $settings['pos_vlan']) {
                return false;
            }
            if ($extraPppoePorts !== [] && (string) $vlan === (string) $settings['pppoe_vlan']) {
                return false;
            }
            if ($extraLanPorts !== [] && (string) $vlan === (string) $settings['lan_vlan']) {
                return false;
            }

            return true;
        }));

        $mgmtUntagged = implode(',', array_filter([$settings['pi_port'], ...$extraMgmtPorts]));

        $bridgeVlanLines = $enableBuiltinWifi
            ? $this->builtinWifiBridgeVlanLines($settings, $lanBridgeName, $taggedPorts, $builtinWifiInterface, $staffWifiInterface, $posWifiInterface, $mgmtWifiInterface)
            // Guarded via the same taggedVlanLine()/untaggedVlanLine()
            // helpers the builtin-wifi branch above uses, for the identical
            // confirmed-live "failure: vlan already added" reason.
            : array_filter([
                $this->untaggedVlanLine($lanBridgeName, $taggedPorts, $mgmtUntagged, $settings['mgmt_vlan']),
                $taggedVlans !== '' ? $this->taggedVlanLine($lanBridgeName, $taggedPorts, $taggedVlans) : null,
                $extraHotspotPorts !== [] ? $this->untaggedVlanLine($lanBridgeName, $taggedPorts, implode(',', $extraHotspotPorts), $settings['hotspot_vlan']) : null,
                ($settings['enable_staff'] && $extraStaffPorts !== []) ? $this->untaggedVlanLine($lanBridgeName, $taggedPorts, implode(',', $extraStaffPorts), $settings['staff_vlan']) : null,
                ($settings['enable_pos'] && $extraPosPorts !== []) ? $this->untaggedVlanLine($lanBridgeName, $taggedPorts, implode(',', $extraPosPorts), $settings['pos_vlan']) : null,
                ($settings['enable_pppoe'] && $extraPppoePorts !== []) ? $this->untaggedVlanLine($lanBridgeName, $taggedPorts, implode(',', $extraPppoePorts), $settings['pppoe_vlan']) : null,
                ($settings['enable_lan'] && $extraLanPorts !== []) ? $this->untaggedVlanLine($lanBridgeName, $taggedPorts, implode(',', $extraLanPorts), $settings['lan_vlan']) : null,
            ]);

        // Confirmed live 2026-10-15, in the exact same diagnostic session as
        // the WAN-list/bridge-port guards above: this line was missed when
        // those were added -- wan1's WAN-list membership got guarded, wan2's
        // own equivalent line didn't, so a router with enable_second_wan on
        // that's had this script partially applied before hit the identical
        // "failure: already have such entry" collision here too.
        $secondWanMember = $settings['enable_second_wan']
            ? $this->guardedAdd('/interface list member find list=WAN interface=$wan2', '/interface list member add list=WAN interface=$wan2')
            : '# Add this when second Starlink is connected: /interface list member add list=WAN interface=$wan2';

        // 2026-10-03, confirmed live: enable_second_wan added $wan2 to the WAN
        // interface list and gave it a NAT masquerade rule, but never actually
        // created a DHCP client for it -- so a genuinely connected second WAN
        // link could never obtain an IP address on its own ("I can only see 1
        // DHCP client" after wiring up WAN2).
        //
        // Both DHCP clients add their default route at the SAME (default)
        // distance, deliberately -- this is RouterOS's standard ECMP (Equal
        // Cost Multi-Path) load-balancing shape: two 0.0.0.0/0 routes at
        // equal distance but different gateways/interfaces makes RouterOS
        // distribute new connections across both links automatically, no
        // PCC/mangle rules needed, closing a direct follow-up request ("hope
        // it would still distribute load when the 2 WAN is up at same
        // time"). An earlier version of this gave wan2
        // default-route-distance=2 (pure backup, never used while wan1 was
        // alive) -- reverted the same day once the actual requirement
        // (load distribution, not just failover) was clarified.
        //
        // check-gateway=ping was removed 2026-10-15, confirmed live: this
        // was never actually a valid /ip dhcp-client property at all
        // ("expected end of command"/"input does not match any value of
        // policy"-class trap) -- confirmed via the router's own Tab-
        // completion that /ip dhcp-client add's full property list is just
        // comment/default-route-tables/script/copy-from/dhcp-options/
        // use-peer-dns/default-route-distance/disabled/use-peer-ntp.
        // check-gateway genuinely exists in RouterOS, but only on /ip route,
        // not a DHCP client -- this fix was added and documented without
        // ever being verified live (see this file's own "No live-API
        // equivalent needed here" note from when it was written), and this
        // was the first time the Fresh Infrastructure Script's WAN section
        // actually ran against real hardware. Gateway-based failover for
        // dual-WAN ECMP (detecting a dead uplink and withdrawing its route)
        // needs a different mechanism -- e.g. a separate /ip route per
        // gateway with its own check-gateway=ping, added after each DHCP
        // lease -- deliberately deferred rather than guessed at a second
        // time; plain ECMP load-balancing (ungated by any health check)
        // is what's actually shipped for now.
        $secondWanDhcp = $settings['enable_second_wan']
            ? "/ip dhcp-client remove [find interface=\$wan2]\n/ip dhcp-client add interface=\$wan2 add-default-route=yes use-peer-dns=no disabled=no comment=\"Second WAN uplink -- equal-distance route with wan1 for ECMP load balancing\""
            : '# Add this when second Starlink is connected: /ip dhcp-client add interface=$wan2 add-default-route=yes use-peer-dns=no disabled=no';

        $secondWanNat = $settings['enable_second_wan']
            ? '/ip firewall nat add chain=srcnat out-interface=$wan2 action=masquerade'
            : '# Add this when second Starlink is connected: /ip firewall nat add chain=srcnat out-interface=$wan2 action=masquerade';

        $posLines = $settings['enable_pos'] ? [
            '',
            // Guarded the same way the VLAN-interface lines above are, for
            // the identical confirmed-live reason: RouterAutoProvisioningService's
            // unconditional provisionPos() call already creates this exact
            // VLAN/address/pool/DHCP-server set over the live API via
            // ensurePosInfrastructure() the moment this router has API
            // credentials, regardless of whether this script has ever been
            // pushed -- so an unguarded /add here collides outright the
            // moment that scheduler has run even once first.
            $this->guardedAdd('/ip address find interface=vlan-pos', '/ip address add address=$posGateway interface=vlan-pos comment="POS SSID VLAN, registered devices, no shared customer password"'),
            $this->guardedAdd('/ip pool find name=pool-pos', '/ip pool add name=pool-pos ranges=$posPool'),
            $this->guardedAdd('/ip dhcp-server find name=dhcp-pos', '/ip dhcp-server add name=dhcp-pos interface=vlan-pos address-pool=pool-pos lease-time=12h disabled=no'),
            // Guarded for the same confirmed-live reason as every other line
            // in this block -- an earlier partial run of this same script
            // (not idempotent, see the whole guard pass above) already
            // created this exact network entry before failing further down.
            $this->guardedAdd('/ip dhcp-server network find address=$posNetwork', '/ip dhcp-server network add address=$posNetwork gateway='.str($settings['pos_gateway'])->before('/').' dns-server='.str($settings['pos_gateway'])->before('/')),
            '# MAC-auth hotspot: only a MAC address registered as a POS device in MMS Radius',
            '# (and currently active/unexpired) is granted access past this VLAN, even though',
            '# every device on this SSID shares the same WPA2/WPA3 password to associate.',
            '# mac-auth-password is explicit, not left blank -- RouterOS\'s own "defaults to',
            '# the client\'s MAC" blank behavior does not send a password matching the MAC',
            '# in radcheck (confirmed live), rejecting every MAC-auth attempt.',
            // Guarded too -- provisionPos()'s own add-or-set of
            // "mms-pos-profile" plus its applyPosHotspotServer() live-API
            // step already create these same two objects independently of
            // this script, confirmed live in the exact scheduler run that
            // surfaced the VLAN/address/pool collisions above.
            $this->guardedAdd('/ip hotspot profile find name=mms-pos-profile', '/ip hotspot profile add name=mms-pos-profile use-radius=yes login-by=mac mac-auth-password="'.$this->quote(RadiusProvisioningService::POS_MAC_AUTH_PASSWORD).'" html-directory=flash/pos radius-accounting=yes'),
            $this->guardedAdd('/ip hotspot find name=mms-pos', '/ip hotspot add name=mms-pos interface=vlan-pos address-pool=pool-pos profile=mms-pos-profile disabled=no'),
        ] : [
            '',
            '# POS VLAN is disabled for this router profile. Enable it when POS terminals need password Wi-Fi and app-managed renewal.',
        ];

        $staffLines = $settings['enable_staff'] ? [
            '',
            // Guarded for the same confirmed-live reason as $posLines above
            // -- provisionStaffWifi()'s own ensureStaffInfrastructure() call
            // creates this same VLAN/address/pool/DHCP-server set over the
            // live API independently of this script.
            $this->guardedAdd('/ip address find interface=vlan-staff', '/ip address add address=$staffGateway interface=vlan-staff comment="Password staff/admin SSID VLAN"'),
            $this->guardedAdd('/ip pool find name=pool-staff', '/ip pool add name=pool-staff ranges=$staffPool'),
            $this->guardedAdd('/ip dhcp-server find name=dhcp-staff', '/ip dhcp-server add name=dhcp-staff interface=vlan-staff address-pool=pool-staff lease-time=8h disabled=no'),
            $this->guardedAdd('/ip dhcp-server network find address=$staffNetwork', '/ip dhcp-server network add address=$staffNetwork gateway='.str($settings['staff_gateway'])->before('/').' dns-server='.str($settings['staff_gateway'])->before('/')),
        ] : [
            '',
            '# Staff VLAN/SSID is disabled for this router profile.',
        ];

        $pppoeLines = $settings['enable_pppoe'] ? [
            '',
            // Guarded for the same confirmed-live reason as $posLines/$staffLines
            // above -- provisionPppoe()'s own ensurePppoeInfrastructure() call
            // creates this same VLAN/address/pool set over the live API
            // independently of this script.
            $this->guardedAdd('/ip address find interface=vlan-pppoe', '/ip address add address=$pppoeGateway interface=vlan-pppoe comment="Optional PPPoE/CPE VLAN"'),
            $this->guardedAdd('/ip pool find name=pool-pppoe', '/ip pool add name=pool-pppoe ranges=$pppoePool'),
            '/ppp aaa set use-radius=yes accounting=yes interim-update=5m',
            '# remote-address hands each PPP session an IP from pool-pppoe -- PPP assigns',
            '# addresses itself via IPCP, not DHCP, so this pool is the actual "DHCP',
            '# equivalent" for PPPoE clients. local-address is vlan-pppoe\'s own bare',
            '# gateway IP -- RouterOS\'s local-address property only accepts an IP',
            '# address or pool name, never an interface name (confirmed live 2026-09-26).',
            // Guarded too -- applyPppoeProfileAndServer() (the live-API side
            // of the same provisionPppoe() call) already does an idempotent
            // add-or-set of both of these objects, confirmed live creating
            // them ("ppp profile <mms-pppoe-profile> added", "pppoe server
            // added") before this script ever got the chance to.
            $this->guardedAdd('/ppp profile find name=mms-pppoe-profile', '/ppp profile add name=mms-pppoe-profile only-one=yes change-tcp-mss=yes local-address='.str($settings['pppoe_gateway'])->before('/').' remote-address=pool-pppoe'),
            $this->guardedAdd('/interface pppoe-server server find interface=vlan-pppoe', '/interface pppoe-server server add interface=vlan-pppoe service-name=mms-radius default-profile=mms-pppoe-profile authentication=pap,chap,mschap1,mschap2 disabled=no'),
            // Same guard as the main bridge-port block above, for the same
            // confirmed-live 2026-10-15 reason -- this one was missed since
            // it lives in this separate $pppoeLines array, not the main
            // bridge-port block.
            ...array_map(fn (string $p): string => $this->guardedBridgePortAdd('$lanBridge', $p, '/interface bridge port add bridge=$lanBridge interface='.$p.' pvid=$pppoeVlan comment="Extra PPPoE access port"'), $extraPppoePorts),
        ] : [
            '',
            '# PPPoE is disabled for this router profile. Enable it for CPE/subscriber deployments.',
        ];

        // Pure LAN port (2026-11-06): open/plug-and-go routed access for other
        // routers/devices, no RADIUS/MAC-auth/login page -- trusted because
        // it's a physical cable. PCQ (the same documented MikroTik "limit
        // each user" pattern generateLanScript() uses) caps each connected
        // device independently to lan_download_limit/lan_upload_limit.
        $lanLines = $settings['enable_lan'] ? [
            '',
            // Guarded for the same confirmed-live reason as $posLines/
            // $staffLines/$pppoeLines above -- provisionLan()'s own
            // ensureLanInfrastructure()/syncLanBandwidthQueue() calls create
            // this entire VLAN/address/pool/DHCP-server/queue set over the
            // live API independently of this script.
            $this->guardedAdd('/ip address find interface=vlan-lan', '/ip address add address=$lanGateway interface=vlan-lan comment="Routed LAN -- other routers/devices plug in here for shared, throttled internet access"'),
            $this->guardedAdd('/ip pool find name=pool-lan', '/ip pool add name=pool-lan ranges=$lanPool'),
            $this->guardedAdd('/ip dhcp-server find name=dhcp-lan', '/ip dhcp-server add name=dhcp-lan interface=vlan-lan address-pool=pool-lan lease-time=12h disabled=no'),
            $this->guardedAdd('/ip dhcp-server network find address=$lanNetwork', '/ip dhcp-server network add address=$lanNetwork gateway='.str($settings['lan_gateway'])->before('/').' dns-server='.str($settings['lan_gateway'])->before('/')),
            $this->guardedAdd('/queue type find name=lan-pcq-download', '/queue type add name=lan-pcq-download kind=pcq pcq-rate=$lanDownloadLimit pcq-classifier=dst-address'),
            $this->guardedAdd('/queue type find name=lan-pcq-upload', '/queue type add name=lan-pcq-upload kind=pcq pcq-rate=$lanUploadLimit pcq-classifier=src-address'),
            $this->guardedAdd('/queue simple find name=mms-lan-throttle', '/queue simple add name=mms-lan-throttle target=$lanNetwork queue=lan-pcq-upload/lan-pcq-download comment="Per-device bandwidth cap for the routed LAN port"'),
        ] : [
            '',
            '# Pure LAN port is disabled for this router profile. Enable it to let other routers/devices plug in for shared, per-device-throttled internet access.',
        ];

        $qosLines = $settings['enable_realtime_qos'] ? [
            '',
            // Guarded for the same confirmed-live reason as every other
            // unique-named object in this script -- an earlier partial run
            // of this same script already created these queue types/trees/
            // script/scheduler objects before failing further down.
            $this->guardedAdd('/queue type find name=pcq-hotspot-down', '/queue type add name=pcq-hotspot-down kind=pcq pcq-classifier=dst-address pcq-rate=0 pcq-limit=50KiB pcq-total-limit=4000KiB'),
            $this->guardedAdd('/queue type find name=pcq-hotspot-up', '/queue type add name=pcq-hotspot-up kind=pcq pcq-classifier=src-address pcq-rate=0 pcq-limit=50KiB pcq-total-limit=4000KiB'),
            '/ip firewall mangle add chain=prerouting src-address=$hotspotNetwork protocol=udp packet-size=0-600 action=mark-packet new-packet-mark=realtime-up passthrough=yes comment="Realtime voice/video small UDP upload"',
            '/ip firewall mangle add chain=postrouting dst-address=$hotspotNetwork protocol=udp packet-size=0-600 action=mark-packet new-packet-mark=realtime-down passthrough=yes comment="Realtime voice/video small UDP download"',
            '/ip firewall mangle add chain=prerouting src-address=$hotspotNetwork packet-mark=no-mark action=mark-packet new-packet-mark=hotspot-up passthrough=yes',
            '/ip firewall mangle add chain=postrouting dst-address=$hotspotNetwork packet-mark=no-mark action=mark-packet new-packet-mark=hotspot-down passthrough=yes',
            $this->guardedAdd('/queue tree find name=mms-upload', '/queue tree add name=mms-upload parent=$wan1 max-limit=$uploadLimit'),
            $this->guardedAdd('/queue tree find name=mms-download', '/queue tree add name=mms-download parent=vlan-hotspot max-limit=$downloadLimit'),
            $this->guardedAdd('/queue tree find name=realtime-upload', '/queue tree add name=realtime-upload parent=mms-upload packet-mark=realtime-up priority=1 limit-at=2M max-limit=$uploadLimit'),
            $this->guardedAdd('/queue tree find name=realtime-download', '/queue tree add name=realtime-download parent=mms-download packet-mark=realtime-down priority=1 limit-at=5M max-limit=$downloadLimit'),
            $this->guardedAdd('/queue tree find name=hotspot-upload', '/queue tree add name=hotspot-upload parent=mms-upload packet-mark=hotspot-up queue=pcq-hotspot-up priority=5 max-limit=$uploadLimit'),
            $this->guardedAdd('/queue tree find name=hotspot-download', '/queue tree add name=hotspot-download parent=mms-download packet-mark=hotspot-down queue=pcq-hotspot-down priority=5 max-limit=$downloadLimit'),
            '# Disable FastTrack for hotspot traffic if a default firewall later adds it; FastTrack can bypass queues.',
            '',
            $this->guardedAdd('/system script find name=mms-starlink-bandwidth-policy', '/system script add name=mms-starlink-bandwidth-policy source=":local downNormal \"'.$settings['download_limit'].'\"; :local upNormal \"'.$settings['upload_limit'].'\"; /queue tree set [find name=mms-download] max-limit=\\$downNormal; /queue tree set [find name=mms-upload] max-limit=\\$upNormal;"'),
            $this->guardedAdd('/system scheduler find name=mms-refresh-bandwidth', '/system scheduler add name=mms-refresh-bandwidth interval=10m on-event=mms-starlink-bandwidth-policy comment="Adjust parent PCQ limits here as Starlink capacity changes"'),
        ] : [
            '',
            '# Realtime QoS and PCQ are disabled for this router profile.',
        ];

        $builtinWifiLines = $enableBuiltinWifi ? [
            '',
            '# MikroTik L009 built-in Wi-Fi test SSID. RouterOS v7 WiFi package uses wifi1 on L009UiGS-2HaxD.',
            // Every /add line in this block is guarded -- confirmed live
            // 2026-12-08 that an unguarded /interface wifi add here collides
            // with "failure: already have interface with such name" on a
            // router that's had this section partially applied before
            // (this app never attempts to create the builtin-wifi SSID over
            // the live API, see provisionStaffWifi()'s own docblock, so the
            // only way these objects exist already is an earlier partial
            // run of this same script, or manual reset/retry troubleshooting
            // -- exactly what happened on the test router this was found on).
            // 2026-12-25: every wireless line goes through the driver-aware
            // helpers below (see usesLegacyWireless()) -- boards like the
            // RB951Ui only have the older /interface wireless menu, and one
            // /interface wifi command there failed the whole script.
            $this->wifiSecurityAdd($settings, 'mms-open-hotspot-sec', null),
            $this->wifiConfigurationAdd($settings, 'mms-open-hotspot-cfg', $settings['hotspot_ssid'], 'mms-open-hotspot-sec'),
            $settings['enable_staff'] ? $this->wifiSecurityAdd($settings, 'mms-staff-sec', $settings['staff_wifi_password']) : '# Staff virtual Wi-Fi is disabled.',
            $settings['enable_pos'] ? $this->wifiSecurityAdd($settings, 'mms-pos-sec', $settings['pos_wifi_password']) : '# POS virtual Wi-Fi security disabled.',
            $settings['enable_mgmt_wifi'] ? $this->wifiSecurityAdd($settings, 'mms-mgmt-sec', $settings['mgmt_wifi_password']) : '# Management virtual Wi-Fi is disabled; wired Pi/management port remains active.',
            $settings['enable_staff'] ? $this->wifiConfigurationAdd($settings, 'mms-staff-cfg', 'MMS Staff', 'mms-staff-sec') : '# Staff virtual Wi-Fi configuration disabled.',
            $settings['enable_pos'] ? $this->wifiConfigurationAdd($settings, 'mms-pos-cfg', $settings['pos_ssid'], 'mms-pos-sec') : '# POS virtual Wi-Fi configuration disabled.',
            $settings['enable_mgmt_wifi'] ? $this->wifiConfigurationAdd($settings, 'mms-mgmt-cfg', $settings['mgmt_wifi_ssid'] ?? 'MMS Mgmt', 'mms-mgmt-sec') : '# Management virtual Wi-Fi configuration disabled.',
            // CONFIRMED LIVE 2026-12-09, the actual root cause after three
            // prior fix attempts all failed (enable-before-set; disable-
            // then-enable; remove-slaves-first, kept here below since it's
            // still correct defensive practice, just not what fixes this):
            // setting configuration=mms-open-hotspot-cfg on the interface
            // only ever stores the NAME reference -- it does not copy that
            // named object's own ssid/security properties into the
            // interface's own live configuration.*/security.* fields.
            // `/interface wifi print detail` on a real router showed exactly
            // this: `configuration=mms-open-hotspot-cfg` correctly set, but
            // `configuration.ssid`/`security.authentication-types` still
            // showing the untouched factory values (e.g. "MikroTik-C136AF",
            // wpa2-psk/wpa3-psk) -- the broadcast SSID/security a client
            // actually sees comes from those inline fields, not from the
            // named object itself, and nothing in the old disable/enable
            // cycle ever caused them to be copied over. Fixed by setting
            // the inline fields explicitly, in the SAME command as enabling
            // (disabled=no) rather than split across a separate disable
            // then a bare enable -- confirmed live immediately afterward:
            // `configuration.ssid`/`security.authentication-types` both
            // updated to the real configured values.
            $settings['enable_staff'] ? $this->guardedRemove($this->wirelessMenu($settings).' find name=$staffWifiInterface', $this->wirelessMenu($settings).' remove [find name=$staffWifiInterface]') : '# Staff virtual Wi-Fi interface not present to remove.',
            $settings['enable_pos'] ? $this->guardedRemove($this->wirelessMenu($settings).' find name=$posWifiInterface', $this->wirelessMenu($settings).' remove [find name=$posWifiInterface]') : '# POS virtual Wi-Fi interface not present to remove.',
            $settings['enable_mgmt_wifi'] ? $this->guardedRemove($this->wirelessMenu($settings).' find name=$mgmtWifiInterface', $this->wirelessMenu($settings).' remove [find name=$mgmtWifiInterface]') : '# Management virtual Wi-Fi interface not present to remove.',
            ':delay 1s',
            $this->masterRadioSet($settings, '$builtinWifiInterface', 'mms-open-hotspot-cfg', $settings['hotspot_ssid'], 'mms-open-hotspot-sec'),
            ':delay 3s',
            $settings['enable_staff'] ? $this->virtualWifiAdd($settings, '$staffWifiInterface', '$builtinWifiInterface', 'mms-staff-cfg', 'MMS Staff', 'mms-staff-sec') : '# Staff virtual Wi-Fi interface disabled.',
            $settings['enable_pos'] ? $this->virtualWifiAdd($settings, '$posWifiInterface', '$builtinWifiInterface', 'mms-pos-cfg', $settings['pos_ssid'], 'mms-pos-sec') : '# POS virtual Wi-Fi is disabled because POS VLAN is disabled.',
            $settings['enable_mgmt_wifi'] ? $this->virtualWifiAdd($settings, '$mgmtWifiInterface', '$builtinWifiInterface', 'mms-mgmt-cfg', $settings['mgmt_wifi_ssid'] ?? 'MMS Mgmt', 'mms-mgmt-sec') : '# Management virtual Wi-Fi interface disabled.',
            $this->guardedBridgePortAdd('$lanBridge', '$builtinWifiInterface', '/interface bridge port add bridge=$lanBridge interface=$builtinWifiInterface pvid=$hotspotVlan comment="L009 built-in open hotspot Wi-Fi"'),
            // Second physical radio (2026-12-13) -- same "merge or
            // separate" shape the mobile wizard's own switch offers:
            // :delay lines are themselves gated so a router with no
            // second radio configured (every router before this feature,
            // and every single-radio board) pays zero extra script
            // runtime, not just zero extra config. Confirmed-live lesson
            // this exact primary-radio block already carries above (see
            // its own docblock): the inline configuration.ssid/security.*
            // fields have to be set in the SAME command as enabling, not
            // split across a separate disable/enable pair, or RouterOS
            // never actually copies the named object's SSID/security into
            // the interface's own live broadcast fields.
            $secondBuiltinWifiInterface !== ''
                ? ($hotspotSsid2 !== ''
                    ? $this->wifiConfigurationAdd($settings, 'mms-open-hotspot-cfg-2', $hotspotSsid2, 'mms-open-hotspot-sec')
                    : '# Second band merges into the primary radio\'s own mms-open-hotspot-cfg SSID.')
                : '# No second built-in wireless radio configured for this router.',
            $secondBuiltinWifiInterface !== '' ? ':delay 1s' : '# (no second-radio enable delay needed)',
            $secondBuiltinWifiInterface !== ''
                ? $this->masterRadioSet($settings, '$secondBuiltinWifiInterface', $hotspotSsid2 !== '' ? 'mms-open-hotspot-cfg-2' : 'mms-open-hotspot-cfg', $hotspotSsid2 !== '' ? $hotspotSsid2 : $settings['hotspot_ssid'], 'mms-open-hotspot-sec')
                : '# No second radio to enable.',
            $secondBuiltinWifiInterface !== '' ? ':delay 3s' : '# (no second-radio bridge-port delay needed)',
            $secondBuiltinWifiInterface !== ''
                ? $this->guardedBridgePortAdd('$lanBridge', '$secondBuiltinWifiInterface', '/interface bridge port add bridge=$lanBridge interface=$secondBuiltinWifiInterface pvid=$hotspotVlan comment="Second-band built-in hotspot Wi-Fi"')
                : '# No second radio bridge port to add.',
            $settings['enable_staff'] ? $this->guardedBridgePortAdd('$lanBridge', '$staffWifiInterface', '/interface bridge port add bridge=$lanBridge interface=$staffWifiInterface pvid=$staffVlan comment="Virtual staff/admin Wi-Fi"') : '# Staff virtual bridge port disabled.',
            $settings['enable_pos'] ? $this->guardedBridgePortAdd('$lanBridge', '$posWifiInterface', '/interface bridge port add bridge=$lanBridge interface=$posWifiInterface pvid=$posVlan comment="Virtual POS Wi-Fi for terminal testing"') : '# POS virtual bridge port disabled.',
            $settings['enable_mgmt_wifi'] ? $this->guardedBridgePortAdd('$lanBridge', '$mgmtWifiInterface', '/interface bridge port add bridge=$lanBridge interface=$mgmtWifiInterface pvid=$mgmtVlan comment="Virtual management Wi-Fi for lab testing"') : '# Management virtual bridge port disabled.',
            ...($settings['enable_staff'] ? $this->wifiAccessListLines($router, $settings, '$staffWifiInterface', 'MMS Staff', TrustedWifiDevice::NETWORK_STAFF) : []),
            // Gated on enable_mgmt_mac_auth too (not just enable_mgmt_wifi) --
            // see generateStaffScript()'s own docblock for why Management's
            // trusted-device enforcement is opt-in, unlike Staff's.
            ...(($settings['enable_mgmt_wifi'] && $settings['enable_mgmt_mac_auth']) ? $this->wifiAccessListLines($router, $settings, '$mgmtWifiInterface', 'MMS Mgmt', TrustedWifiDevice::NETWORK_MGMT) : []),
        ] : [
            '',
            '# Built-in MikroTik Wi-Fi is disabled for this profile. Use the AP/switch trunk for external APs.',
        ];

        return implode("\n", array_merge([
            '# MMS Radius flexible MikroTik infrastructure script',
            '# Profile: '.$this->infrastructureProfiles()[$profile]['name'],
            '# Use on a fresh/no-default-config router, or review each section before pasting on an existing router.',
            $this->includesWireguard($router)
                ? '# WireGuard endpoint: '.$wgEndpointHost.':'.$wgEndpointPort.' ('.$wgEndpointSource.'). If this router is on the same LAN as the backend server, this must be that server\'s LAN IP from hostname -I.'
                : '# ZeroTier-only tunnel mode -- no WireGuard endpoint for this router.',
            '# Edit these global values first to match the tenant hardware and cabling.',
            '# Global variables are used so this works when pasted directly into RouterOS terminal.',
            ':global wan1 "'.$settings['wan1'].'"',
            ':global wan2 "'.$settings['wan2'].'"',
            ':global lanBridge "bridge-lan"',
            ':global trunkPort "'.$settings['trunk_port'].'"',
            ':global piPort "'.$settings['pi_port'].'"',
            ':global builtinWifiInterface "'.$builtinWifiInterface.'"',
            ':global secondBuiltinWifiInterface "'.$secondBuiltinWifiInterface.'"',
            ':global staffWifiInterface "'.$staffWifiInterface.'"',
            ':global posWifiInterface "'.$posWifiInterface.'"',
            ':global mgmtWifiInterface "'.$mgmtWifiInterface.'"',
            ':global mgmtVlan "'.$settings['mgmt_vlan'].'"',
            ':global hotspotVlan "'.$settings['hotspot_vlan'].'"',
            ':global staffVlan "'.$settings['staff_vlan'].'"',
            ':global pppoeVlan "'.$settings['pppoe_vlan'].'"',
            ':global posVlan "'.$settings['pos_vlan'].'"',
            ':global mgmtGateway "'.$settings['mgmt_gateway'].'"',
            ':global mgmtNetwork "'.$settings['mgmt_network'].'"',
            ':global mgmtPool "'.$settings['mgmt_pool'].'"',
            ':global hotspotGateway "'.$settings['hotspot_gateway'].'"',
            ':global hotspotNetwork "'.$settings['hotspot_network'].'"',
            ':global hotspotPool "'.$settings['hotspot_pool'].'"',
            ':global staffGateway "'.$settings['staff_gateway'].'"',
            ':global staffNetwork "'.$settings['staff_network'].'"',
            ':global staffPool "'.$settings['staff_pool'].'"',
            ':global posGateway "'.$settings['pos_gateway'].'"',
            ':global posNetwork "'.$settings['pos_network'].'"',
            ':global posPool "'.$settings['pos_pool'].'"',
            ':global pppoeGateway "'.$settings['pppoe_gateway'].'"',
            ':global pppoePool "'.$settings['pppoe_pool'].'"',
            ':global lanVlan "'.$settings['lan_vlan'].'"',
            ':global lanGateway "'.$settings['lan_gateway'].'"',
            ':global lanNetwork "'.$settings['lan_network'].'"',
            ':global lanPool "'.$settings['lan_pool'].'"',
            ':global lanDownloadLimit "'.$settings['lan_download_limit'].'"',
            ':global lanUploadLimit "'.$settings['lan_upload_limit'].'"',
            ':global downloadLimit "'.$settings['download_limit'].'"',
            ':global uploadLimit "'.$settings['upload_limit'].'"',
            '',
            '/system identity set name="'.$routerIdentity.'"',
            '/ip dns set allow-remote-requests=yes servers='.ContentFilter::effective($router->shop)['dns_servers'],
            '',
            // Bridge/bridge-port restoration deliberately runs BEFORE WAN
            // setup -- confirmed live 2026-12-09 this ordering is what
            // actually matters for keeping access to the router, not just
            // which lines are guarded. clearFactoryBridgePortCollisions()
            // (run just before this script, over the live API) already
            // pulled the trunk/management/wifi ports OUT of the factory-
            // default bridge specifically so they can be re-added here --
            // if WAN setup ran first and then aborted the rest of the script
            // (RouterOS's /system/script/run aborts everything after the
            // first unguarded trap), those ports stayed orphaned from any
            // bridge at all, with no Winbox/LAN path back into the router at
            // all until someone noticed and fixed it by hand. Confirmed live:
            // this is exactly what happened when $wan1 turned out not to
            // match a specific board's real port naming. Guarded for a
            // second, independent reason too: confirmed live 2026-10-15, a
            // router that's already had Fresh Infrastructure Script
            // partially applied (it's deliberately not idempotent end-to-end
            // -- this doesn't change that for the rest of the method)
            // already has the bridge and some/all of its port memberships
            // from that earlier attempt, and an unguarded /add failed
            // outright with "failure: device already added as bridge port"
            // on the very next push.
            $this->guardedAdd('/interface bridge find name=$lanBridge', '/interface bridge add name=$lanBridge protocol-mode=rstp vlan-filtering=no comment="MMS Radius LAN bridge"'),
            // 2026-12-13: skip_vlan_trunk/skip_wired_mgmt_port (direct
            // request, freeing ports on compact routers) mean $trunkPort/
            // $piPort can now genuinely be blank -- neither of these two
            // lines is wrapped in wrapNonCritical()'s on-error handling,
            // and both run BEFORE the firewall rebuild below (which has
            // already stripped RouterOS's own factory defconf rules by
            // that point), so an unguarded trap here would abort the rest
            // of the script and leave the router with no firewall at all.
            // Skipping the command entirely at the PHP level -- never
            // letting a blank interface name reach RouterOS as a live
            // argument -- is what keeps this safe.
            $settings['skip_vlan_trunk'] ? '# VLAN trunk port skipped -- every enabled network uses its own dedicated access port instead.' : $this->guardedBridgePortAdd('$lanBridge', '$trunkPort', '/interface bridge port add bridge=$lanBridge interface=$trunkPort frame-types=admit-only-vlan-tagged comment="AP/switch trunk carrying MMS Radius VLANs -- tagged only, untagged frames dropped"'),
            ...array_map(fn (string $p): string => $this->guardedBridgePortAdd('$lanBridge', $p, '/interface bridge port add bridge=$lanBridge interface='.$p.' frame-types=admit-only-vlan-tagged comment="Extra AP/switch trunk carrying MMS Radius VLANs -- tagged only, untagged frames dropped"'), $extraTrunkPorts),
            $settings['skip_wired_mgmt_port'] ? '# Wired management port skipped -- management reachable over Wi-Fi only (mms-mgmt-cfg).' : $this->guardedBridgePortAdd('$lanBridge', '$piPort', '/interface bridge port add bridge=$lanBridge interface=$piPort pvid=$mgmtVlan comment="Pi/management access port, untagged VLAN 10 by default"'),
            ...array_map(fn (string $p): string => $this->guardedBridgePortAdd('$lanBridge', $p, '/interface bridge port add bridge=$lanBridge interface='.$p.' pvid=$mgmtVlan comment="Extra management access port"'), $extraMgmtPorts),
            ...array_map(fn (string $p): string => $this->guardedBridgePortAdd('$lanBridge', $p, '/interface bridge port add bridge=$lanBridge interface='.$p.' pvid=$hotspotVlan comment="Extra hotspot access port"'), $extraHotspotPorts),
            ...array_map(fn (string $p): string => $this->guardedBridgePortAdd('$lanBridge', $p, '/interface bridge port add bridge=$lanBridge interface='.$p.' pvid=$staffVlan comment="Extra staff access port"'), $extraStaffPorts),
            ...array_map(fn (string $p): string => $this->guardedBridgePortAdd('$lanBridge', $p, '/interface bridge port add bridge=$lanBridge interface='.$p.' pvid=$posVlan comment="Extra POS access port"'), $extraPosPorts),
            ...array_map(fn (string $p): string => $this->guardedBridgePortAdd('$lanBridge', $p, '/interface bridge port add bridge=$lanBridge interface='.$p.' pvid=$lanVlan comment="Extra LAN access port"'), $extraLanPorts),
            // Guarded for the same reason the bridge/bridge-port lines above
            // are, and confirmed live via the exact same failure shape:
            // RouterAutoProvisioningService's own 5-minute scheduled cycle
            // calls provisionHotspot()/provisionPos()/provisionStaffWifi()/
            // provisionPppoe() unconditionally, each of which idempotently
            // creates its own VLAN interface over the live API the moment a
            // router has credentials -- regardless of whether Fresh
            // Infrastructure Script has ever been pushed. If that scheduler
            // runs even once before (or between attempts of) this script,
            // these unguarded /interface vlan add lines collide outright
            // with "failure: already have interface with such name," exactly
            // like the WAN-list/bridge-port collisions above.
            $this->guardedAdd('/interface vlan find name=vlan-mgmt', '/interface vlan add interface=$lanBridge name=vlan-mgmt vlan-id=$mgmtVlan'),
            $this->guardedAdd('/interface vlan find name=vlan-hotspot', '/interface vlan add interface=$lanBridge name=vlan-hotspot vlan-id=$hotspotVlan'),
            $settings['enable_staff'] ? $this->guardedAdd('/interface vlan find name=vlan-staff', '/interface vlan add interface=$lanBridge name=vlan-staff vlan-id=$staffVlan') : '# Staff VLAN interface disabled',
            $settings['enable_pppoe'] ? $this->guardedAdd('/interface vlan find name=vlan-pppoe', '/interface vlan add interface=$lanBridge name=vlan-pppoe vlan-id=$pppoeVlan') : '# PPPoE VLAN interface disabled',
            $settings['enable_pos'] ? $this->guardedAdd('/interface vlan find name=vlan-pos', '/interface vlan add interface=$lanBridge name=vlan-pos vlan-id=$posVlan') : '# POS VLAN interface disabled',
            $settings['enable_lan'] ? $this->guardedAdd('/interface vlan find name=vlan-lan', '/interface vlan add interface=$lanBridge name=vlan-lan vlan-id=$lanVlan') : '# Pure LAN VLAN interface disabled',
            '',
            // WAN setup runs AFTER the bridge/VLAN restoration above (see
            // that block's own comment for why) and is wrapped in
            // wrapNonCritical() -- confirmed live 2026-12-09, a $wan1/$wan2
            // port name that doesn't match this specific board's real
            // hardware throws here, and without this wrap that failure used
            // to abort everything else in the script too. Also guarded the
            // same way generateBootstrapScript()'s identical lines already
            // are: a router onboarded through this app's own normal flow
            // (paste Bootstrap Script by hand first, since no tunnel exists
            // yet to push anything via API, then push Fresh Infrastructure
            // Script via API once it does) already has the "WAN" interface
            // list and $wan1's membership in it from Bootstrap Script by the
            // time this runs -- an unguarded /interface list add here failed
            // outright with "failure: already have interface list with such
            // name" otherwise.
            $this->wrapNonCritical([
                ':if ([:len [/interface list find name=WAN]] = 0) do={ /interface list add name=WAN comment="Internet uplinks such as Starlink" }',
                ':if ([:len [/interface list member find list=WAN interface=$wan1]] = 0) do={ /interface list member add list=WAN interface=$wan1 }',
                $secondWanMember,
                '/ip dhcp-client remove [find interface=$wan1]',
                '/ip dhcp-client add interface=$wan1 add-default-route=yes use-peer-dns=no disabled=no comment="Get WAN IP/default route from Starlink or ISP router"',
                $secondWanDhcp,
            ], 'MMS Radius: WAN setup failed -- check wan1/wan2 port names against this router\'s real hardware'),
        ], $builtinWifiLines, $bridgeVlanLines, [
            '/interface bridge set $lanBridge vlan-filtering=yes',
            '',
            ...($this->includesWireguard($router) ? [
                $this->wireguardInterfaceLine($router),
                $this->wireguardPeerLine($wgPublicKey, $wgEndpointHost, $wgEndpointPort),
                $this->wireguardAddressLine($router, 'comment="MMS Radius WireGuard IP"'),
            ] : []),
            ...$this->zeroTierLines($router),
            ...$this->apiUserProvisioningLines($router),
            ...$this->radiusClientLines($router),
            '',
            // Guarded for the same confirmed-live reason as the per-network
            // blocks above -- provisionHotspot()'s own ensureMgmtInfrastructure()/
            // ensureHotspotInfrastructure() calls create this same
            // VLAN/address/pool/DHCP-server set over the live API
            // independently of this script, every 5-minute auto-provisioning
            // cycle, regardless of whether this script has ever been pushed.
            $this->guardedAdd('/ip address find interface=vlan-mgmt', '/ip address add address=$mgmtGateway interface=vlan-mgmt comment="Management VLAN for admin, router, AP, and switch administration"'),
            $this->guardedAdd('/ip pool find name=pool-mgmt', '/ip pool add name=pool-mgmt ranges=$mgmtPool'),
            $this->guardedAdd('/ip dhcp-server find name=dhcp-mgmt', '/ip dhcp-server add name=dhcp-mgmt interface=vlan-mgmt address-pool=pool-mgmt lease-time=8h disabled=no'),
            $this->guardedAdd('/ip dhcp-server network find address=$mgmtNetwork', '/ip dhcp-server network add address=$mgmtNetwork gateway='.str($settings['mgmt_gateway'])->before('/').' dns-server='.str($settings['mgmt_gateway'])->before('/')),
            // Backend runs on a VPS reached over WireGuard/ZeroTier, not a
            // physical Raspberry Pi on this VLAN -- $piPort is this
            // router's own general management access port (plug in a
            // laptop/admin AP here), not a device-specific connection.
            '# $piPort is the management access port -- plug in a laptop or admin device here to reach the router directly. It should receive an address from $mgmtPool.',
            '',
            $this->guardedAdd('/ip address find interface=vlan-hotspot', '/ip address add address=$hotspotGateway interface=vlan-hotspot comment="Open customer hotspot VLAN"'),
            $this->guardedAdd('/ip pool find name=pool-hotspot', '/ip pool add name=pool-hotspot ranges=$hotspotPool'),
            $this->guardedAdd('/ip dhcp-server find name=dhcp-hotspot', '/ip dhcp-server add name=dhcp-hotspot interface=vlan-hotspot address-pool=pool-hotspot lease-time=30m disabled=no'),
            $this->guardedAdd('/ip dhcp-server network find address=$hotspotNetwork', '/ip dhcp-server network add address=$hotspotNetwork gateway='.str($settings['hotspot_gateway'])->before('/').' dns-server='.str($settings['hotspot_gateway'])->before('/')),
            '# DHCP for MMS Hotspot is served from vlan-hotspot. Do not attach hotspot DHCP directly to wifi1/ether ports because bridge member ports become slave interfaces.',
            // Guarded for the same confirmed-live reason as the DHCP-network
            // entries above -- the original "no live-API method creates
            // mms-hotspot-profile" reasoning was true but incomplete: an
            // earlier partial run of this same non-idempotent script already
            // created it before failing further down, confirmed live via
            // "failure: server profile with such name already exists" on a
            // retry.
            $this->guardedAdd('/ip hotspot profile find name=mms-hotspot-profile', '/ip hotspot profile add name=mms-hotspot-profile use-radius=yes login-by=http-pap,http-chap,cookie,mac-cookie html-directory='.$this->hotspotLoginDirectory($router).' dns-name='.$hotspotDnsName.' radius-accounting=yes'),
            // Guarded specifically because provisionHotspot()'s own new
            // applyHotspotServer() live-API step (added this same session)
            // creates an object with this exact name ("mms-hotspot") bound
            // to the Hotspot Script tab's own "saas-prof" profile the moment
            // vlan-hotspot exists -- an unguarded /add here would then
            // collide on the name alone, even though the profile reference
            // differs (mms-hotspot-profile vs saas-prof).
            $this->guardedAdd('/ip hotspot find name=mms-hotspot', '/ip hotspot add name=mms-hotspot interface=vlan-hotspot address-pool=pool-hotspot profile=mms-hotspot-profile disabled=no'),
            ...$this->walledGardenLines($router, $portalHost),
        ], $staffLines, $posLines, $pppoeLines, $lanLines, [
            '',
            // CONFIRMED LIVE 2026-12-11, root cause of a multi-day "ping
            // works, no TCP service (Winbox/SSH) connects over vlan-mgmt"
            // investigation: RouterOS's own factory "defconf" firewall is
            // never removed by this app's scripts, only ever added to.
            // Bootstrap Script's own wg-saas exception (see
            // bootstrapFirewallLines() above) inserts ONE rule before
            // defconf's catch-all `drop all not coming from LAN`, but
            // every rule THIS section builds below gets appended AFTER
            // that entire defconf block. RouterOS evaluates filter rules
            // strictly top to bottom and stops at the first match, so a
            // packet arriving on ANY interface other than wg-saas (vlan-
            // mgmt included -- wired or wireless, same symptom either way)
            // hits defconf's catch-all drop and never reaches this
            // script's own, more specific accept rules at all -- confirmed
            // directly via /ip firewall filter print showing this app's
            // own "Allow management VLAN to router" rule sitting at 0
            // bytes/0 packets matched, despite looking completely correct
            // on its own. Ping/ICMP was never affected (defconf has its
            // own separate, earlier ICMP accept, ahead of the catch-all,
            // on any interface) -- which is exactly what made this so hard
            // to pin down: the one signal that seemed to prove connectivity
            // was healthy was never actually subject to the same rule that
            // was blocking everything else. Fixed live by removing every
            // rule whose comment contains "defconf" (MikroTik's own fixed
            // wording on every one of these rules) -- confirmed immediately
            // restores Winbox/SSH access over vlan-mgmt with zero other
            // changes. Removing a selector that matches nothing is already
            // a safe no-op in RouterOS (no error, simply nothing to
            // remove), so this needs no existence guard the way an /add
            // line would -- unlike every other object in this file, a
            // factory-reset router always has these rules present the
            // first time this runs, and never again afterward.
            '/ip firewall filter remove [find where comment~"defconf"]',
            '',
            '# /ip firewall filter only ever sees IP traffic -- MAC-level access (Winbox\'s',
            '# "Neighbors" discovery, and MAC-Telnet) is a separate Layer 2 mechanism that',
            '# bypasses the IP firewall entirely and is wide open on every interface by',
            '# default. Confirmed live: without this, a laptop on a hotspot/other non-mgmt',
            '# port could still reach this router over Winbox via MAC address, regardless of',
            '# any /ip firewall filter rule below. Restrict it to the same physical ports',
            '# actually carrying management traffic.',
            // Guarded for the same confirmed-live reason as every other
            // unique-named object in this script -- an earlier partial run
            // of this same script already created this interface list and
            // its member(s) before failing further down.
            $this->guardedAdd('/interface list find name=MGMT-ACCESS', '/interface list add name=MGMT-ACCESS comment="Physical ports allowed to MAC-Winbox/MAC-Telnet into this router"'),
            // 2026-12-13: skipped the same way as the bridge-port line
            // above when there's no wired pi_port -- MAC-Telnet/Winbox
            // "Neighbors" discovery over this list simply has nothing to
            // allow in that case (management Wi-Fi was never a member of
            // this list either, since it's an IP-only interface for this
            // purpose); regular IP-based Winbox/WebFig/SSH/API access over
            // the management Wi-Fi's own address is unaffected either way.
            $settings['skip_wired_mgmt_port'] ? '# No wired Pi/management port to add to MGMT-ACCESS -- MAC-Telnet/Winbox "Neighbors" discovery is unavailable over Wi-Fi; use Winbox by IP/hostname instead.' : $this->guardedAdd('/interface list member find list=MGMT-ACCESS interface=$piPort', '/interface list member add list=MGMT-ACCESS interface=$piPort'),
            ...array_map(fn (string $p): string => $this->guardedAdd('/interface list member find list=MGMT-ACCESS interface='.$p, '/interface list member add list=MGMT-ACCESS interface='.$p), $extraMgmtPorts),
            '/tool mac-server set allowed-interface-list=MGMT-ACCESS',
            '/tool mac-server mac-winbox set allowed-interface-list=MGMT-ACCESS',
            '',
            '# Confirmed live 2026-09-28: the hotspot captive-portal accept rule below',
            '# (ports 80/443) doubles as an open door to this router\'s own WebFig admin',
            '# interface on those same ports unless www/www-ssl are separately restricted --',
            '# a hotspot customer could reach and log into the router itself, not just the',
            '# captive portal. Winbox and SSH get the same treatment as a backstop.',
            '/ip service set winbox disabled=no address='.$this->managementServiceAddressRestriction($router, $settings),
            '/ip service set www disabled=no address='.$this->managementServiceAddressRestriction($router, $settings),
            '/ip service set www-ssl disabled=no address='.$this->managementServiceAddressRestriction($router, $settings),
            '/ip service set ssh disabled=no address='.$this->managementServiceAddressRestriction($router, $settings),
            '',
            // Guarded for the same confirmed-live reason as every other
            // line in this script -- confirmed live 2026-12-09 that
            // RouterOS's /ip firewall address-list does reject an exact
            // duplicate (list, address) pair with "failure: already have
            // such entry," contrary to this file's own earlier assumption
            // that address-lists tolerate duplicates silently. An earlier
            // partial run of this same non-idempotent script already
            // created these entries before failing further down.
            $this->guardedAdd('/ip firewall address-list find list=mms-hotspot-subnets address=$hotspotNetwork', '/ip firewall address-list add list=mms-hotspot-subnets address=$hotspotNetwork'),
            $settings['enable_pos'] ? $this->guardedAdd('/ip firewall address-list find list=mms-pos-subnets address=$posNetwork', '/ip firewall address-list add list=mms-pos-subnets address=$posNetwork') : '# POS firewall list disabled',
            $settings['enable_lan'] ? $this->guardedAdd('/ip firewall address-list find list=mms-lan-subnets address=$lanNetwork', '/ip firewall address-list add list=mms-lan-subnets address=$lanNetwork') : '# LAN firewall list disabled',
            // Confirmed live 2026-09-21: this always accepted "wg-saas" but never had a
            // ZeroTier equivalent, so a ZeroTier-only router applying this script cut off
            // its own RouterOS API access -- the catch-all "drop everything not WAN" rule
            // below silently blocked the Pi's incoming connection on zerotier1, while the
            // router's own outbound traffic (e.g. pinging the Pi) was unaffected since that's
            // the forward/output path, not this input chain. Ping-to-Pi succeeding is NOT
            // evidence the API is reachable -- confirmed the hard way on a live router.
            '/ip firewall filter add chain=input connection-state=established,related action=accept',
            '/ip firewall filter add chain=input connection-state=invalid action=drop',
            $this->includesWireguard($router) ? '/ip firewall filter add chain=input in-interface=wg-saas action=accept comment="Allow MMS Radius tunnel (WireGuard)"' : '# WireGuard tunnel input rule disabled -- this router does not use WireGuard',
            $this->includesZeroTier($router) ? '/ip firewall filter add chain=input in-interface=zerotier1 action=accept comment="Allow MMS Radius tunnel (ZeroTier)"' : '# ZeroTier tunnel input rule disabled -- this router does not use ZeroTier',
            '/ip firewall filter add chain=input in-interface=vlan-mgmt action=accept comment="Allow management VLAN to router"',
            '/ip firewall filter add chain=input protocol=udp dst-port=53,67 action=accept comment="Allow DNS/DHCP from client VLANs"',
            '/ip firewall filter add chain=input in-interface=vlan-hotspot protocol=tcp dst-port=80,443,64872-64875 action=accept comment="Allow hotspot captive portal services"',
            $settings['enable_pos'] ? '/ip firewall filter add chain=input in-interface=vlan-pos protocol=tcp dst-port=80,443,64872-64875 action=accept comment="Allow POS MAC-auth hotspot services"' : '# POS hotspot input rule disabled',
            '/ip firewall filter add chain=input in-interface-list=!WAN action=drop comment="Drop other router access from clients"',
            '/ip firewall filter add chain=forward connection-state=established,related action=accept',
            '/ip firewall filter add chain=forward connection-state=invalid action=drop',
            $settings['enable_pos'] ? '/ip firewall filter add chain=forward src-address=$posNetwork dst-address=10.0.0.0/8 action=drop comment="POS cannot reach private client/management networks"' : '# POS isolation disabled',
            '/ip firewall filter add chain=forward src-address=$hotspotNetwork dst-address=192.168.0.0/16 action=drop comment="Hotspot clients cannot reach LAN/private networks"',
            $settings['enable_lan'] ? '/ip firewall filter add chain=forward src-address=$lanNetwork dst-address=192.168.0.0/16 action=drop comment="LAN clients cannot reach private management/hotspot/staff/POS networks"' : '# LAN isolation disabled',
            '/ip firewall nat add chain=srcnat out-interface=$wan1 action=masquerade',
            $secondWanNat,
        ], $qosLines, $this->antiTetheringLines($settings), $this->contentFilterLines($router, $settings), $portHygieneLines, [
            '',
            '# AP SSID mapping recommended by MMS Radius:',
            '# '.$settings['hotspot_ssid'].' = open SSID tagged VLAN '.$settings['hotspot_vlan'].', captive portal',
            $settings['enable_staff'] ? '# MMS Staff = WPA2/WPA3 SSID tagged VLAN '.$settings['staff_vlan'] : '# MMS Staff disabled',
            $settings['enable_pos'] ? '# '.$settings['pos_ssid'].' = WPA2/WPA3 SSID tagged VLAN '.$settings['pos_vlan'].', hidden optional, registered devices' : '# MMS POS disabled',
            $settings['enable_mgmt_wifi'] ? '# MMS Mgmt = restricted SSID tagged VLAN '.$settings['mgmt_vlan'] : '# MMS Mgmt Wi-Fi disabled; wired management VLAN remains on the management access port',
        ]));
    }

    public function generateAccessPointGuide(): string
    {
        return implode("\n", [
            'Recommended SSID and VLAN plan',
            '',
            'MMS Hotspot',
            '- Security: Open',
            '- VLAN: 20',
            '- Purpose: customer captive portal access',
            '',
            'MMS Staff',
            '- Security: WPA2/WPA3 password',
            '- VLAN: 30',
            '- Purpose: tenant/admin devices',
            '',
            'MMS POS',
            '- Security: WPA2/WPA3 password',
            '- VLAN: 50',
            '- Purpose: POS terminals registered in MMS Radius',
            '- Hidden SSID: optional, not a security replacement',
            '',
            'MMS Mgmt',
            '- Security: strong WPA2/WPA3 or wired-only',
            '- VLAN: 10',
            '- Purpose: router, AP, switch, and Pi management',
            '',
            'Use Ruijie/Omada-style APs for multi-SSID VLAN zones. Use Wavlink for extra coverage only unless the exact model supports VLAN-per-SSID tagging.',
        ]);
    }

    public function generateLoginTemplate(): string
    {
        $portalUrl = $this->portalUrl();

        return <<<HTML
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Opening hotspot portal</title>
</head>
<body style="font-family: system-ui, sans-serif; padding: 24px;">
    <h1>Opening internet access</h1>
    <p>If nothing happens, use the button below.</p>
    <p><a id="portal-link" href="#">Continue to internet packages</a></p>

    <script>
        var portal = '{$portalUrl}'
            + '?mac=' + encodeURIComponent('\$(mac)')
            + '&nasid=' + encodeURIComponent('\$(identity)')
            + '&link-login=' + encodeURIComponent('\$(link-login)')
            + '&link-login-only=' + encodeURIComponent('\$(link-login-only)')
            + '&link-orig=' + encodeURIComponent('\$(link-orig)');

        document.getElementById('portal-link').href = portal;
        window.location.replace(portal);
    </script>
</body>
</html>
HTML;
    }

    public function portalUrl(): string
    {
        $configuredUrl = config('services.mikrotik.portal_url');

        return $configuredUrl
            ? rtrim((string) $configuredUrl, '/')
            : rtrim(config('app.url'), '/').'/hotspot/portal';
    }

    /**
     * The URL a router fetches (via `/tool fetch` -- see
     * RouterOsConnectionService::pushHotspotLoginPage()/pushNetworkLoginPage())
     * to replace its default local hotspot login page with the redirect stub
     * below. Built from the same host as portalUrl() rather than Laravel's
     * own route()/APP_URL, so it stays correct if HOTSPOT_PORTAL_URL is
     * configured to a different public host than APP_URL.
     *
     * $network (2026-09-27, "not allowed on this network" for unregistered
     * POS/Staff/Mgmt devices) is only ever 'pos'/'staff'/'mgmt' -- omitted
     * entirely for the customer hotspot's own login page, which stays byte-
     * identical to before this feature existed. It's baked into the
     * generated stub's own redirect target (see hotspotLoginPageHtml()), not
     * used by this URL itself beyond selecting which stub variant to fetch.
     */
    public function loginPageUrl(?string $network = null): string
    {
        $portalUrl = $this->portalUrl();
        $host = parse_url($portalUrl, PHP_URL_HOST) ?: config('services.mikrotik.hotspot_dns_name');
        $scheme = parse_url($portalUrl, PHP_URL_SCHEME) ?: 'https';
        $query = $network ? '?network='.$network : '';

        return $scheme.'://'.$host.'/hotspot/login-page'.$query;
    }

    /**
     * 2026-10-02: the customer-facing self-service link (and its QR code) for
     * one router -- lets someone who already has real internet (post-trial,
     * or a returning customer on their own data) reach the package/voucher
     * page again without the mac/nasid query params only a captive-portal
     * redirect provides (see PortalController::connect()). Deliberately a
     * plain string replace rather than parse_url()-ing portalUrl() apart
     * into scheme+host and reassembling -- a first version did exactly that
     * and silently dropped a non-default port (parse_url(..., PHP_URL_HOST)
     * never includes one), which only ever showed up against a local/dev
     * APP_URL like http://127.0.0.1:8000; production's real domain over
     * standard https masked it. This also sidesteps loginPageUrl()'s
     * hotspot_dns_name fallback on purpose -- that name only ever resolves
     * via MikroTik's own local DNS interception for a still-unauthenticated
     * device on this one router's network, never via real public DNS, so
     * it would be the wrong host for a link meant to be scanned or
     * bookmarked and opened from anywhere.
     */
    public function connectUrl(Router $router): string
    {
        $portalUrl = $this->portalUrl();
        $suffix = '/hotspot/portal';

        $base = str_ends_with($portalUrl, $suffix)
            ? substr($portalUrl, 0, -strlen($suffix))
            : $portalUrl;

        return rtrim($base, '/').'/hotspot/go/'.$router->public_token;
    }

    /**
     * 2026-11-10: the "pay to renew" link emailed to a PPPoE subscriber
     * nearing/past expiry (PppoeExpiryReminderMail/PppoeRenewalController)
     * -- same base-host resolution and public_token precedent as
     * connectUrl() above, just keyed to a PppoeSubscriber instead of a
     * Router, since it has to resolve from an email client on any
     * network, not a captive-portal redirect.
     */
    public function pppoeRenewalUrl(PppoeSubscriber $subscriber): string
    {
        $portalUrl = $this->portalUrl();
        $suffix = '/hotspot/portal';

        $base = str_ends_with($portalUrl, $suffix)
            ? substr($portalUrl, 0, -strlen($suffix))
            : $portalUrl;

        return rtrim($base, '/').'/pppoe/renew/'.$subscriber->public_token;
    }

    /**
     * The router's local flash/hotspot login.html is otherwise MikroTik's
     * stock form, which would let customers "log in" against RouterOS's own
     * hotspot server directly -- never reaching this app's portal, payment
     * gateways, or RADIUS provisioning at all. RouterOS doesn't redirect
     * hotspot logins to an external URL on its own; the html-directory file
     * has to do that itself. This is a minimal stub that carries MikroTik's
     * own login-time variables ($(mac)/$(identity)/$(link-login)/
     * $(link-login-only)/$(link-orig) -- substituted by RouterOS when it
     * serves the file, not by this app) straight into the real portal URL.
     * It has no per-router content -- every router fetches the exact same
     * file, since there's only one portal host per install -- see
     * loginPageUrl()/pushHotspotLoginPage().
     *
     * $(link-login-only) is the critical one, confirmed live 2026-09-22 as
     * the actual root cause of a customer-facing redirect loop: this stub
     * never captured it at all (an oversight since this file was first
     * written -- neither the code nor this docblock ever mentioned it), so
     * PortalController::mikrotikLoginUrl()'s own preference for
     * link-login-only over link-login (it checks link-login-only first) was
     * never actually reachable -- every login attempt fell back to
     * link-login, MikroTik's standard interactive login endpoint, which
     * expects the router's own CHAP-challenge page flow rather than a
     * directly-submitted plain username/password. link-login-only is
     * MikroTik's documented endpoint specifically for external/automated
     * login pages like this one, accepting a plain username/password
     * directly with no challenge handshake required -- exactly what
     * hotspot.access-granted.blade.php submits.
     *
     * $network (2026-09-27) bakes an extra `&network=pos|staff|mgmt` onto
     * the generated redirect target -- the one signal PortalController::show()
     * needs to tell "this request came through the POS/Staff/Mgmt MAC-auth
     * hotspot" apart from the open customer hotspot, so an unregistered
     * device on one of those networks can be told plainly it's not allowed
     * on this network instead of being offered a package to buy. Omitted
     * entirely (the default) for the customer hotspot's own login page,
     * which stays byte-identical to before this existed.
     */
    /**
     * The link a voucher's QR code encodes (2026-12-18, Phase 5): the
     * router's own sign-in page, which forwards the code to the portal so
     * it opens pre-filled. Only resolves for a phone already joined to the
     * hotspot Wi-Fi -- exactly when the code is useful.
     */
    public static function voucherQrUrl(string $code): string
    {
        return 'http://'.config('services.mikrotik.hotspot_dns_name').'/login?voucher='.rawurlencode($code);
    }

    public function hotspotLoginPageHtml(?string $network = null): string
    {
        $portal = $this->portalUrl();
        $networkQuery = $network ? "\n            + '&network=".$network."'" : '';

        return <<<HTML
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Opening hotspot portal</title>
</head>
<body style="font-family: system-ui, sans-serif; padding: 24px;">
    <h1>Opening internet access</h1>
    <p>If nothing happens, use the button below.</p>
    <p><a id="portal-link" href="#">Continue to internet packages</a></p>

    <script>
        var portal = '{$portal}'
            + '?mac=' + encodeURIComponent('\$(mac)')
            + '&nasid=' + encodeURIComponent('\$(identity)')
            + '&link-login=' + encodeURIComponent('\$(link-login)')
            + '&link-login-only=' + encodeURIComponent('\$(link-login-only)')
            + '&link-orig=' + encodeURIComponent('\$(link-orig)'){$networkQuery};

        // A voucher QR code opens /login?voucher=CODE; pass the code on so
        // the portal can pre-fill it (2026-12-18).
        var voucherMatch = window.location.search.match(/[?&]voucher=([A-Za-z0-9-]+)/);
        if (voucherMatch) {
            portal += '&voucher=' + encodeURIComponent(voucherMatch[1]);
        }

        document.getElementById('portal-link').href = portal;
        window.location.replace(portal);
    </script>
</body>
</html>
HTML;
    }

    private function profileDefaults(string $profile): array
    {
        return match ($profile) {
            'small_hotspot' => [
                'wan1' => 'ether1',
                'wan2' => 'ether8',
                'trunk_port' => 'ether2',
                'download_limit' => '80M',
                'upload_limit' => '15M',
            ],
            'pppoe_isp' => [
                'wan1' => 'ether1',
                'wan2' => 'ether8',
                'trunk_port' => 'ether2',
                'download_limit' => '150M',
                'upload_limit' => '25M',
            ],
            default => [
                'wan1' => 'ether1',
                'wan2' => 'ether8',
                'trunk_port' => 'ether2',
                'download_limit' => '120M',
                'upload_limit' => '20M',
            ],
        };
    }

    /**
     * Public so RouterOsConnectionService::ensurePosInfrastructure() can read
     * the exact same defaulted pos_vlan/pos_gateway/pos_pool/pos_network
     * values generatePosScript() itself uses, rather than a second, narrower
     * copy of these defaults that could drift from this one -- the same
     * "two places must not disagree" concern that's bitten this codebase
     * before (see the SSID-defaults-array story elsewhere in CLAUDE.md).
     */
    /** Comment that tags this app's own anti-tethering mangle rule. */
    public const ANTI_TETHERING_COMMENT = 'mms-anti-tethering';

    /**
     * Hotspot sharing prevention (2026-12-18, Phase 5). Packets leaving the
     * router towards hotspot customers get TTL=1. A phone that re-shares its
     * connection (hotspot/tethering) has to forward them one more hop, which
     * drops the TTL to 0, so the shared device gets nothing -- the standard
     * MikroTik technique. When off, any earlier rule is removed again, so
     * flipping the setting back is safe to re-paste.
     *
     * @return list<string>
     */
    public function antiTetheringLines(array $settings): array
    {
        if (! ($settings['prevent_tethering'] ?? false)) {
            return ['', '# Hotspot sharing prevention is off', '/ip firewall mangle remove [find comment="'.self::ANTI_TETHERING_COMMENT.'"]'];
        }

        return [
            '',
            '# Hotspot sharing prevention: customers can\'t re-share their connection',
            $this->guardedAdd(
                '/ip firewall mangle find comment="'.self::ANTI_TETHERING_COMMENT.'"',
                '/ip firewall mangle add chain=postrouting out-interface=vlan-hotspot action=change-ttl new-ttl=set:1 passthrough=yes comment="'.self::ANTI_TETHERING_COMMENT.'"'
            ),
        ];
    }

    /**
     * The shop's content filter (2026-12-26), see App\Support\ContentFilter.
     * Clears this app's own entries first, then adds the current list, so
     * re-pasting is safe. RouterOS 6 has no NXDOMAIN/match-subdomain static
     * entries, so it only gets the filtering DNS servers.
     *
     * @return list<string>
     */
    public function contentFilterLines(Router $router, array $settings): array
    {
        $wanted = ContentFilter::effective($router->shop);
        $comment = ContentFilter::COMMENT;

        $lines = [
            '',
            $wanted['active'] ? '# Content filter: blocked websites for this shop' : '# Content filter is off',
            '/ip dns static remove [find comment="'.$comment.'"]',
            '/ip firewall filter remove [find comment="'.$comment.'"]',
        ];

        if (! $wanted['active']) {
            return $lines;
        }

        if ((string) ($settings['ros_version'] ?? '7') !== '6') {
            foreach ($wanted['domains'] as $domain) {
                $lines[] = '/ip dns static add name='.$domain.' type=NXDOMAIN match-subdomain=yes comment="'.$comment.'"';
            }
        }

        $lines[] = '/ip firewall filter add chain=forward in-interface=vlan-hotspot protocol=tcp dst-port=853 action=drop comment="'.$comment.'"';
        $lines[] = '/ip dns cache flush';

        return $lines;
    }

    public function provisioningSettings(Router $router, string $profile): array
    {
        $settings = array_filter(
            (array) $router->provisioning_settings,
            fn ($value): bool => $value !== null && $value !== ''
        );
        $profile = (string) ($settings['profile'] ?? $profile);

        $defaults = [
            'profile' => array_key_exists($profile, $this->infrastructureProfiles()) ? $profile : 'starlink_plaza',
            'wan1' => $this->profileDefaults($profile)['wan1'],
            'wan2' => $this->profileDefaults($profile)['wan2'],
            'trunk_port' => $this->profileDefaults($profile)['trunk_port'],
            'builtin_wifi_interface' => 'wifi1',
            'wireless_driver' => 'wifi',
            // See RouterManagementService::defaultProvisioningSettings()'s
            // matching entry for the full docblock -- a dual-band router's
            // second physical radio, blank for every single-radio router.
            'builtin_wifi_interface_2' => '',
            'hotspot_ssid_2' => '',
            'pi_port' => 'ether3',
            'hotspot_ssid' => 'MMS Hotspot',
            'pos_ssid' => 'MMS POS',
            'mgmt_wifi_ssid' => 'MMS Mgmt',
            'staff_wifi_password' => 'MmsStaff2026!',
            'pos_wifi_password' => 'MmsPos2026!',
            'mgmt_wifi_password' => 'MmsMgmt2026!',
            'download_limit' => $this->profileDefaults($profile)['download_limit'],
            'upload_limit' => $this->profileDefaults($profile)['upload_limit'],
            'mgmt_vlan' => 10,
            'hotspot_vlan' => 20,
            'staff_vlan' => 30,
            'pppoe_vlan' => 40,
            'pos_vlan' => 50,
            'mgmt_gateway' => '192.168.10.1/24',
            'mgmt_network' => '192.168.10.0/24',
            'mgmt_pool' => '192.168.10.10-192.168.10.250',
            'hotspot_gateway' => '10.5.50.1/23',
            'hotspot_network' => '10.5.50.0/23',
            'hotspot_pool' => '10.5.50.10-10.5.51.250',
            'staff_gateway' => '192.168.30.1/24',
            'staff_network' => '192.168.30.0/24',
            'staff_pool' => '192.168.30.10-192.168.30.250',
            'pos_gateway' => '192.168.50.1/24',
            'pos_network' => '192.168.50.0/24',
            'pos_pool' => '192.168.50.10-192.168.50.250',
            'pppoe_gateway' => '172.16.40.1/24',
            'pppoe_network' => '172.16.40.0/24',
            'pppoe_pool' => '172.16.40.10-172.16.40.250',
            'lan_vlan' => 60,
            'lan_gateway' => '172.16.60.1/24',
            'lan_network' => '172.16.60.0/24',
            'lan_pool' => '172.16.60.10-172.16.60.250',
            'lan_download_limit' => '10M',
            'lan_upload_limit' => '10M',
            'enable_builtin_wifi' => false,
            'enable_staff' => true,
            'enable_mgmt_wifi' => false,
            'enable_mgmt_mac_auth' => false,
            'enable_pos' => true,
            'enable_pppoe' => $profile !== 'small_hotspot',
            'enable_lan' => false,
            'enable_realtime_qos' => true,
            'enable_second_wan' => false,
            'skip_wired_mgmt_port' => false,
            'skip_vlan_trunk' => false,
        ];

        $merged = array_replace($defaults, $settings);

        // Mirrors RouterManagementService::normalizeProvisioningSettings()'s
        // own post-merge override exactly -- this is the "two defaults
        // arrays must not disagree" gotcha this file already documents
        // repeatedly: $settings above has already had pi_port/trunk_port
        // filtered out (they're genuinely blank once skip_wired_mgmt_port/
        // skip_vlan_trunk is on), so the array_replace() just above would
        // otherwise silently refill them from $defaults every time a
        // script is generated.
        if ($merged['skip_wired_mgmt_port']) {
            $merged['pi_port'] = '';
        }

        if ($merged['skip_vlan_trunk']) {
            $merged['trunk_port'] = '';
            $merged['extra_trunk_ports'] = '';
        }

        return $merged;
    }

    private function builtinWifiBridgeVlanLines(array $settings, string $lanBridgeName, string $taggedPorts, string $hotspotWifiInterface, string $staffWifiInterface, string $posWifiInterface, string $mgmtWifiInterface): array
    {
        $mgmtUntagged = implode(',', array_filter([
            $settings['pi_port'],
            $settings['enable_mgmt_wifi'] ? $mgmtWifiInterface : null,
            ...$this->extraPortInterfaces($settings, 'extra_mgmt_ports'),
        ]));
        $hotspotUntagged = implode(',', array_filter([$hotspotWifiInterface, ...$this->extraPortInterfaces($settings, 'extra_hotspot_ports')]));
        $staffUntagged = implode(',', array_filter([$staffWifiInterface, ...$this->extraPortInterfaces($settings, 'extra_staff_ports')]));
        $posUntagged = implode(',', array_filter([$posWifiInterface, ...$this->extraPortInterfaces($settings, 'extra_pos_ports')]));
        // PPPoE has no virtual Wi-Fi SSID at all (it's dial-up, not a shared
        // access-port VLAN by default) -- but it can still gain extra untagged
        // access ports the same way Staff/POS do, so it's tagged-only only
        // when no extra ports are configured, matching taggedVlans's own
        // "pull the VLAN ID out of the shared catch-all only when it actually
        // has extras" reasoning in the no-wifi branch below.
        $pppoeExtraPorts = $this->extraPortInterfaces($settings, 'extra_pppoe_ports');
        $pppoeUntagged = implode(',', $pppoeExtraPorts);
        $pppoeLine = $settings['enable_pppoe']
            ? ($pppoeUntagged !== ''
                ? $this->untaggedVlanLine($lanBridgeName, $taggedPorts, $pppoeUntagged, $settings['pppoe_vlan'])
                : $this->taggedVlanLine($lanBridgeName, $taggedPorts, $settings['pppoe_vlan']))
            : null;

        // The pure LAN port has no virtual Wi-Fi SSID at all -- wired-only,
        // the same reasoning as PPPoE just above -- so it's tagged-only
        // unless it has extra untagged access ports configured.
        $lanExtraPorts = $this->extraPortInterfaces($settings, 'extra_lan_ports');
        $lanUntagged = implode(',', $lanExtraPorts);
        $lanLine = $settings['enable_lan']
            ? ($lanUntagged !== ''
                ? $this->untaggedVlanLine($lanBridgeName, $taggedPorts, $lanUntagged, $settings['lan_vlan'])
                : $this->taggedVlanLine($lanBridgeName, $taggedPorts, $settings['lan_vlan']))
            : null;

        return array_filter([
            $this->untaggedVlanLine($lanBridgeName, $taggedPorts, $mgmtUntagged, $settings['mgmt_vlan']),
            $this->untaggedVlanLine($lanBridgeName, $taggedPorts, $hotspotUntagged, $settings['hotspot_vlan']),
            $settings['enable_staff'] ? $this->untaggedVlanLine($lanBridgeName, $taggedPorts, $staffUntagged, $settings['staff_vlan']) : null,
            $settings['enable_pos'] ? $this->untaggedVlanLine($lanBridgeName, $taggedPorts, $posUntagged, $settings['pos_vlan']) : null,
            $pppoeLine,
            $lanLine,
            '# If your AP/switch also needs tagged Staff/PPPoE/POS/LAN VLANs, keep the tagged ports above and use these virtual SSIDs only for MikroTik built-in Wi-Fi testing.',
        ]);
    }

    /**
     * Guarded sibling of taggedVlanLine() for the "untagged=..." shape --
     * same confirmed-live "failure: vlan already added" collision, same fix.
     */
    private function untaggedVlanLine(string $lanBridgeName, string $taggedPorts, string $untagged, int|string $vlan): string
    {
        return $this->guardedAdd(
            '/interface bridge vlan find bridge='.$lanBridgeName.' vlan-ids='.$vlan,
            '/interface bridge vlan add bridge='.$lanBridgeName.' tagged='.$taggedPorts.' untagged='.$untagged.' vlan-ids='.$vlan
        );
    }

    private function taggedVlanLine(string $lanBridgeName, string $taggedPorts, int|string $vlan): string
    {
        // Guarded for the same confirmed-live reason as every other
        // interface-creation line above, one trap message later: RouterOS's
        // bridge-vlan table has no unique "name" to collide on, so a
        // duplicate entry fails with its own distinct "failure: vlan
        // already added" rather than "already have interface with such
        // name" -- but it's the identical root cause (this script isn't
        // idempotent, and an earlier attempt already got this far before
        // failing on something further down, which this whole guard pass
        // has been progressively fixing one trap message at a time).
        return $this->guardedAdd(
            '/interface bridge vlan find bridge='.$lanBridgeName.' vlan-ids='.$vlan,
            '/interface bridge vlan add bridge='.$lanBridgeName.' tagged='.$taggedPorts.' vlan-ids='.$vlan
        );
    }

    /**
     * The interface names in a comma-separated "extra ports" string
     * (e.g. "ether5,ether6,ether7") -- trims and drops empty entries. Needs
     * no awareness of picker vs. advanced mode: RouterManagementService's
     * derivePortInterfaceNames() has already normalized $settings[$key]
     * into this shape by the time this service ever sees it, exactly like
     * the singular trunk_port/pi_port fields already work.
     *
     * @return list<string>
     */
    private function extraPortInterfaces(array $settings, string $key): array
    {
        return collect(explode(',', (string) ($settings[$key] ?? '')))
            ->map(fn (string $piece): string => trim($piece))
            ->filter(fn (string $piece): bool => $piece !== '')
            ->values()
            ->all();
    }

    /**
     * 2026-10-14, direct request after a live incident needing a genuine
     * second AP-facing trunk port: this app only ever modeled one
     * (trunk_port/trunk_port_number). extra_trunk_port_numbers/
     * extra_trunk_ports is the plural sibling, mirroring
     * extra_mgmt_port_numbers' exact shape -- every trunk port (the
     * singular required one plus any extras) gets tagged onto every VLAN
     * identically, so every `tagged=` line this file builds needs the full
     * combined list, not just the one singular trunk_port. Made public
     * 2026-10-15 so RouterOsConnectionService::syncTrunkPorts() reads this
     * exact same desired set live -- the same "one source of truth" reasoning
     * already applied to provisioningSettings()/portConflictRule() elsewhere
     * in this file, so the live sync can never silently disagree with what
     * the script generator itself would produce.
     */
    public function trunkPortsCsv(array $settings): string
    {
        // array_filter here (2026-12-13, skip_vlan_trunk) is what lets
        // this return a genuinely empty string once trunk_port is blanked
        // -- without it, [''] merged with an empty extras list would
        // implode into '' anyway on its own, but the real purpose is
        // stopping a blank trunk_port from ever surviving INTO the merge
        // as a stray element once extra ports ARE present (e.g. trunk
        // skipped but somehow an extra trunk port lingers) -- consumers
        // join this value onto the bridge name with their own comma, so
        // a non-empty CSV here must never start with an empty segment.
        return implode(',', array_filter(array_merge(
            [$settings['trunk_port']],
            $this->extraPortInterfaces($settings, 'extra_trunk_ports')
        )));
    }

    /**
     * Wraps a RouterOS `/add` command in the standard
     * `:if ([:len [<existence-check>]] = 0) do={ <command> }` idempotency
     * guard this file already uses inline for Bootstrap Script's own WAN
     * interface list lines -- pulled into a shared helper 2026-10-15 to
     * apply the identical pattern to Fresh Infrastructure Script's bridge
     * and bridge-port creation, confirmed live necessary for the same
     * reason: a router that's had this script partially applied before
     * (it's deliberately not idempotent end-to-end) already has these
     * specific objects, and an unguarded `/add` fails outright on the next
     * push attempt. `$existenceCheck` is a RouterOS `find` expression
     * (without the surrounding `[...]`) -- e.g. `/interface bridge port
     * find interface=ether2`.
     */
    private function guardedAdd(string $existenceCheck, string $command): string
    {
        return ':if ([:len ['.$existenceCheck.']] = 0) do={ '.$command.' }';
    }

    /**
     * Inverse of guardedAdd() -- only runs when the existence check DOES
     * find something, for the "remove this if it's already there" shape
     * (e.g. removing a slave wifi interface so a master radio's own
     * reconfiguration isn't blocked by it, see builtinWifiLines() above).
     */
    private function guardedRemove(string $existenceCheck, string $removeCommand): string
    {
        return ':if ([:len ['.$existenceCheck.']] > 0) do={ '.$removeCommand.' }';
    }

    /**
     * Wraps an otherwise-independent block of commands in RouterOS's
     * `:do {} on-error={}` exception handling, so a failure inside never
     * aborts the rest of the overall script -- confirmed live 2026-12-09 that
     * this is a real, not theoretical, risk: `/system/script/run` aborts
     * everything after the first unguarded trap, and a WAN setup line
     * referencing a `$wan1` port name that didn't exist on a specific board
     * took out the entire rest of `generateFreshInfrastructureScript()` with
     * it -- including the bridge-port re-attachment that used to come AFTER
     * WAN setup, leaving every port `clearFactoryBridgePortCollisions()` had
     * just pulled out of the factory bridge orphaned from any bridge at all,
     * with no path back into the router short of a physical reset. Fixed two
     * ways together: the bridge/VLAN restoration itself was reordered to run
     * BEFORE WAN setup (see the comment at that block), and WAN setup itself
     * is wrapped here -- scoped to WAN specifically, since it's genuinely
     * non-critical to the admin's own access to the router, unlike bridge/
     * VLAN/firewall setup. A blanket on-error wrap around the whole script
     * would also hide real errors in those other sections, which is why this
     * stays a narrow, deliberately-scoped helper rather than the default.
     *
     * @param  list<string>  $lines
     */
    private function wrapNonCritical(array $lines, string $logMessage): string
    {
        return ":do {\n    ".implode("\n    ", $lines)."\n} on-error={ :log warning \"".$logMessage.'" }';
    }

    /**
     * Like guardedAdd(), but specifically for `/interface bridge port add` --
     * confirmed live 2026-12-10 that a plain interface-only existence check
     * (guardedAdd's usual shape) is not safe here. A physical interface can
     * only ever be a bridge-port member of ONE bridge at a time in RouterOS,
     * but `clearFactoryBridgePortCollisions()` (the step that removes a port
     * from RouterOS's own factory-default bridge) is a SEPARATE live-API
     * call the "Push via API" button performs before uploading/running this
     * script -- it is not part of the script's own text. Pasting this script
     * directly on a router whose ports are still on the factory bridge (the
     * only path available when WireGuard isn't up yet, or simply pasting by
     * hand) never runs that step at all, so every port still has an existing
     * bridge-port row -- just on the WRONG bridge. guardedAdd()'s plain
     * `/interface bridge port find interface=$x` existence check matched
     * that stale factory-bridge row and concluded "already a member,
     * nothing to do," silently skipping the add to bridge-lan entirely --
     * confirmed directly: every port stayed on `bridge=bridge` with its
     * factory `pvid=1`, which is the actual explanation for "the management
     * port only works when VLAN 10 is explicitly tagged" and related
     * symptoms. Scopes the existence check to the specific bridge, and
     * removes any existing bridge-port row for that interface first when
     * it's on the wrong bridge (or missing entirely) -- RouterOS won't let
     * an interface join a second bridge while still a member of another, so
     * fixing the existence check alone isn't enough on its own.
     */
    private function guardedBridgePortAdd(string $bridge, string $interface, string $addCommand): string
    {
        return ':if ([:len [/interface bridge port find interface='.$interface.' bridge='.$bridge.']] = 0) do={ '
            .':if ([:len [/interface bridge port find interface='.$interface.']] > 0) do={ /interface bridge port remove [find interface='.$interface.'] }; '
            .$addCommand.' }';
    }

    /**
     * Enables every physical port this router actually assigned a role
     * (WAN/trunk/pi/any extra_* list), and disables every other port up to
     * port_count. Direct live report, 2026-12-14, right after real
     * zero-touch provisioning: "now how do we handle unassigned port i
     * notice it goes result to the default network 192.168.88.0" --
     * confirmed by reading this whole method: a port never explicitly
     * assigned a role was simply left exactly where RouterOS's factory
     * defaults put it, a member of the factory bridge (literally named
     * "bridge"), which still has its own IP address (192.168.88.1) and
     * DHCP server fully active since nothing above this ever tears either
     * down. That made an unclaimed port a live, unmanaged, unfirewalled
     * second network on every router, indefinitely -- not a choice the
     * admin made, just a gap nobody ever closed.
     *
     * RouterPortLayout::bucketAssignments() is the exact same single
     * source of truth the wizard's own drag-and-drop port mapper and
     * RouterManagementService::portConflictRule() already trust for
     * "which port belongs to which role" -- reusing it here means this
     * can never silently disagree with what the rest of this script just
     * wired up (including skip_vlan_trunk/skip_wired_mgmt_port/
     * enable_second_wan/enable_staff/enable_pos/enable_pppoe/enable_lan
     * all correctly freeing a port back up when their own feature is off,
     * since bucketAssignments() already encodes every one of those gates).
     *
     * Each line is wrapped in its OWN `:do{}on-error={}` -- not one shared
     * block -- deliberately: a port_count set higher than this board's
     * real hardware (e.g. the default 8 on a 5-port RB750Gr3) must not let
     * one nonexistent etherN's trap abort processing of every OTHER port,
     * the same way an unguarded trap aborts the rest of the whole script
     * elsewhere in this file. A port that genuinely doesn't exist on this
     * hardware is a harmless no-op either way. Re-enabling an assigned
     * port (not just skipping it) matters on a re-provisioning run too --
     * a port this same feature disabled on an earlier push, later
     * reassigned a role and re-pushed, must come back up, since a
     * disabled /interface ethernet can never pass traffic no matter how
     * correctly its bridge/VLAN membership is configured.
     *
     * @param  array<string, mixed>  $settings
     * @return list<string>
     */
    private function portHygieneLines(array $settings): array
    {
        $portCount = max(1, (int) ($settings['port_count'] ?? 8));
        $assignedPortNumbers = collect(RouterPortLayout::bucketAssignments($settings))
            ->flatten()
            ->map(fn ($portNumber) => (int) $portNumber)
            ->unique()
            ->all();

        $lines = [
            '',
            '# Port hygiene: enable every assigned role\'s port, disable everything else --',
            '# prevents an unclaimed port from staying live on RouterOS\'s own factory 192.168.88.0/24 network.',
        ];

        for ($portNumber = 1; $portNumber <= $portCount; $portNumber++) {
            $interfaceName = RouterPortLayout::interfaceName($portNumber);
            $disabled = in_array($portNumber, $assignedPortNumbers, true) ? 'no' : 'yes';
            $lines[] = ':do { /interface ethernet set '.$interfaceName.' disabled='.$disabled.' } on-error={}';
        }

        return $lines;
    }

    private function quote(?string $value): string
    {
        return str_replace('"', '\"', (string) $value);
    }

    /**
     * Which RouterOS wireless driver this router's radio uses (2026-12-25).
     * Newer boards use the "wifi" package (/interface wifi, wifi1); older
     * ones such as the RB951Ui only have the legacy wireless package
     * (/interface wireless, wlan1) even on RouterOS 7 -- a hardware fact,
     * not a RouterOS version one. A single /interface wifi command on such a
     * board fails the whole pasted script, so every wireless line in this
     * file goes through the helpers below. The mobile setup flow detects the
     * driver; pushFreshInfrastructureScript() also re-checks it live.
     */
    public function usesLegacyWireless(array $settings): bool
    {
        return ($settings['wireless_driver'] ?? 'wifi') === 'legacy';
    }

    private function wirelessMenu(array $settings): string
    {
        return $this->usesLegacyWireless($settings) ? '/interface wireless' : '/interface wifi';
    }

    /** A guarded security object/profile; a null password means open. */
    private function wifiSecurityAdd(array $settings, string $name, ?string $password): string
    {
        if ($this->usesLegacyWireless($settings)) {
            return $this->guardedAdd(
                '/interface wireless security-profiles find name='.$name,
                $password === null
                    ? '/interface wireless security-profiles add name='.$name.' mode=none'
                    : '/interface wireless security-profiles add name='.$name.' mode=dynamic-keys authentication-types=wpa2-psk wpa2-pre-shared-key="'.$this->quote($password).'"'
            );
        }

        return $this->guardedAdd(
            '/interface wifi security find name='.$name,
            $password === null
                ? '/interface wifi security add name='.$name.' authentication-types=""'
                : '/interface wifi security add name='.$name.' authentication-types=wpa2-psk,wpa3-psk passphrase="'.$this->quote($password).'"'
        );
    }

    /** The legacy driver has no separate configuration object: the SSID is set on the interface. */
    private function wifiConfigurationAdd(array $settings, string $name, string $ssid, string $security): string
    {
        if ($this->usesLegacyWireless($settings)) {
            return '# Legacy wireless driver: '.$name.' SSID is set directly on its interface below.';
        }

        return $this->guardedAdd(
            '/interface wifi configuration find name='.$name,
            '/interface wifi configuration add name='.$name.' mode=ap ssid="'.$this->quote($ssid).'" security='.$security.' country=Nigeria'
        );
    }

    /**
     * Configure a physical radio as the open hotspot SSID. For the wifi
     * driver the inline configuration.ssid/security fields must be set in
     * the same command as enabling (confirmed live 2026-12-09). The legacy
     * driver is enabled first as its own command, the way the standalone
     * generator's confirmed-working RB951Ui script does it.
     */
    private function masterRadioSet(array $settings, string $interface, string $configuration, string $ssid, string $security): string
    {
        if ($this->usesLegacyWireless($settings)) {
            return '/interface wireless enable [find default-name='.$interface.']'."\n"
                .'/interface wireless set [find default-name='.$interface.'] mode=ap-bridge ssid="'.$this->quote($ssid).'" security-profile='.$security.' disabled=no';
        }

        return '/interface wifi set [find default-name='.$interface.'] configuration='.$configuration.' configuration.ssid="'.$this->quote($ssid).'" security.authentication-types="" disabled=no';
    }

    /** A guarded virtual SSID attached to the physical radio. */
    private function virtualWifiAdd(array $settings, string $interface, string $master, string $configuration, string $ssid, string $security): string
    {
        if ($this->usesLegacyWireless($settings)) {
            return $this->guardedAdd(
                '/interface wireless find name='.$interface,
                '/interface wireless add name='.$interface.' master-interface='.$master.' mode=ap-bridge ssid="'.$this->quote($ssid).'" security-profile='.$security.' disabled=no'
            );
        }

        return $this->guardedAdd(
            '/interface wifi find name='.$interface,
            '/interface wifi add name='.$interface.' master-interface='.$master.' configuration='.$configuration.' disabled=no'
        );
    }

    /**
     * @return list<string>
     */
    private function wifiAccessListLines(Router $router, array $settings, string $interfaceVariable, string $ssidLabel, string $network): array
    {
        $devices = TrustedWifiDevice::query()
            ->where('shop_id', $router->shop_id)
            ->where('network', $network)
            ->get()
            ->filter(fn (TrustedWifiDevice $device): bool => $device->isCurrentlyActive());

        if ($devices->isEmpty()) {
            return [
                "# No trusted {$ssidLabel} devices registered in MMS Radius yet, so this SSID currently accepts anyone with the password.",
                "# Register devices under Trusted Wi-Fi Devices, then regenerate this script to restrict {$ssidLabel} to only those MAC addresses.",
            ];
        }

        $lines = [
            "# Only these MMS Radius-registered devices may join {$ssidLabel}, even with the correct password.",
            '# Verify access-list behavior on your exact RouterOS/wifi-package version before relying on it in production.',
        ];

        foreach ($devices as $device) {
            $comment = trim($device->device_name.($device->owner_name ? ' ('.$device->owner_name.')' : ''));
            $lines[] = $this->usesLegacyWireless($settings)
                ? '/interface wireless access-list add interface='.$interfaceVariable.' mac-address='.$device->mac_address.' authentication=yes forwarding=yes comment="'.$this->quote($comment).'"'
                : '/interface wifi access-list add interface='.$interfaceVariable.' mac-address='.$device->mac_address.' action=accept comment="'.$this->quote($comment).'"';
        }

        // Legacy driver: an entry with no MAC address matches every client.
        $lines[] = $this->usesLegacyWireless($settings)
            ? '/interface wireless access-list add interface='.$interfaceVariable.' authentication=no forwarding=no comment="Default-deny: only registered '.$ssidLabel.' devices may join"'
            : '/interface wifi access-list add interface='.$interfaceVariable.' action=reject comment="Default-deny: only registered '.$ssidLabel.' devices may join"';

        return $lines;
    }

    private function wireguardInterfaceLine(Router $router): string
    {
        $privateKey = $router->wireguard_private_key;
        $addCommand = filled($privateKey)
            ? '/interface wireguard add name=wg-saas listen-port=13231 mtu=1420 private-key="'.$this->quote($privateKey).'"'
            : '/interface wireguard add name=wg-saas listen-port=13231 mtu=1420';

        // Guarded for the same confirmed-live reason as every other
        // interface-creation line above -- generateBootstrapScript() already
        // creates wg-saas via wireguardProvisioningLines() during the
        // hand-pasted Bootstrap step, but generateFreshInfrastructureScript()
        // builds its own separate inline copy of this block (calling this
        // method directly, not through that shared helper) rather than
        // reusing it -- so a router onboarded the normal documented way
        // (Bootstrap pasted by hand first, Fresh Infrastructure Script
        // pushed via API afterward) always already has wg-saas by the time
        // this line runs, and an unguarded /add collided outright with
        // "failure: already have interface with such name."
        //
        // 2026-12-30: when wg-saas already exists, set this router's key on
        // it instead of skipping. A second setup attempt on a router that
        // wasn't factory-reset creates a new router record with a new key;
        // skipping kept the first attempt's key, so the tunnel came up as
        // the old record and the server could never log in. Setting the
        // same key on an already-working router changes nothing.
        if (blank($privateKey)) {
            return $this->guardedAdd('/interface wireguard find name=wg-saas', $addCommand);
        }

        return ':if ([:len [/interface wireguard find name=wg-saas]] = 0) do={ '.$addCommand.' } '
            .'else={ :do { /interface wireguard set [find name=wg-saas] private-key="'.$this->quote($privateKey).'" } on-error={} }';
    }

    /**
     * Whether this router's tunnel_mode expects a working WireGuard link at
     * all -- a `zerotier`-only router has no business dialing an endpoint
     * that can never handshake, so its script omits the WireGuard block
     * entirely rather than leaving it present-but-unused.
     */
    private function includesWireguard(Router $router): bool
    {
        return in_array($router->tunnel_mode, ['wireguard', 'wireguard_zerotier'], true);
    }

    /**
     * Whether this router's tunnel_mode includes the ZeroTier fallback.
     */
    private function includesZeroTier(Router $router): bool
    {
        return in_array($router->tunnel_mode, ['wireguard_zerotier', 'zerotier'], true);
    }

    /**
     * The 4-line WireGuard interface/peer/address block shared identically
     * across generateBootstrapScript()/generateScript()/generatePppoeScript()
     * -- empty when includesWireguard() is false.
     *
     * @return list<string>
     */
    private function wireguardProvisioningLines(Router $router): array
    {
        if (! $this->includesWireguard($router)) {
            return [];
        }

        $wgEndpoint = $this->wireguardEndpoint($router);
        $wgPublicKey = config('services.wireguard.public_key');

        return [
            '# WireGuard endpoint: '.$wgEndpoint['host'].':'.$wgEndpoint['port'].' ('.$wgEndpoint['source'].'). For a router on the same LAN as the backend server, this must be that server\'s current LAN IP.',
            $this->wireguardInterfaceLine($router),
            $this->wireguardPeerLine($wgPublicKey, $wgEndpoint['host'], $wgEndpoint['port']),
            $this->wireguardAddressLine($router),
        ];
    }

    /**
     * Guarded for the same confirmed-live reason as wireguardInterfaceLine()
     * itself -- generateFreshInfrastructureScript() pushed via the live API
     * after Bootstrap Script has already created wg-saas (the normal
     * onboarding order) hit RouterOS's generic "failure: entry already
     * exists" on this exact line, since a peer with this public-key already
     * exists on the interface. Guarding here also makes every other caller
     * of wireguardProvisioningLines() (Bootstrap/Hotspot/PPPoE scripts)
     * idempotent for free, for the same reason wireguardInterfaceLine()'s
     * own guard does.
     */
    private function wireguardPeerLine(string $wgPublicKey, string $endpointHost, int|string $endpointPort): string
    {
        return $this->guardedAdd(
            '/interface wireguard peers find interface=wg-saas public-key="'.$wgPublicKey.'"',
            '/interface wireguard peers add interface=wg-saas public-key="'.$wgPublicKey.'" endpoint-address='.$endpointHost.' endpoint-port='.$endpointPort.' allowed-address=10.8.0.1/32 persistent-keepalive=25s'
        );
    }

    /**
     * Guarded sibling of wireguardPeerLine() -- Bootstrap Script already
     * addresses wg-saas with this router's own wireguard_internal_ip, so an
     * unguarded second /ip address add here would be the next confirmed
     * collision in the same sequence.
     */
    private function wireguardAddressLine(Router $router, string $extra = ''): string
    {
        $address = $router->wireguard_internal_ip.'/24';
        $addCommand = '/ip address add address='.$address.' interface=wg-saas'.($extra !== '' ? ' '.$extra : '');

        // 2026-12-30: only acts when THIS router's address is missing, and
        // then replaces whatever stale address wg-saas had (a previous setup
        // attempt's record) instead of keeping it. A no-op on a router that
        // already has the right address.
        return ':if ([:len [/ip address find interface=wg-saas address="'.$address.'"]] = 0) do={ '
            .'/ip address remove [find interface=wg-saas]; '.$addCommand.' }';
    }

    /**
     * RouterOS has no native ZeroTier support before 7.5, and even then it's
     * a separate installable package restricted to ARM/ARM64 hardware --
     * this is a per-router opt-in (tunnel_mode), never assumed available.
     * The network joined here is a self-hosted controller on the Pi, not
     * ZeroTier Central -- see docs/zerotier-fallback-setup.md for why
     * (Central's free plan has no API access at all). A router's ZeroTier
     * node identity is generated locally the first time these lines run;
     * this app has no way to predict it in advance the way it does for
     * WireGuard keys, so the resulting node ID has to be read back
     * (`/zerotier print`) and entered into MMS Radius before it can be
     * authorized on the controller -- see RoutersIndex::fetchZeroTierNodeId().
     *
     * @return list<string>
     */
    /**
     * Confirmed live 2026-09-21: joining the network alone left the router with
     * no IP address bound to its ZeroTier interface at all, even after the
     * controller authorized it with an ipAssignments value -- that field is
     * only auto-pushed to the client when the network's own v4AssignMode.zt is
     * enabled, which this app deliberately leaves off (see
     * ZeroTierControllerService's docblock: the app assigns IPs explicitly via
     * $router->zerotier_ip instead of ZeroTier's own pool). Nothing applies
     * that IP to the interface on its own, unlike WireGuard's own address line
     * a few lines up -- this had no effect on the ZeroTier tunnel/authorization
     * status itself (both showed fine), only on whether anything could
     * actually reach the router's RouterOS API over it. "zerotier1" mirrors
     * ZeroTierControllerService::ZEROTIER_INSTANCE_NAME's "zt1" assumption --
     * confirmed true on the real hardware this was tested against (RouterOS
     * auto-numbers its first ZeroTier interface object this way), not
     * guaranteed universally.
     *
     * A second issue surfaced immediately after fixing the first, also
     * confirmed live 2026-09-21: "/zerotier interface add" returns control to
     * the next script line before RouterOS has actually finished registering
     * the resulting interface, so the very next line addressing it failed
     * outright ("input does not match any value of interface") even though
     * "zerotier1" was confirmed to be the correct, eventual name. `:delay 3s`
     * gives RouterOS time to finish before the address line runs -- a
     * generous, deliberately simple fixed wait rather than a polling loop,
     * since this only costs a few seconds once during bootstrap.
     *
     * A third issue, confirmed live 2026-11-14 during repeated zero-touch
     * testing against the same physical router: a plain `/system
     * reset-configuration` does NOT reliably clear this package's own
     * node identity/network-membership state, which appears to live
     * outside the configuration database that command wipes -- re-running
     * this script against the same physical router (a new Router DB row,
     * freshly re-provisioned) failed outright with RouterOS's own
     * "failure: duplicate network id in instance", since the router
     * already considered itself joined from a prior run. The `add` is now
     * guarded the same way the WAN interface-list line at the top of
     * generateBootstrapScript() already is -- skip it when a join for
     * this exact network already exists, rather than erroring.
     *
     * A fourth issue, confirmed live the same day: the `/ip address add`
     * line below has the identical problem -- a router that already has
     * this exact address bound (the common case once the phone's own
     * addZeroTierAddress() step has run during zero-touch provisioning)
     * fails outright with "failure: already have such address" on any
     * later re-push of a script containing this block. This one mattered
     * far more than it looks: confirmed live that RouterOS aborts the
     * REST of a script run via "/system/script/run" the moment any
     * unguarded command throws (unlike pasting the same lines one at a
     * time into an interactive terminal, where each line is its own
     * independent console command and a failure never stops the next
     * paste) -- so this single collision silently took out everything
     * after it in generateFreshInfrastructureScript()'s own output too
     * (the hotspot server object, firewall rules, staff/POS MAC-auth
     * hotspot servers never got created, even though the mgmt/hotspot/
     * staff/pos VLANs further down looked fine, self-healed separately by
     * hotspot:auto-provision-routers' own already-idempotent ensure*
     * Infrastructure() methods). Guarded the same way the network-join
     * line is.
     */
    private function zeroTierLines(Router $router): array
    {
        if (! $this->includesZeroTier($router)) {
            return [];
        }

        $networkId = config('services.zerotier.network_id');

        return array_filter([
            '',
            '# ZeroTier fallback tunnel. Requires the "zerotier" RouterOS package (RouterOS 7.5+,',
            '# ARM/ARM64 hardware ONLY -- upload the .npk and reboot BEFORE running this section;',
            '# see docs/zerotier-fallback-setup.md. Skip this whole block on MIPSBE/SMIPS boards.',
            '/zerotier enable zt1',
            ':if ([:len [/zerotier interface find network='.$networkId.']] = 0) do={ /zerotier interface add network='.$networkId.' instance=zt1 }',
            '# This router\'s ZeroTier node ID only exists after the line above runs. Retrieve it',
            '# with "/zerotier print" and enter it into MMS Radius so it can be authorized.',
            filled($router->zerotier_ip)
                ? ':delay 3s'
                : null,
            filled($router->zerotier_ip)
                // Confirmed live 2026-11-14: an unguarded /ip address add here
                // fails outright with "failure: already have such address" on
                // a router that's already had this exact address bound --
                // confirmed to happen via the phone's own addZeroTierAddress()
                // step during zero-touch provisioning, so any script including
                // this block that gets pushed/pasted again afterward (including
                // Fresh Infrastructure Script) hits this immediately. Worse,
                // since RouterOS aborts the REST of a script run via
                // "/system/script/run" the moment an unguarded command throws
                // (confirmed live the same day -- unlike pasting line-by-line
                // into an interactive terminal, where each line is its own
                // independent console command), this one collision silently
                // took out everything after it in the same script too (the
                // hotspot server object, firewall rules, staff/POS MAC-auth
                // hotspot servers). Guarded the same way the network-join line
                // above already is.
                ? ':if ([:len [/ip address find address='.$router->zerotier_ip.'/24 interface=zerotier1]] = 0) do={ /ip address add address='.$router->zerotier_ip.'/24 interface=zerotier1 comment="MMS Radius ZeroTier IP" }'
                : '# Once this router has a saved ZeroTier IP in MMS Radius, re-generate this script to add the "/ip address add ... interface=zerotier1" line -- without it, the tunnel and authorization can show fine while the RouterOS API is still unreachable over it.',
        ]);
    }

    /**
     * One `/radius add` line per enabled tunnel -- RouterOS's own RADIUS
     * client already fails over across multiple entries, tried in the order
     * they appear in `/radius print` (there is no `priority` property on
     * this menu at all -- confirmed live 2026-08-19: RouterOS rejected
     * `priority=1`/`priority=2` outright with "unknown parameter priority",
     * an assumption that had never actually been exercised against a real
     * router before that report). Correct failover order falls out for free
     * from emitting WireGuard's line before ZeroTier's line here -- as long
     * as an entry is never removed and blindly re-added, list order (and so
     * "try WireGuard before ZeroTier") is preserved with no explicit field
     * needed. See RouterOsConnectionService::syncRadiusClients() for the
     * live-API equivalent, which relies on the same "WireGuard already
     * exists, ZeroTier gets appended after it" ordering.
     *
     * @return list<string>
     */
    private function radiusClientLines(Router $router): array
    {
        // One entry per tunnel address, always hotspot+ppp, and only added when
        // missing (2027-01-01): a Fresh Infrastructure push that failed partway
        // and was retried every minute kept appending duplicates. The service
        // is the same for every script so whichever runs first serves both.
        $service = 'hotspot,ppp';
        $secret = $this->quote($router->shared_secret);
        $authPort = config('services.radius.auth_port');
        $acctPort = config('services.radius.acct_port');
        $lines = [];

        if ($this->includesWireguard($router)) {
            $address = config('services.radius.server_ip');
            $lines[] = $this->guardedAdd('/radius find address='.$address, '/radius add address='.$address.' secret="'.$secret.'" service='.$service.' authentication-port='.$authPort.' accounting-port='.$acctPort.' timeout=1000ms');
        }

        if ($this->includesZeroTier($router)) {
            $address = config('services.zerotier.pi_ip');
            $lines[] = $this->guardedAdd('/radius find address='.$address, '/radius add address='.$address.' secret="'.$secret.'" service='.$service.' authentication-port='.$authPort.' accounting-port='.$acctPort.' timeout=1000ms');
        }

        return $lines;
    }

    /**
     * The subnet(s) allowed to reach this router's RouterOS API -- must
     * include the ZeroTier /24 too once a router depends on that path, or
     * "Provision via API"/live monitoring/the ZeroTier-node-ID auto-fetch
     * button all silently fail: the tunnel itself works, but RouterOS's own
     * firewall still only trusts the WireGuard subnet. Public since
     * RouterOsConnectionService::syncApiServiceRestriction() reuses this
     * exact logic to keep an already-provisioned router's live firewall
     * trust-list in sync too, rather than only ever setting it once at
     * script time -- a router provisioned before ZeroTier was added to it
     * (or switched tunnel_mode afterward) never gets this updated
     * otherwise, since it's not part of any of the other live provisioning
     * steps.
     */
    public function apiServiceAddressRestriction(Router $router): string
    {
        $ranges = array_filter([
            $this->includesWireguard($router) ? '10.8.0.0/24' : null,
            $this->includesZeroTier($router) ? config('services.zerotier.ip_prefix').'.0/24' : null,
        ]);

        return implode(',', $ranges) ?: '10.8.0.0/24';
    }

    /**
     * Trusted sources for the router's own admin-facing services (Winbox,
     * WebFig on 80/443, SSH) -- unlike the API service above (only ever
     * reached over the WireGuard/ZeroTier tunnel by this app's own
     * automated calls), a human admin needs to reach these directly,
     * either remotely over the same tunnel or locally from the management
     * VLAN/Wi-Fi, so the router's own configured mgmt_network is trusted
     * here too.
     *
     * Confirmed live 2026-09-28, from a direct report of a phone connected
     * to the open customer hotspot Wi-Fi being able to discover and log
     * into the router via mobile Winbox using its IP: the hotspot VLAN's
     * own captive-portal firewall accept rule (chain=input, ports 80/443,
     * needed so hotspot clients can reach the login page RouterOS itself
     * serves) doubles as an open door to RouterOS's *own* WebFig admin
     * interface on those same ports, unless /ip service www/www-ssl are
     * separately restricted -- a hotspot customer could reach and log into
     * the router itself, not just the captive portal. This is a different,
     * IP-level gap from the earlier MAC-Telnet/Winbox-"Neighbors" Layer 2
     * bypass (see the MGMT-ACCESS interface list above) -- that fix left
     * `/ip service` entirely untouched. Winbox and SSH get the identical
     * restriction as a defense-in-depth backstop, even though the firewall
     * rules below don't explicitly open 8291/22 to client VLANs today.
     *
     * RouterOsConnectionService::syncManagementServiceRestriction() reuses
     * this exact logic to keep an already-provisioned router's live
     * restriction in sync too, the same reason apiServiceAddressRestriction()
     * above is public.
     *
     * @param  array<string, mixed>  $settings
     */
    public function managementServiceAddressRestriction(Router $router, array $settings): string
    {
        $ranges = array_filter(array_unique([
            $this->includesWireguard($router) ? '10.8.0.0/24' : null,
            $this->includesZeroTier($router) ? config('services.zerotier.ip_prefix').'.0/24' : null,
            $settings['mgmt_network'] ?? null,
        ]));

        return implode(',', $ranges) ?: (string) ($settings['mgmt_network'] ?? '192.168.10.0/24');
    }

    /**
     * The WireGuard endpoint a router's script should dial. Defaults to the
     * app-wide public endpoint (services.wireguard.endpoint_host/port), but
     * a router can override this -- the one case that needs it is a router
     * physically co-located with the Pi on the same LAN, where dialing the
     * public endpoint routes through NAT hairpin/loopback that many routers
     * don't support for UDP and the handshake silently never completes. The
     * override should be the Pi's LAN IP in that case.
     *
     * @return array{host: string, port: int, source: string}
     */
    private function wireguardEndpoint(Router $router): array
    {
        $hasOverride = filled($router->wireguard_endpoint_override_host);

        return [
            'host' => $hasOverride ? (string) $router->wireguard_endpoint_override_host : (string) config('services.wireguard.endpoint_host'),
            'port' => (int) ($router->wireguard_endpoint_override_port ?: config('services.wireguard.endpoint_port')),
            'source' => $hasOverride ? 'router local override' : 'default public endpoint',
        ];
    }

    /**
     * Provisions a RouterOS API user so MMS Radius can both pull live
     * bandwidth/Wi-Fi scan/topology data AND push live provisioning writes
     * (RADIUS client, hotspot profile, walled-garden, PPPoE profile/server --
     * see RouterOsConnectionService::provisionHotspot()/provisionPppoe()/
     * syncWalledGarden()) over the same WireGuard tunnel used for RADIUS --
     * no separate credential setup step. The API service is restricted to
     * the WireGuard subnet only. Verify the exact user-group policy flags
     * against your RouterOS version before relying on this in production;
     * policy syntax has shifted slightly across RouterOS 7 releases.
     *
     * Also provisions a second, deliberately minimal "viewer" account
     * (viewerUserProvisioningLines() below) -- a human login for Winbox/SSH/
     * WebFig, bundled into this same method so every one of this file's
     * script generators picks it up automatically without a second call
     * site to remember. Kept as a genuinely separate account from the one
     * above rather than widening this one's policy: that account's policy
     * explicitly denies winbox/ssh/web/local (see apiGroupPolicy()'s own
     * docblock) on a deliberate least-privilege decision this feature must
     * not quietly reopen.
     *
     * @return list<string>
     */
    private function apiUserProvisioningLines(Router $router, bool $disableFactoryAdmin = true): array
    {
        if (blank($router->api_password)) {
            return [
                '# No RouterOS API credentials generated yet for this router. Live monitoring, Wi-Fi scan, topology, and "Provision via API" stay unavailable until you re-save it in MMS Radius.',
            ];
        }

        $username = $this->quote($router->api_username ?: 'mmsradius-api');
        $password = $this->quote($router->api_password);
        $policy = $this->apiGroupPolicy();

        return [
            // Update-in-place if the group/user already exist (e.g. this script is
            // being re-run after "Regenerate credentials") instead of erroring on a
            // duplicate name and silently leaving the router with stale credentials.
            //
            // Wrapped in :do{...} on-error={} -- confirmed live 2026-12-08 via
            // pushFreshInfrastructureScript(): that path executes this whole
            // script AS mmsradius-api itself (the account the live API
            // connection authenticates as), and apiGroupPolicy() deliberately
            // denies that account the `policy` right (!policy) -- a RouterOS
            // user can never modify ANY group's policy (including its own)
            // without it, by design, the same way a user can't grant itself
            // rights it doesn't have. Reaching pushFreshInfrastructureScript()
            // at all already proves mmsradius-api is connected and working,
            // which means this group demonstrably already exists with a
            // correct policy -- so the `else` (set) branch is both
            // unnecessary and genuinely unrunnable in that one path, and was
            // aborting the entire rest of the script with "not enough
            // permissions (9)" before ever reaching mgmt/hotspot/staff/
            // pos/pppoe/lan setup. on-error={} changes nothing for the
            // paste-by-hand admin case (which has `policy` and succeeds
            // exactly as before) while letting the live-push case skip this
            // one unrunnable-but-redundant line instead of aborting.
            ':do { :if ([:len [/user group find name=mmsradius-api-group]] = 0) do={ /user group add name=mmsradius-api-group policy='.$policy.' comment="MMS Radius API provisioning access" } else={ /user group set [find name=mmsradius-api-group] policy='.$policy.' comment="MMS Radius API provisioning access" } } on-error={}',
            ':do { :if ([:len [/user find name="'.$username.'"]] = 0) do={ /user add name="'.$username.'" password="'.$password.'" group=mmsradius-api-group comment="MMS Radius API provisioning" } else={ /user set [find name="'.$username.'"] password="'.$password.'" group=mmsradius-api-group comment="MMS Radius API provisioning" } } on-error={}',
            '/ip service set api disabled=no port=8728 address='.$this->apiServiceAddressRestriction($router),
            ...$this->viewerUserProvisioningLines($router),
            ...($disableFactoryAdmin ? $this->disableFactoryAdminAccountLines($router) : []),
        ];
    }

    /**
     * Disables RouterOS's own factory "admin" account once mmsradius-api --
     * the account this app actually connects as -- is confirmed present.
     * Direct report, 2026-12-14, after real live zero-touch provisioning:
     * "I also notice the default admin is still active after setup." The
     * mobile zero-touch flow only ever uses the factory admin login as a
     * one-time bootstrap transport (HTTP Basic Auth to push
     * generateBootstrapScript()) -- nothing anywhere afterward ever touched
     * that account again. Unlike mmsradius-viewer (confirmed
     * `!sensitive,!write` above), the factory admin account has full,
     * unrestricted policy, so leaving it active indefinitely was a far
     * larger blast radius than either of this app's own dedicated accounts
     * if its password (often blank, or whatever was typed during zero-touch
     * setup) is ever guessed by anyone on the management network --
     * effectively an accidental, uncontrolled "backdoor" nobody chose.
     *
     * Deliberately conditional, not a blind disable: apiUserProvisioningLines()
     * above wraps its own mmsradius-api creation in `:do{}on-error={}`,
     * which silently swallows any failure, so running AFTER it in script
     * order is never proof the replacement account actually exists. This
     * explicitly re-checks for it first -- mirroring this file's own
     * "never remove the old path until the replacement is proven working"
     * discipline (e.g. the ZeroTier authorize-then-join flow,
     * RouterOsConnectionService::syncApiServiceRestriction()'s self-heal) --
     * and leaves admin alone (logging why) if mmsradius-api is missing for
     * any reason, rather than risk a router with no working privileged
     * account left at all.
     *
     * Safe regardless of delivery path: a human pasting this by hand is
     * already authenticated in their current terminal session (RouterOS
     * doesn't retroactively kill an already-open session just because its
     * account gets disabled mid-script), and "Push via API"
     * (pushFreshInfrastructureScript()) always connects as mmsradius-api
     * itself, never the factory admin -- the only place "admin" is ever
     * used as a live connecting credential is the mobile zero-touch flow's
     * own bootstrap push (generateBootstrapScript()), which therefore calls
     * apiUserProvisioningLines() with disableFactoryAdmin: false. It used
     * not to (2026-12-14 to 2026-12-30): disabling admin mid-run killed the
     * phone's own REST session and setup failed with "Session closed".
     * Idempotent either way: disabling an already-disabled (or already
     * renamed-away) account is a safe no-op.
     *
     * @return list<string>
     */
    private function disableFactoryAdminAccountLines(Router $router): array
    {
        if (blank($router->api_password)) {
            return [];
        }

        $username = $this->quote($router->api_username ?: 'mmsradius-api');

        return [
            '# Security hygiene: the factory default "admin" account is never used by this app',
            '# beyond a one-time bootstrap login -- disable it now that mmsradius-api/mmsradius-viewer exist.',
            ':do { :if ([:len [/user find name="'.$username.'" group=mmsradius-api-group]] > 0) do={ '
                .':if ([:len [/user find name=admin]] > 0) do={ /user disable [find name=admin] } '
                .'} else={ :log warning "MMS Radius: left the default admin account active -- mmsradius-api user was not found" } } on-error={}',
        ];
    }

    /**
     * A second RouterOS account distinct from mmsradius-api -- a human
     * login for Winbox/SSH/WebFig (2026-11-18, direct request to let
     * tenant_admin log in and look around without the ability to break
     * anything). RouterOS user-group policy has no concept of "write, but
     * only to this one menu" -- `write` is all-or-nothing across the whole
     * router -- so the only way to guarantee "no breaking changes" at the
     * RouterOS level itself is to deny `write` entirely here. A specific,
     * genuinely safe change like editing the hotspot SSID is instead
     * handled a completely different way -- RouterOsConnectionService::
     * applySsid() pushes that one narrow, catalogued change over the
     * existing mmsradius-api connection, server-side, so its safety comes
     * from this app's own scoped code rather than from a RouterOS
     * permission flag. See viewerGroupPolicy() for the exact policy.
     *
     * Winbox/SSH/web are already enabled and address-restricted to the
     * tunnel/mgmt subnets by managementServiceAddressRestriction() (a
     * separate fix, see CLAUDE.md's "A hotspot customer could reach and
     * log into the router itself" entry) -- this only ever adds the user
     * account itself, never touches /ip service.
     *
     * @return list<string>
     */
    private function viewerUserProvisioningLines(Router $router): array
    {
        if (blank($router->viewer_password)) {
            return [];
        }

        $username = $this->quote($router->viewer_username ?: 'mmsradius-viewer');
        $password = $this->quote($router->viewer_password);
        $policy = $this->viewerGroupPolicy();

        return [
            // Same :do{...} on-error={} wrap as apiUserProvisioningLines()'s
            // own group/user lines, for the identical confirmed-live reason
            // -- a script pushed via pushFreshInfrastructureScript() runs as
            // mmsradius-api, which never has the `policy` right to modify
            // ANY group (not just its own), so the `else` (set) branch here
            // is equally unrunnable in that one path.
            ':do { :if ([:len [/user group find name=mmsradius-viewer-group]] = 0) do={ /user group add name=mmsradius-viewer-group policy='.$policy.' comment="MMS Radius read-only remote access (Winbox/SSH/WebFig)" } else={ /user group set [find name=mmsradius-viewer-group] policy='.$policy.' comment="MMS Radius read-only remote access (Winbox/SSH/WebFig)" } } on-error={}',
            ':do { :if ([:len [/user find name="'.$username.'"]] = 0) do={ /user add name="'.$username.'" password="'.$password.'" group=mmsradius-viewer-group comment="MMS Radius read-only remote access" } else={ /user set [find name="'.$username.'"] password="'.$password.'" group=mmsradius-viewer-group comment="MMS Radius read-only remote access" } } on-error={}',
        ];
    }

    /**
     * read + winbox/ssh/web/local (so the account can actually log in
     * through each of those three tools) + test (harmless ping/traceroute
     * diagnostics) -- everything else explicitly denied, `write` above all.
     * `sensitive` is denied too and deliberately so: granting it would let
     * this account read back every password already stored in the
     * router's own configuration (this app's RADIUS shared secret, the
     * WireGuard private key, even the mmsradius-api account's own
     * password) via Winbox/WebFig's config browser, not just this
     * account's own login -- denying it keeps "minimal" meaning minimal.
     * Not yet confirmed live against real hardware, matching every other
     * freshly-added RouterOS policy string in this file.
     */
    public function viewerGroupPolicy(): string
    {
        return 'read,winbox,ssh,web,local,test,!write,!policy,!password,!sensitive,!ftp,!api,!telnet,!reboot,!sniff,!romon,!rest-api';
    }

    /**
     * The exact RouterOS `policy=` value granted to the persistent
     * `mmsradius-api-group` user group -- public so
     * `RouterOsConnectionService::pushFreshInfrastructureScript()` can reuse
     * it verbatim for its own temporary `/system/script` object's policy,
     * rather than inventing a second, independently-guessed string.
     *
     * Deny-list of every policy RouterOS 7 recognizes except read+write+api+test+sensitive --
     * confirmed against a real RouterOS 7.18.2 router's own `/user group print
     * detail where name=full` output. Earlier revisions of this list included
     * "dude" and "tikapp", which RouterOS 7 rejects outright ("input does not
     * match any value of policy"), so the whole group (and therefore the API
     * user) silently never got created. "rest-api" replaces them -- RouterOS 7
     * added a separate REST API surface distinct from the classic binary API
     * this app actually uses, and it should stay denied.
     *
     * "write" is REQUIRED, not optional: "Provision via API" issues genuine
     * write commands (/radius/add, /ip/hotspot add, /ip/hotspot/walled-garden/add).
     * "test" and "sensitive" are also granted so the connection checker and
     * generated diagnostic/provisioning flows can inspect secrets and run
     * RouterOS test commands consistently across fresh installs.
     * A prior revision of this policy denied write ("read-only monitoring
     * account"), which meant every one of those commands was silently rejected
     * by RouterOS -- and, compounding it, RouterOsConnectionService::runSteps()
     * didn't check for a RouterOS `!trap` (error) response at all, so the
     * rejection was reported back to the admin as success. Both are fixed
     * together: this account now genuinely needs write, and runSteps() now
     * actually detects a trap. A router bootstrapped before this fix needs its
     * script re-run (or a fresh "Provision via API" push once the API user's
     * policy line has been re-applied) before writes will actually take effect.
     *
     * "ftp" is also REQUIRED, despite the misleading name -- RouterOS overloads
     * this policy flag to gate local file-system writes generally (a holdover
     * from when file transfer/backup only happened over literal FTP), not just
     * the FTP *service* (which this app never enables via /ip service). It was
     * originally denied here on a least-privilege assumption before this account
     * needed to touch files at all. RouterOsConnectionService::pushHotspotLoginPage()
     * writes the hotspot login page via `/tool fetch dst-path=...`, which RouterOS
     * rejects with "failure: cannot open file: permission denied" without it --
     * confirmed live 2026-08-09. A router bootstrapped before this fix needs the
     * same remediation as the write-policy fix above: re-run the script, or just
     * `/user group set [find name=mmsradius-api-group] policy=<the string below>`
     * on the router directly.
     */
    public function apiGroupPolicy(): string
    {
        return 'read,write,api,test,sensitive,ftp,!local,!telnet,!ssh,!reboot,!policy,!winbox,!password,!web,!sniff,!romon,!rest-api';
    }

    /**
     * `pushFreshInfrastructureScript()`'s own temporary `/system script`
     * object's `policy=` -- a genuinely different shape from `/user group`'s
     * own `policy=` property, confirmed live 2026-10-15 directly on a real
     * RouterOS 7.18.2 router, in two rounds. First, via the router's own
     * Tab-completion (`/system script add name=t policy=<Tab>`, the only
     * authoritative source for this, since the binary API this app talks to
     * has no schema-introspection call to ask it programmatically): the
     * complete, confirmed set a `/system script` object's policy recognizes
     * at all is exactly 10 tokens -- `api`, `local`, `telnet`, `ssh`,
     * `winbox`, `web`, and `rest-api` (all present in apiGroupPolicy(),
     * since `/user group` genuinely does accept them) aren't valid here at
     * all, not a version-dependent gap like the earlier "dude"/"tikapp" fix.
     * This makes sense once you separate the two concerns these two
     * objects' policy actually govern: `/user group`'s policy includes
     * which *connection methods* (api/web/winbox/ssh/telnet/local/rest-api)
     * a user is allowed to reach the router through, which is meaningless
     * for a script that's already running on the router's own CPU once
     * invoked.
     *
     * Filtering down to just those 10 recognized tokens (keeping
     * apiGroupPolicy()'s mixed allow+explicit-deny shorthand, e.g.
     * `read,write,...,!reboot,!policy,...`) still wasn't enough, though --
     * confirmed live immediately after that fix shipped, the identical trap
     * persisted even with every token individually valid. The second round
     * of live testing isolated the real cause: typed directly on the
     * router's own terminal, that exact mixed allow+deny string was
     * STILL rejected, while the identical allow tokens alone with every
     * `!deny` token dropped entirely (`read,write,test,sensitive,ftp`, no
     * `!` prefix anywhere) was accepted cleanly. `/system script`'s
     * `policy=` property doesn't support the deny-shorthand syntax
     * `/user group` does at all -- it's a pure allow-list, with anything
     * left unlisted implicitly denied by default, so there's no need (and
     * no valid syntax) to explicitly deny `reboot`/`policy`/`password`/
     * `sniff`/`romon` here the way `apiGroupPolicy()` does for the
     * persistent user group. Both of these are stable RouterOS object-type
     * definitions, not per-board quirks, and should hold on any RouterOS 7
     * router, not just this one.
     */
    private const SCRIPT_OBJECT_ALLOWED_POLICY_TOKENS = ['read', 'write', 'test', 'sensitive', 'ftp'];

    public function scriptObjectPolicy(): string
    {
        return collect(explode(',', $this->apiGroupPolicy()))
            ->filter(fn (string $token): bool => ! str_starts_with($token, '!') && in_array($token, self::SCRIPT_OBJECT_ALLOWED_POLICY_TOKENS, true))
            ->implode(',');
    }

    /**
     * The `html-directory` value every hotspot profile this service generates
     * (`saas-prof` in generateScript(), `mms-hotspot-profile` in
     * generateFreshInfrastructureScript()) uses. Confirmed live 2026-09-22 as
     * a real, previously-unnoticed source of "can't log in after pasting the
     * script" reports: both used to hardcode "flash/hotspot" regardless of
     * where a router's login.html actually lives -- RouterOsConnectionService
     * ::pushHotspotLoginPage() already reads $router->hotspot_login_directory
     * (set via the "Hotspot Login Page" Live-tab section, or blank for a
     * router that's never needed a custom one) to know WHERE to push the
     * file, but the PROFILE's own html-directory property never used that
     * same saved value, so the two could silently drift out of sync -- a
     * router serving login.html from "hotspot" but whose profile still says
     * "flash/hotspot" fails to log anyone in, since RouterOS's HTTP server
     * looks for the file in the directory the active profile names, not
     * wherever it actually was written.
     */
    private function hotspotLoginDirectory(Router $router): string
    {
        return filled($router->hotspot_login_directory) ? $router->hotspot_login_directory : 'flash/hotspot';
    }

    /**
     * Walled-garden entries so a customer's browser can reach the hotspot
     * portal AND the shop's active payment gateway's hosted checkout page
     * BEFORE the device is RADIUS-authenticated -- without these, the
     * customer picks a package and pays, but the hotspot blocks the
     * redirect to the gateway's checkout domain entirely. The gateway host
     * list itself is per-provider, best-effort metadata in
     * PaymentGatewayCatalog -- see the caveat there.
     *
     * @return list<string>
     */
    private function walledGardenLines(Router $router, string $portalHost): array
    {
        $lines = ['/ip hotspot walled-garden add dst-host='.$portalHost.' action=allow'];

        foreach (PaymentGatewayCatalog::walledGardenHosts($router->shop?->paymentGateway()) as $host) {
            $lines[] = '/ip hotspot walled-garden add dst-host='.$host.' action=allow';
        }

        $lines[] = '/ip hotspot walled-garden add dst-host=*.cloudflare.com action=allow';

        // The "Message support" link on hotspot.payment-failed points here. Confirmed live
        // 2026-09-22: an unauthenticated device clicking it got net::ERR_CONNECTION_CLOSED --
        // the same HTTPS-outside-the-walled-garden connection reset documented above for
        // payment gateway domains, just never noticed for this one since it's not gateway-
        // specific and so was never covered by PaymentGatewayCatalog::walledGardenHosts().
        $lines[] = '/ip hotspot walled-garden add dst-host=*.wa.me action=allow';
        $lines[] = '/ip hotspot walled-garden add dst-host=wa.me action=allow';

        return $lines;
    }
}
