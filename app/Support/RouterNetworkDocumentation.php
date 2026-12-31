<?php

namespace App\Support;

use App\Models\Router;
use App\Services\MikroTikProvisioningService;
use App\Services\RouterOsConnectionService;

/**
 * A router's network documentation (2026-12-31): ports, VLANs,
 * access/trunk membership, subnets/DHCP and Wi-Fi, built from the same
 * defaulted settings the script generator reads
 * (MikroTikProvisioningService::provisioningSettings()), so the document
 * always describes what the generated scripts actually configure.
 *
 * Super admin only (web tab, PDF, mobile). It never includes Wi-Fi
 * passwords, RADIUS secrets or API credentials, so a printed copy can be
 * handed to a technician.
 *
 * compare() is the pure half of the "live check": it diffs this document
 * against a snapshot read from the router
 * (RouterOsConnectionService::networkSnapshot()).
 */
class RouterNetworkDocumentation
{
    public const BRIDGE = 'bridge-lan';

    /**
     * @return array{router: array<string, mixed>, networks: list<array<string, mixed>>, ports: list<array<string, mixed>>, wifi: list<array<string, mixed>>}
     */
    public static function build(Router $router): array
    {
        $router->loadMissing('shop');
        $profile = (string) (((array) $router->provisioning_settings)['profile'] ?? 'starlink_plaza');
        $settings = app(MikroTikProvisioningService::class)->provisioningSettings($router, $profile);

        $networks = self::networks($settings);
        $ports = self::ports($settings, $networks);

        return [
            'router' => [
                'name' => $router->name,
                'shop' => $router->shop?->name,
                'nas_identifier' => $router->nas_identifier,
                'model' => $router->detected_board_name,
                'tunnel_mode' => $router->tunnel_mode ?? 'wireguard',
                'wireguard_ip' => in_array($router->tunnel_mode ?? 'wireguard', ['wireguard', 'wireguard_zerotier'], true) ? $router->wireguard_internal_ip : null,
                'zerotier_ip' => in_array($router->tunnel_mode, ['zerotier', 'wireguard_zerotier'], true) ? $router->zerotier_ip : null,
                'port_count' => (int) ($settings['port_count'] ?? 8),
                'bridge' => self::BRIDGE,
                'builtin_wifi' => (bool) $settings['enable_builtin_wifi'],
                'wireless_driver' => (string) ($settings['wireless_driver'] ?? 'wifi'),
                'generated_at' => now()->toIso8601String(),
            ],
            'networks' => array_values($networks),
            'ports' => $ports,
            'wifi' => self::wifi($settings),
        ];
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private static function networks(array $settings): array
    {
        $trunkPorts = self::trunkPorts($settings);
        $wifiOn = (bool) $settings['enable_builtin_wifi'];

        $definitions = [
            'mgmt' => [
                'enabled' => true,
                'name' => 'Management',
                'color' => 'purple',
                'access_ports' => array_merge(
                    array_filter([$settings['pi_port'] ?? '']),
                    self::csv($settings, 'extra_mgmt_ports')
                ),
                'wifi' => ($wifiOn && $settings['enable_mgmt_wifi']) ? ['wifi-mgmt'] : [],
                'access' => $settings['enable_mgmt_mac_auth']
                    ? 'Trusted devices only (MAC check)'
                    : 'Open to anything plugged in (trusted network)',
                'dhcp' => true,
            ],
            'hotspot' => [
                'enabled' => true,
                'name' => 'Customer hotspot',
                'color' => 'green',
                'access_ports' => self::csv($settings, 'extra_hotspot_ports'),
                'wifi' => $wifiOn ? array_values(array_filter([$settings['builtin_wifi_interface'], $settings['builtin_wifi_interface_2'] ?? ''])) : [],
                'access' => 'Captive portal sign-in (paid plan, voucher or trial)',
                'dhcp' => true,
            ],
            'staff' => [
                'enabled' => (bool) $settings['enable_staff'],
                'name' => 'Staff',
                'color' => 'blue',
                'access_ports' => self::csv($settings, 'extra_staff_ports'),
                'wifi' => $wifiOn ? ['wifi-staff'] : [],
                'access' => 'Trusted devices only (MAC check)',
                'dhcp' => true,
            ],
            'pos' => [
                'enabled' => (bool) $settings['enable_pos'],
                'name' => 'POS',
                'color' => 'pink',
                'access_ports' => self::csv($settings, 'extra_pos_ports'),
                'wifi' => $wifiOn ? ['wifi-pos'] : [],
                'access' => 'Registered POS devices only (MAC check)',
                'dhcp' => true,
            ],
            'pppoe' => [
                'enabled' => (bool) $settings['enable_pppoe'],
                'name' => 'PPPoE',
                'color' => 'cyan',
                'access_ports' => self::csv($settings, 'extra_pppoe_ports'),
                'wifi' => [],
                'access' => 'PPPoE dial-in (subscriber username and password)',
                'dhcp' => false,
            ],
            'lan' => [
                'enabled' => (bool) $settings['enable_lan'],
                'name' => 'LAN',
                'color' => 'lime',
                'access_ports' => self::csv($settings, 'extra_lan_ports'),
                'wifi' => [],
                'access' => 'Open, each device limited to '.($settings['lan_download_limit'] ?? '10M').' down / '.($settings['lan_upload_limit'] ?? '10M').' up',
                'dhcp' => true,
            ],
        ];

        $networks = [];

        foreach ($definitions as $key => $definition) {
            if (! $definition['enabled']) {
                continue;
            }

            $networks[$key] = [
                'key' => $key,
                'name' => $definition['name'],
                'color' => $definition['color'],
                'vlan_id' => (int) $settings[$key.'_vlan'],
                'interface' => 'vlan-'.$key,
                'gateway' => (string) ($settings[$key.'_gateway'] ?? ''),
                'network' => (string) ($settings[$key.'_network'] ?? ''),
                'pool' => (string) ($settings[$key.'_pool'] ?? ''),
                'dhcp_server' => $definition['dhcp'] ? 'dhcp-'.$key : null,
                'addressing' => $definition['dhcp'] ? 'DHCP' : 'PPP (address from pool)',
                'access' => $definition['access'],
                'access_ports' => array_values(array_unique($definition['access_ports'])),
                'tagged_ports' => $trunkPorts,
                'wifi_interfaces' => $definition['wifi'],
            ];
        }

        return $networks;
    }

    /**
     * Every physical port 1..port_count (plus any assigned non-"etherN"
     * interface, e.g. sfp-sfpplus1 in advanced mode), with its mode. A port
     * no role claims is disabled by Fresh Infrastructure Script's port
     * hygiene, so it is documented as "Disabled (unused)".
     *
     * @param  array<string, array<string, mixed>>  $networks
     * @return list<array<string, mixed>>
     */
    private static function ports(array $settings, array $networks): array
    {
        $roles = [];

        $claim = function (string $interface, array $role) use (&$roles): void {
            $interface = trim($interface);

            if ($interface !== '' && ! isset($roles[$interface])) {
                $roles[$interface] = $role;
            }
        };

        $claim((string) $settings['wan1'], ['mode' => 'wan', 'label' => 'WAN 1', 'color' => 'orange', 'description' => 'Internet uplink (DHCP client)']);

        if ($settings['enable_second_wan']) {
            $claim((string) $settings['wan2'], ['mode' => 'wan', 'label' => 'WAN 2', 'color' => 'orange', 'description' => 'Second internet uplink (DHCP client, load-balanced with WAN 1)']);
        }

        $allVlans = array_values(array_map(fn (array $n): int => $n['vlan_id'], $networks));

        foreach (self::trunkPorts($settings) as $index => $trunk) {
            $claim($trunk, [
                'mode' => 'trunk',
                'label' => $index === 0 ? 'Trunk' : 'Trunk '.($index + 1),
                'color' => 'indigo',
                'tagged_vlans' => $allVlans,
                'description' => 'Every VLAN tagged, untagged frames dropped. For an access point or managed switch.',
            ]);
        }

        foreach ($networks as $network) {
            foreach ($network['access_ports'] as $port) {
                $claim($port, [
                    'mode' => 'access',
                    'label' => $network['name'],
                    'color' => $network['color'],
                    'network' => $network['key'],
                    'pvid' => $network['vlan_id'],
                    'description' => 'Untagged access to VLAN '.$network['vlan_id'].' ('.$network['name'].').',
                ]);
            }
        }

        $portCount = max(1, (int) ($settings['port_count'] ?? 8));
        $interfaces = array_map(fn (int $n): string => RouterPortLayout::interfaceName($n), range(1, $portCount));

        foreach (array_keys($roles) as $assigned) {
            if (! in_array($assigned, $interfaces, true)) {
                $interfaces[] = $assigned;
            }
        }

        return array_map(function (string $interface) use ($roles): array {
            $role = $roles[$interface] ?? [
                'mode' => 'disabled',
                'label' => 'Unused',
                'color' => 'zinc',
                'description' => 'Not assigned to any network. Disabled by the setup script.',
            ];

            return [
                'interface' => $interface,
                'number' => RouterPortLayout::portNumberFromInterfaceName($interface),
                'mode' => $role['mode'],
                'label' => $role['label'],
                'color' => $role['color'],
                'network' => $role['network'] ?? null,
                'pvid' => $role['pvid'] ?? null,
                'tagged_vlans' => $role['tagged_vlans'] ?? [],
                'description' => $role['description'],
            ];
        }, $interfaces);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private static function wifi(array $settings): array
    {
        if (! $settings['enable_builtin_wifi']) {
            return [];
        }

        $radio = (string) $settings['builtin_wifi_interface'];
        $second = (string) ($settings['builtin_wifi_interface_2'] ?? '');
        $hotspotSsid = (string) $settings['hotspot_ssid'];

        $rows = [[
            'ssid' => $hotspotSsid,
            'interface' => $radio,
            'radio' => $radio,
            'network' => 'Customer hotspot',
            'vlan_id' => (int) $settings['hotspot_vlan'],
            'security' => 'Open (captive portal)',
        ]];

        if ($second !== '') {
            $rows[] = [
                'ssid' => filled($settings['hotspot_ssid_2'] ?? '') ? (string) $settings['hotspot_ssid_2'] : $hotspotSsid,
                'interface' => $second,
                'radio' => $second,
                'network' => 'Customer hotspot',
                'vlan_id' => (int) $settings['hotspot_vlan'],
                'security' => 'Open (captive portal)',
            ];
        }

        if ($settings['enable_staff']) {
            $rows[] = ['ssid' => 'MMS Staff', 'interface' => 'wifi-staff', 'radio' => $radio, 'network' => 'Staff', 'vlan_id' => (int) $settings['staff_vlan'], 'security' => 'WPA2/WPA3 password'];
        }

        if ($settings['enable_pos']) {
            $rows[] = ['ssid' => (string) $settings['pos_ssid'], 'interface' => 'wifi-pos', 'radio' => $radio, 'network' => 'POS', 'vlan_id' => (int) $settings['pos_vlan'], 'security' => 'WPA2/WPA3 password'];
        }

        if ($settings['enable_mgmt_wifi']) {
            $rows[] = ['ssid' => (string) ($settings['mgmt_wifi_ssid'] ?? 'MMS Mgmt'), 'interface' => 'wifi-mgmt', 'radio' => $radio, 'network' => 'Management', 'vlan_id' => (int) $settings['mgmt_vlan'], 'security' => 'WPA2/WPA3 password'];
        }

        return $rows;
    }

    /**
     * Diff the document against a live snapshot from the router.
     *
     * @param  array{ethernet?: list<array>, bridge_ports?: list<array>, bridge_vlans?: list<array>, vlans?: list<array>, addresses?: list<array>, dhcp_servers?: list<array>}  $snapshot
     * @return list<array{area: string, check: string, expected: string, actual: string, status: string}>
     */
    public static function compare(array $doc, array $snapshot): array
    {
        $checks = [];
        $bridge = $doc['router']['bridge'] ?? self::BRIDGE;

        $vlanInterfaces = collect($snapshot['vlans'] ?? [])->keyBy(fn (array $row): string => (string) ($row['name'] ?? ''));
        $addresses = collect($snapshot['addresses'] ?? []);
        $dhcpServers = collect($snapshot['dhcp_servers'] ?? [])->keyBy(fn (array $row): string => (string) ($row['name'] ?? ''));
        $bridgePorts = collect($snapshot['bridge_ports'] ?? [])->keyBy(fn (array $row): string => (string) ($row['interface'] ?? ''));
        $ethernet = collect($snapshot['ethernet'] ?? [])->keyBy(fn (array $row): string => (string) ($row['name'] ?? ''));
        $bridgeVlans = collect($snapshot['bridge_vlans'] ?? [])
            ->filter(fn (array $row): bool => ($row['bridge'] ?? $bridge) === $bridge);

        foreach ($doc['networks'] as $network) {
            $area = $network['name'].' (VLAN '.$network['vlan_id'].')';
            $vlan = $vlanInterfaces->get($network['interface']);

            if ($vlan === null) {
                $checks[] = self::check($area, 'VLAN interface', $network['interface'].' on '.$bridge, 'Missing', 'missing');
            } else {
                $actualId = (int) ($vlan['vlan-id'] ?? 0);
                $checks[] = self::check(
                    $area,
                    'VLAN interface',
                    $network['interface'].' (ID '.$network['vlan_id'].')',
                    ($vlan['name'] ?? '').' (ID '.$actualId.')',
                    $actualId === $network['vlan_id'] ? 'ok' : 'mismatch'
                );
            }

            $address = $addresses->first(fn (array $row): bool => ($row['interface'] ?? '') === $network['interface']);
            $checks[] = self::check(
                $area,
                'Gateway address',
                $network['gateway'],
                $address['address'] ?? 'Missing',
                $address === null ? 'missing' : (($address['address'] ?? '') === $network['gateway'] ? 'ok' : 'mismatch')
            );

            if ($network['dhcp_server'] !== null) {
                $server = $dhcpServers->get($network['dhcp_server']);
                $checks[] = self::check(
                    $area,
                    'DHCP server',
                    $network['dhcp_server'].' on '.$network['interface'],
                    $server === null ? 'Missing' : ($server['name'].' on '.($server['interface'] ?? '?').(self::truthy($server['disabled'] ?? 'false') ? ' (disabled)' : '')),
                    $server === null ? 'missing' : ((($server['interface'] ?? '') === $network['interface'] && ! self::truthy($server['disabled'] ?? 'false')) ? 'ok' : 'mismatch')
                );
            }
        }

        foreach ($doc['ports'] as $port) {
            $interface = $port['interface'];
            $area = 'Port '.$interface.' ('.$port['label'].')';
            $member = $bridgePorts->get($interface);
            $eth = $ethernet->get($interface);

            if ($port['mode'] === 'disabled') {
                if ($eth === null) {
                    continue;
                }

                $checks[] = self::check($area, 'Port state', 'Disabled', self::truthy($eth['disabled'] ?? 'false') ? 'Disabled' : 'Enabled', self::truthy($eth['disabled'] ?? 'false') ? 'ok' : 'warning');

                continue;
            }

            if ($eth !== null && self::truthy($eth['disabled'] ?? 'false')) {
                $checks[] = self::check($area, 'Port state', 'Enabled', 'Disabled', 'mismatch');
            }

            if ($port['mode'] === 'wan') {
                $onLan = $member !== null && ($member['bridge'] ?? '') === $bridge;
                $checks[] = self::check($area, 'Not bridged to LAN', 'Outside '.$bridge, $onLan ? 'Member of '.$bridge : 'Outside '.$bridge, $onLan ? 'mismatch' : 'ok');

                continue;
            }

            if ($member === null || ($member['bridge'] ?? '') !== $bridge) {
                $checks[] = self::check($area, 'Bridge membership', 'Member of '.$bridge, $member === null ? 'Not a bridge port' : 'Member of '.($member['bridge'] ?? '?'), 'missing');

                continue;
            }

            if ($port['mode'] === 'access') {
                $actualPvid = (int) ($member['pvid'] ?? 1);
                $checks[] = self::check($area, 'Access VLAN (PVID)', (string) $port['pvid'], (string) $actualPvid, $actualPvid === (int) $port['pvid'] ? 'ok' : 'mismatch');

                continue;
            }

            $frameTypes = (string) ($member['frame-types'] ?? 'admit-all');
            $checks[] = self::check($area, 'Frame types', 'admit-only-vlan-tagged', $frameTypes, $frameTypes === 'admit-only-vlan-tagged' ? 'ok' : 'warning');

            $taggedOn = [];

            foreach ($bridgeVlans as $row) {
                $members = self::csvList(($row['tagged'] ?? '').','.($row['current-tagged'] ?? ''));

                if (in_array($interface, $members, true)) {
                    $taggedOn = array_merge($taggedOn, self::vlanIds((string) ($row['vlan-ids'] ?? '')));
                }
            }

            $missing = array_values(array_diff($port['tagged_vlans'], $taggedOn));
            $checks[] = self::check(
                $area,
                'Tagged VLANs',
                implode(', ', $port['tagged_vlans']),
                $taggedOn === [] ? 'None' : implode(', ', array_values(array_unique($taggedOn))),
                $missing === [] ? 'ok' : 'mismatch'
            );
        }

        return $checks;
    }

    /**
     * Read the router live and compare. Needs the router reachable.
     *
     * @return array{success: bool, error: ?string, checks: list<array>, summary: array{ok: int, warning: int, problems: int}, checked_at: string}
     */
    public static function liveCheck(Router $router, array $doc): array
    {
        $snapshot = app(RouterOsConnectionService::class)->networkSnapshot($router);
        $checks = $snapshot['success'] ? self::compare($doc, $snapshot) : [];

        return [
            'success' => (bool) $snapshot['success'],
            'error' => $snapshot['error'],
            'checks' => $checks,
            'summary' => self::summarize($checks),
            'checked_at' => now()->toIso8601String(),
        ];
    }

    /**
     * @param  list<array{status: string}>  $checks
     * @return array{ok: int, warning: int, problems: int}
     */
    public static function summarize(array $checks): array
    {
        $counts = collect($checks)->countBy('status');

        return [
            'ok' => (int) ($counts['ok'] ?? 0),
            'warning' => (int) ($counts['warning'] ?? 0),
            'problems' => (int) ($counts['mismatch'] ?? 0) + (int) ($counts['missing'] ?? 0),
        ];
    }

    /** @return list<string> */
    private static function trunkPorts(array $settings): array
    {
        if ($settings['skip_vlan_trunk'] ?? false) {
            return [];
        }

        return array_values(array_unique(array_merge(
            array_filter([trim((string) ($settings['trunk_port'] ?? ''))]),
            self::csv($settings, 'extra_trunk_ports')
        )));
    }

    /** @return list<string> */
    private static function csv(array $settings, string $key): array
    {
        return self::csvList((string) ($settings[$key] ?? ''));
    }

    /** @return list<string> */
    private static function csvList(string $value): array
    {
        return array_values(array_filter(array_map('trim', explode(',', $value)), fn (string $v): bool => $v !== ''));
    }

    /** @return list<int> vlan-ids like "10,20" or "20-22" */
    private static function vlanIds(string $value): array
    {
        $ids = [];

        foreach (self::csvList($value) as $piece) {
            if (preg_match('/^(\d+)-(\d+)$/', $piece, $m)) {
                $ids = array_merge($ids, range((int) $m[1], min((int) $m[2], (int) $m[1] + 4094)));
            } elseif (ctype_digit($piece)) {
                $ids[] = (int) $piece;
            }
        }

        return $ids;
    }

    private static function truthy(mixed $value): bool
    {
        return in_array(strtolower((string) $value), ['true', 'yes'], true);
    }

    /** @return array{area: string, check: string, expected: string, actual: string, status: string} */
    private static function check(string $area, string $check, string $expected, string $actual, string $status): array
    {
        return compact('area', 'check', 'expected', 'actual', 'status');
    }
}
