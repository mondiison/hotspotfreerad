<?php

namespace Tests\Unit;

use App\Models\Router;
use App\Services\RouterOsConnectionService;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class RouterOsConnectionServiceTest extends TestCase
{
    #[DataProvider('uptimeProvider')]
    public function test_it_parses_routeros_uptime_strings(string $uptime, int $expectedSeconds): void
    {
        $this->assertSame($expectedSeconds, RouterOsConnectionService::parseRouterOsUptime($uptime));
    }

    public static function uptimeProvider(): array
    {
        return [
            'seconds only' => ['5s', 5],
            'minutes and seconds' => ['4m5s', 245],
            'hours minutes seconds' => ['3h4m5s', 11045],
            'days hours minutes seconds' => ['2d3h4m5s', 183_845],
            'weeks days hours minutes seconds' => ['4w2d3h4m5s', 2_603_045],
            'empty string' => ['', 0],
            'garbage input' => ['not-a-duration', 0],
        ];
    }

    #[DataProvider('readOnlyCommandProvider')]
    public function test_it_parses_read_only_commands(string $command, ?array $expected): void
    {
        $this->assertSame($expected, RouterOsConnectionService::parseReadOnlyCommand($command));
    }

    public static function readOnlyCommandProvider(): array
    {
        return [
            'simple path' => ['/interface print', ['path' => '/interface', 'filters' => []]],
            'multi-segment path' => ['/ip hotspot profile print', ['path' => '/ip/hotspot/profile', 'filters' => []]],
            'already-slashed path' => ['/system/resource print', ['path' => '/system/resource', 'filters' => []]],
            'single where filter' => ['/ip hotspot active print where server=hotspot1', ['path' => '/ip/hotspot/active', 'filters' => ['server' => 'hotspot1']]],
            'multiple where filters' => ['/ppp active print where service=pppoe and running=true', ['path' => '/ppp/active', 'filters' => ['service' => 'pppoe', 'running' => 'true']]],
            'quoted filter value' => ['/ppp active print detail where name="customer 001"', ['path' => '/ppp/active', 'filters' => ['name' => 'customer 001']]],
            'empty command' => ['', null],
            'no print verb' => ['/interface', null],
            'print as only token' => ['print', null],
            'add is rejected' => ['/ip firewall filter add chain=input action=drop', null],
            'set is rejected' => ['/ip hotspot profile print where name=x; /system reset-configuration', null],
            'remove is rejected' => ['/user remove admin', null],
            'monitor is rejected' => ['/interface monitor-traffic ether1', null],
        ];
    }

    #[DataProvider('readOnlyQueryPathProvider')]
    public function test_it_builds_the_full_print_command_path_from_a_bare_menu_path(string $menuPath, string $expected): void
    {
        $this->assertSame($expected, RouterOsConnectionService::readOnlyQueryPath($menuPath));
    }

    public static function readOnlyQueryPathProvider(): array
    {
        return [
            // Regression: parseReadOnlyCommand() intentionally returns the bare menu
            // path (e.g. "/system/resource") for display, but the actual RouterOS API
            // command needs the trailing verb -- "/system/resource" alone is not
            // executable and RouterOS reports "no such command" for it.
            'simple path' => ['/interface', '/interface/print'],
            'multi-segment path' => ['/ip/hotspot/profile', '/ip/hotspot/profile/print'],
            'trailing slash is not doubled' => ['/system/resource/', '/system/resource/print'],
        ];
    }

    #[DataProvider('trapResponseProvider')]
    public function test_it_extracts_a_trap_message_from_a_raw_routeros_response(array $rawResponse, ?string $expected): void
    {
        $this->assertSame($expected, RouterOsConnectionService::extractTrapMessage($rawResponse));
    }

    public static function trapResponseProvider(): array
    {
        return [
            // The client library (evilfreelancer/routeros-api-php) parses !trap and
            // !done identically and never throws on its own -- this is what a
            // rejected write (e.g. insufficient policy permissions) actually looks
            // like on the wire, and what a caller must check for explicitly.
            'permission-denied trap' => [
                ['!trap', '=message=no such command or not enough permissions to run the command', '!done'],
                'no such command or not enough permissions to run the command',
            ],
            'trap with no message line' => [
                ['!trap', '=category=2', '!done'],
                'RouterOS rejected this command (insufficient permissions or invalid parameters).',
            ],
            'clean done with no return value' => [
                ['!done'],
                null,
            ],
            'clean done with a returned id' => [
                ['!done', '=ret=*A'],
                null,
            ],
            'a normal !re row is not a trap' => [
                ['!re', '=name=ether1', '!done'],
                null,
            ],
            'empty response' => [
                [],
                null,
            ],
        ];
    }

    #[DataProvider('missingWalledGardenEntriesProvider')]
    public function test_it_filters_walled_garden_entries_down_to_what_is_missing(array $entries, array $existingHosts, array $expected): void
    {
        $this->assertSame($expected, RouterOsConnectionService::missingWalledGardenEntries($entries, $existingHosts));
    }

    public static function missingWalledGardenEntriesProvider(): array
    {
        $entries = [
            'Add walled-garden entry (portal)' => 'portal.example.com',
            'Add walled-garden entry (*.squadco.com)' => '*.squadco.com',
            'Add walled-garden entry (*.cloudflare.com)' => '*.cloudflare.com',
        ];

        return [
            'nothing on the router yet -- everything is missing' => [
                $entries,
                [],
                $entries,
            ],
            'everything already present -- nothing is missing' => [
                $entries,
                ['portal.example.com', '*.squadco.com', '*.cloudflare.com'],
                [],
            ],
            'one entry already present is skipped, others still added' => [
                $entries,
                ['*.cloudflare.com'],
                [
                    'Add walled-garden entry (portal)' => 'portal.example.com',
                    'Add walled-garden entry (*.squadco.com)' => '*.squadco.com',
                ],
            ],
            'an unrelated existing host does not mask a missing one' => [
                $entries,
                ['*.some-other-gateway.com'],
                $entries,
            ],
        ];
    }

    public function test_it_maps_dhcp_lease_rows_into_the_expected_shape(): void
    {
        $rows = [
            [
                'mac-address' => 'AA:BB:CC:DD:EE:FF',
                'active-address' => '10.10.10.5',
                'address' => '10.10.10.5',
                'host-name' => 'staff-phone',
                'status' => 'bound',
                'last-seen' => '2m1s',
                'server' => 'dhcp-mgmt',
            ],
            [
                'mac-address' => '11:22:33:44:55:66',
                'address' => '10.10.10.6',
                'status' => 'waiting',
            ],
            ['status' => 'bound'],
        ];

        $leases = RouterOsConnectionService::mapLeaseRows($rows, 'dhcp-mgmt');

        $this->assertSame([
            [
                'mac_address' => 'AA:BB:CC:DD:EE:FF',
                'ip_address' => '10.10.10.5',
                'hostname' => 'staff-phone',
                'status' => 'bound',
                'last_seen' => '2m1s',
                'server' => 'dhcp-mgmt',
            ],
            [
                'mac_address' => '11:22:33:44:55:66',
                'ip_address' => '10.10.10.6',
                'hostname' => null,
                'status' => 'waiting',
                'last_seen' => null,
                'server' => 'dhcp-mgmt',
            ],
        ], $leases);
    }

    public function test_it_maps_ethernet_print_rows_and_flags_hardware_switch_ports(): void
    {
        $rows = [
            ['name' => 'ether1', 'mac-address' => 'AA:BB:CC:DD:EE:01', 'switch' => 'switch1'],
            ['name' => 'ether4', 'mac-address' => 'AA:BB:CC:DD:EE:04', 'switch' => 'switch1'],
            ['name' => 'sfp-sfpplus1', 'mac-address' => 'AA:BB:CC:DD:EE:09', 'switch' => ''],
            ['mac-address' => 'AA:BB:CC:DD:EE:FF'],
        ];

        $ports = RouterOsConnectionService::mapEthernetRows($rows);

        $this->assertSame([
            ['name' => 'ether1', 'has_switch' => true],
            ['name' => 'ether4', 'has_switch' => true],
            ['name' => 'sfp-sfpplus1', 'has_switch' => false],
        ], $ports);
    }

    public function test_it_maps_file_print_rows_down_to_directory_names(): void
    {
        $rows = [
            ['name' => 'flash', 'type' => 'disk'],
            ['name' => 'flash/hotspot', 'type' => 'directory'],
            ['name' => 'hotspot', 'type' => 'directory'],
            ['name' => 'flash/hotspot/login.html', 'type' => 'html'],
            ['name' => 'skins', 'type' => 'directory'],
            ['type' => 'directory'],
        ];

        $directories = RouterOsConnectionService::mapDirectoryRows($rows);

        $this->assertSame(['flash/hotspot', 'hotspot', 'skins'], $directories);
    }

    #[DataProvider('resolveHotspotDirectoryProvider')]
    public function test_it_resolves_the_hotspot_directory(?string $input, string $expected): void
    {
        $this->assertSame($expected, RouterOsConnectionService::resolveHotspotDirectory($input));
    }

    public static function resolveHotspotDirectoryProvider(): array
    {
        return [
            'null falls back to the default' => [null, 'flash/hotspot'],
            'a custom directory is used as-is' => ['hotspot1', 'hotspot1'],
            'leading and trailing slashes are trimmed' => ['/hotspot/', 'hotspot'],
            'a router without the flash prefix is preserved' => ['hotspot', 'hotspot'],
        ];
    }

    public function test_candidate_hosts_for_wireguard_only(): void
    {
        $router = new Router([
            'tunnel_mode' => 'wireguard',
            'wireguard_internal_ip' => '10.8.0.10',
            'zerotier_ip' => null,
        ]);

        $this->assertSame(['10.8.0.10'], RouterOsConnectionService::candidateHosts($router));
    }

    public function test_candidate_hosts_for_zerotier_only(): void
    {
        $router = new Router([
            'tunnel_mode' => 'zerotier',
            'wireguard_internal_ip' => '10.8.0.10',
            'zerotier_ip' => '10.9.0.10',
        ]);

        $this->assertSame(['10.9.0.10'], RouterOsConnectionService::candidateHosts($router));
    }

    public function test_candidate_hosts_for_dual_mode_tries_wireguard_first(): void
    {
        $router = new Router([
            'tunnel_mode' => 'wireguard_zerotier',
            'wireguard_internal_ip' => '10.8.0.10',
            'zerotier_ip' => '10.9.0.10',
        ]);

        $this->assertSame(['10.8.0.10', '10.9.0.10'], RouterOsConnectionService::candidateHosts($router));
    }

    public function test_candidate_hosts_for_dual_mode_without_a_zerotier_ip_yet(): void
    {
        $router = new Router([
            'tunnel_mode' => 'wireguard_zerotier',
            'wireguard_internal_ip' => '10.8.0.10',
            'zerotier_ip' => null,
        ]);

        $this->assertSame(['10.8.0.10'], RouterOsConnectionService::candidateHosts($router));
    }

    public function test_desired_radius_clients_for_a_single_tunnel_router(): void
    {
        config(['services.radius.server_ip' => '10.8.0.1', 'services.radius.auth_port' => 1812, 'services.radius.acct_port' => 1813]);

        $router = new Router(['tunnel_mode' => 'wireguard', 'shared_secret' => 'topsecret']);

        $desired = RouterOsConnectionService::desiredRadiusClients($router, 'hotspot,ppp');

        $this->assertSame(['wireguard'], array_keys($desired));
        $this->assertArrayNotHasKey('priority', $desired['wireguard']);
        $this->assertSame('10.8.0.1', $desired['wireguard']['address']);
    }

    public function test_desired_radius_clients_for_a_dual_tunnel_router_lists_wireguard_before_zerotier(): void
    {
        config([
            'services.radius.server_ip' => '10.8.0.1',
            'services.zerotier.pi_ip' => '10.9.0.1',
            'services.radius.auth_port' => 1812,
            'services.radius.acct_port' => 1813,
        ]);

        $router = new Router(['tunnel_mode' => 'wireguard_zerotier', 'shared_secret' => 'topsecret']);

        $desired = RouterOsConnectionService::desiredRadiusClients($router, 'ppp');

        // Insertion order matters: RouterOS has no "priority" property on
        // /radius (confirmed live 2026-08-19 -- it rejects one outright),
        // so failover order is purely "tried in the order they were added",
        // meaning WireGuard must be listed (and so added) before ZeroTier.
        $this->assertSame(['wireguard', 'zerotier'], array_keys($desired));
        $this->assertArrayNotHasKey('priority', $desired['wireguard']);
        $this->assertArrayNotHasKey('priority', $desired['zerotier']);
        $this->assertSame('10.9.0.1', $desired['zerotier']['address']);
    }

    public function test_plan_radius_client_changes_adds_a_missing_entry(): void
    {
        $desired = ['wireguard' => ['address' => '10.8.0.1']];

        $plan = RouterOsConnectionService::planRadiusClientChanges($desired, [], ['10.8.0.1', '10.9.0.1']);

        $this->assertSame(['Add RADIUS client (WireGuard)' => $desired['wireguard']], $plan['add']);
        $this->assertSame([], $plan['remove']);
        $this->assertSame([], $plan['unchanged']);
    }

    public function test_plan_radius_client_changes_adds_only_the_missing_entry_when_one_already_exists(): void
    {
        // Real scenario, confirmed live 2026-08-19: a router switched from
        // wireguard-only to wireguard_zerotier keeps its original WireGuard
        // RADIUS entry as-is -- there is no property on it left to fix, so
        // it's simply left alone while the new ZeroTier entry gets added.
        $desired = [
            'wireguard' => ['address' => '10.8.0.1'],
            'zerotier' => ['address' => '10.9.0.1'],
        ];
        $existing = [
            ['.id' => '*1', 'address' => '10.8.0.1'],
        ];

        $plan = RouterOsConnectionService::planRadiusClientChanges($desired, $existing, ['10.8.0.1', '10.9.0.1']);

        $this->assertSame(['Add RADIUS client (ZeroTier)' => $desired['zerotier']], $plan['add']);
        $this->assertSame(['RADIUS client (WireGuard)'], $plan['unchanged']);
        $this->assertSame([], $plan['remove']);
    }

    public function test_plan_radius_client_changes_leaves_an_already_correct_entry_alone(): void
    {
        $desired = ['wireguard' => ['address' => '10.8.0.1']];
        $existing = [['.id' => '*1', 'address' => '10.8.0.1']];

        $plan = RouterOsConnectionService::planRadiusClientChanges($desired, $existing, ['10.8.0.1']);

        $this->assertSame([], $plan['add']);
        $this->assertSame([], $plan['remove']);
        $this->assertSame(['RADIUS client (WireGuard)'], $plan['unchanged']);
    }

    /**
     * Regression test for a 2026-09-25 live report: a router ended up with
     * two identical RADIUS client entries at the same address (a resulting
     * RouterOS behavior of retrying a login across both roughly doubled
     * every authentication round-trip). This reconciliation's add/unchanged
     * logic already never re-adds when *an* entry exists at a desired
     * address, but it never used to clean up a pre-existing duplicate --
     * confirm it now does, keeping the first and removing the rest.
     */
    public function test_plan_radius_client_changes_removes_a_duplicate_entry_at_a_desired_address(): void
    {
        $desired = ['zerotier' => ['address' => '10.9.0.1']];
        $existing = [
            ['.id' => '*1', 'address' => '10.9.0.1'],
            ['.id' => '*2', 'address' => '10.9.0.1'],
        ];

        $plan = RouterOsConnectionService::planRadiusClientChanges($desired, $existing, ['10.8.0.1', '10.9.0.1']);

        $this->assertSame([], $plan['add']);
        $this->assertSame(['Remove duplicate RADIUS client (10.9.0.1, *2)' => '*2'], $plan['remove']);
        $this->assertSame(['RADIUS client (ZeroTier)'], $plan['unchanged']);
    }

    public function test_plan_radius_client_changes_removes_every_extra_copy_in_one_run(): void
    {
        $desired = ['wireguard' => ['address' => '10.8.0.1']];
        $existing = array_map(fn ($id) => ['.id' => $id, 'address' => '10.8.0.1'], ['*1', '*8', '*9', '*A', '*B', '*C']);

        $plan = RouterOsConnectionService::planRadiusClientChanges($desired, $existing, ['10.8.0.1']);

        $this->assertSame([], $plan['add']);
        $this->assertSame(['*8', '*9', '*A', '*B', '*C'], array_values($plan['remove']));
    }

    public function test_plan_radius_client_changes_removes_a_stale_managed_entry(): void
    {
        // Router reverted from wireguard_zerotier back to wireguard-only --
        // the old ZeroTier entry is no longer desired and should be removed,
        // since its address is one of this app's own known endpoints.
        $desired = ['wireguard' => ['address' => '10.8.0.1']];
        $existing = [
            ['.id' => '*1', 'address' => '10.8.0.1'],
            ['.id' => '*2', 'address' => '10.9.0.1'],
        ];

        $plan = RouterOsConnectionService::planRadiusClientChanges($desired, $existing, ['10.8.0.1', '10.9.0.1']);

        $this->assertSame(['Remove stale RADIUS client (10.9.0.1, *2)' => '*2'], $plan['remove']);
    }

    public function test_plan_radius_client_changes_never_touches_an_unmanaged_address(): void
    {
        // A RADIUS client an admin added by hand for something unrelated --
        // its address matches neither of this app's known Pi endpoints, so
        // it must never be removed regardless of what tunnel_mode says.
        $desired = ['wireguard' => ['address' => '10.8.0.1']];
        $existing = [
            ['.id' => '*1', 'address' => '10.8.0.1'],
            ['.id' => '*9', 'address' => '203.0.113.50'],
        ];

        $plan = RouterOsConnectionService::planRadiusClientChanges($desired, $existing, ['10.8.0.1', '10.9.0.1']);

        $this->assertSame([], $plan['remove']);
    }

    public function test_plan_radius_client_changes_reorders_wireguard_in_front_of_zerotier(): void
    {
        // Confirmed live 2026-12-09 on RB5009: the ZeroTier entry had been
        // on the router for months (its original tunnel_mode), WireGuard
        // only got added later when switched to dual-mode -- this sync's
        // own add-if-missing logic appended it at the end instead of
        // reordering, leaving the dead tunnel first forever. RouterOS
        // tries /radius clients strictly in list order, so every login
        // paid the full timeout against the dead entry first.
        $desired = [
            'wireguard' => ['address' => '10.8.0.1'],
            'zerotier' => ['address' => '10.9.0.1'],
        ];
        $existing = [
            ['.id' => '*0', 'address' => '10.9.0.1'],
            ['.id' => '*1', 'address' => '10.8.0.1'],
        ];

        $plan = RouterOsConnectionService::planRadiusClientChanges($desired, $existing, ['10.8.0.1', '10.9.0.1']);

        $this->assertSame(['numbers' => '*1', 'destination' => '*0'], $plan['move']);
        $this->assertSame([], $plan['add']);
        $this->assertSame([], $plan['remove']);
    }

    public function test_plan_radius_client_changes_does_not_reorder_when_already_correct(): void
    {
        $desired = [
            'wireguard' => ['address' => '10.8.0.1'],
            'zerotier' => ['address' => '10.9.0.1'],
        ];
        $existing = [
            ['.id' => '*0', 'address' => '10.8.0.1'],
            ['.id' => '*1', 'address' => '10.9.0.1'],
        ];

        $plan = RouterOsConnectionService::planRadiusClientChanges($desired, $existing, ['10.8.0.1', '10.9.0.1']);

        $this->assertNull($plan['move']);
    }

    public function test_plan_radius_client_changes_never_reorders_a_single_tunnel_router(): void
    {
        $desired = ['wireguard' => ['address' => '10.8.0.1']];
        $existing = [['.id' => '*0', 'address' => '10.8.0.1']];

        $plan = RouterOsConnectionService::planRadiusClientChanges($desired, $existing, ['10.8.0.1', '10.9.0.1']);

        $this->assertNull($plan['move']);
    }

    #[DataProvider('zeroTierActionsProvider')]
    public function test_zerotier_actions_needed(array $state, array $expected): void
    {
        $this->assertSame($expected, RouterOsConnectionService::zeroTierActionsNeeded($state));
    }

    public static function zeroTierActionsProvider(): array
    {
        return [
            'no instance found -- nothing to do until the package/instance exists' => [
                ['instance_id' => null, 'instance_disabled' => true, 'network_joined' => false, 'network_authorized' => false, 'interface_id' => null, 'address_assigned' => false],
                [],
            ],
            'enabled, joined, authorized, and addressed -- nothing to do' => [
                ['instance_id' => '*1', 'instance_disabled' => false, 'network_joined' => true, 'network_authorized' => true, 'interface_id' => '*A', 'address_assigned' => true],
                [],
            ],
            'disabled and not joined -- enable, join, and address all needed' => [
                ['instance_id' => '*1', 'instance_disabled' => true, 'network_joined' => false, 'network_authorized' => false, 'interface_id' => null, 'address_assigned' => false],
                ['enable', 'join', 'address'],
            ],
            'enabled but not joined -- confirmed live scenario: "/zerotier enable" was run by hand without ever joining the network' => [
                ['instance_id' => '*1', 'instance_disabled' => false, 'network_joined' => false, 'network_authorized' => false, 'interface_id' => null, 'address_assigned' => false],
                ['join', 'address'],
            ],
            'joined and authorized but no IP bound -- confirmed live 2026-09-21: the controller\'s own ipAssignments value is never auto-pushed to the interface' => [
                ['instance_id' => '*1', 'instance_disabled' => false, 'network_joined' => true, 'network_authorized' => true, 'interface_id' => '*A', 'address_assigned' => false],
                ['address'],
            ],
            'joined but stuck ACCESS_DENIED -- confirmed live 2026-09-21: RouterOS never re-requests network status on its own once the controller authorizes the node afterward, so rejoin is forced (and address along with it, since removing the interface drops its address too)' => [
                ['instance_id' => '*1', 'instance_disabled' => false, 'network_joined' => true, 'network_authorized' => false, 'interface_id' => '*A', 'address_assigned' => true],
                ['rejoin', 'address'],
            ],
        ];
    }

    #[DataProvider('zeroTierStateProvider')]
    public function test_map_zerotier_state(?array $instanceRow, ?array $interfaceRow, array $expected): void
    {
        $this->assertSame($expected, RouterOsConnectionService::mapZeroTierState($instanceRow, $interfaceRow));
    }

    public static function zeroTierStateProvider(): array
    {
        return [
            'no matching instance row at all, not joined' => [
                null,
                null,
                ['instance_id' => null, 'instance_disabled' => false, 'network_joined' => false, 'network_authorized' => false, 'interface_id' => null, 'address_assigned' => false],
            ],
            'explicitly enabled (disabled=no), confirmed live output shape, not joined' => [
                ['.id' => '*1', 'name' => 'zt1', 'disabled' => 'no', 'port' => '9993'],
                null,
                ['instance_id' => '*1', 'instance_disabled' => false, 'network_joined' => false, 'network_authorized' => false, 'interface_id' => null, 'address_assigned' => false],
            ],
            'explicitly disabled' => [
                ['.id' => '*1', 'name' => 'zt1', 'disabled' => 'yes'],
                null,
                ['instance_id' => '*1', 'instance_disabled' => true, 'network_joined' => false, 'network_authorized' => false, 'interface_id' => null, 'address_assigned' => false],
            ],
            'disabled key entirely absent -- regression: must default to NOT disabled, not disabled; joined and authorized -- confirmed live 2026-09-21 raw "/zerotier interface print" status property, uppercase "OK"' => [
                ['.id' => '*1', 'name' => 'zt1', 'port' => '9993'],
                ['.id' => '*A', 'network' => 'abcd1234abcd1234', 'status' => 'OK'],
                ['instance_id' => '*1', 'instance_disabled' => false, 'network_joined' => true, 'network_authorized' => true, 'interface_id' => '*A', 'address_assigned' => false],
            ],
            'joined but status is anything other than "OK" -- the exact denied string was never confirmed live, so this only asserts the not-equal-OK branch, not a specific value' => [
                ['.id' => '*1', 'name' => 'zt1', 'disabled' => 'no'],
                ['.id' => '*A', 'network' => 'abcd1234abcd1234', 'status' => 'ACCESS_DENIED'],
                ['instance_id' => '*1', 'instance_disabled' => false, 'network_joined' => true, 'network_authorized' => false, 'interface_id' => '*A', 'address_assigned' => false],
            ],
        ];
    }

    #[DataProvider('addressListProvider')]
    public function test_normalize_address_list(string $addresses, array $expected): void
    {
        $this->assertSame($expected, RouterOsConnectionService::normalizeAddressList($addresses));
    }

    public static function addressListProvider(): array
    {
        return [
            'single subnet' => ['10.8.0.0/24', ['10.8.0.0/24']],
            'two subnets already sorted' => ['10.8.0.0/24,10.9.0.0/24', ['10.8.0.0/24', '10.9.0.0/24']],
            // Order must not matter -- RouterOS or this app listing the same
            // two subnets in a different order must not look like a diff.
            'two subnets in reverse order normalize the same' => ['10.9.0.0/24,10.8.0.0/24', ['10.8.0.0/24', '10.9.0.0/24']],
            'whitespace around entries is trimmed' => ['10.8.0.0/24, 10.9.0.0/24', ['10.8.0.0/24', '10.9.0.0/24']],
            'empty string' => ['', []],
        ];
    }

    /**
     * 2026-10-15, Phase 3 of the router-wizard request: planTrunkPortChanges()
     * is the pure diff logic behind syncTrunkPorts() -- see that method's
     * docblock for the full safety scope (additive-only, never a removal).
     */
    public function test_plan_trunk_port_changes_adds_a_missing_bridge_port(): void
    {
        $plan = RouterOsConnectionService::planTrunkPortChanges(
            desiredTrunkPorts: ['ether2'],
            lanBridgeName: 'bridge-lan',
            existingBridgePorts: [],
            desiredVlanIds: [],
            existingBridgeVlanRows: [],
        );

        $this->assertSame(['Add bridge port (ether2)' => 'ether2'], $plan['add_bridge_ports']);
        $this->assertSame([], $plan['add_vlan_tags']);
    }

    public function test_plan_trunk_port_changes_leaves_an_already_present_bridge_port_alone(): void
    {
        $plan = RouterOsConnectionService::planTrunkPortChanges(
            desiredTrunkPorts: ['ether2'],
            lanBridgeName: 'bridge-lan',
            existingBridgePorts: [
                ['.id' => '*1', 'bridge' => 'bridge-lan', 'interface' => 'ether2', 'frame-types' => 'admit-only-vlan-tagged'],
            ],
            desiredVlanIds: [],
            existingBridgeVlanRows: [],
        );

        $this->assertSame([], $plan['add_bridge_ports']);
    }

    public function test_plan_trunk_port_changes_appends_a_missing_tag_without_disturbing_existing_members(): void
    {
        $plan = RouterOsConnectionService::planTrunkPortChanges(
            desiredTrunkPorts: ['ether2', 'ether6'],
            lanBridgeName: 'bridge-lan',
            existingBridgePorts: [
                ['.id' => '*1', 'bridge' => 'bridge-lan', 'interface' => 'ether2', 'frame-types' => 'admit-only-vlan-tagged'],
                ['.id' => '*2', 'bridge' => 'bridge-lan', 'interface' => 'ether6', 'frame-types' => 'admit-only-vlan-tagged'],
            ],
            desiredVlanIds: [20],
            existingBridgeVlanRows: [
                ['.id' => '*10', 'bridge' => 'bridge-lan', 'vlan-ids' => '20', 'tagged' => 'bridge-lan,ether2'],
            ],
        );

        $this->assertSame([], $plan['add_bridge_ports']);
        $this->assertSame(
            ['Add VLAN 20 tag (ether6)' => ['row_id' => '*10', 'tagged' => 'bridge-lan,ether2,ether6']],
            $plan['add_vlan_tags'],
        );
    }

    public function test_plan_trunk_port_changes_is_a_no_op_when_every_trunk_port_is_already_tagged(): void
    {
        $plan = RouterOsConnectionService::planTrunkPortChanges(
            desiredTrunkPorts: ['ether2', 'ether6'],
            lanBridgeName: 'bridge-lan',
            existingBridgePorts: [
                ['.id' => '*1', 'bridge' => 'bridge-lan', 'interface' => 'ether2', 'frame-types' => 'admit-only-vlan-tagged'],
                ['.id' => '*2', 'bridge' => 'bridge-lan', 'interface' => 'ether6', 'frame-types' => 'admit-only-vlan-tagged'],
            ],
            desiredVlanIds: [20],
            existingBridgeVlanRows: [
                ['.id' => '*10', 'bridge' => 'bridge-lan', 'vlan-ids' => '20', 'tagged' => 'bridge-lan,ether2,ether6'],
            ],
        );

        $this->assertSame([], $plan['add_bridge_ports']);
        $this->assertSame([], $plan['add_vlan_tags']);
        $this->assertSame([], $plan['skipped_vlans']);
        $this->assertSame([], $plan['drift']['orphaned_bridge_ports']);
        $this->assertSame([], $plan['drift']['orphaned_vlan_tags']);
    }

    public function test_plan_trunk_port_changes_skips_a_vlan_with_no_existing_bridge_vlan_row_rather_than_creating_one(): void
    {
        $plan = RouterOsConnectionService::planTrunkPortChanges(
            desiredTrunkPorts: ['ether2'],
            lanBridgeName: 'bridge-lan',
            existingBridgePorts: [
                ['.id' => '*1', 'bridge' => 'bridge-lan', 'interface' => 'ether2', 'frame-types' => 'admit-only-vlan-tagged'],
            ],
            desiredVlanIds: [50],
            existingBridgeVlanRows: [],
        );

        $this->assertSame([], $plan['add_vlan_tags']);
        $this->assertSame(['50'], $plan['skipped_vlans']);
    }

    public function test_plan_trunk_port_changes_ignores_a_dynamic_placeholder_vlan_row(): void
    {
        $plan = RouterOsConnectionService::planTrunkPortChanges(
            desiredTrunkPorts: ['ether2'],
            lanBridgeName: 'bridge-lan',
            existingBridgePorts: [],
            desiredVlanIds: [20],
            existingBridgeVlanRows: [
                ['.id' => '*10', 'bridge' => 'bridge-lan', 'vlan-ids' => '20', 'tagged' => '', 'dynamic' => 'true'],
            ],
        );

        $this->assertSame([], $plan['add_vlan_tags']);
        $this->assertSame(['20'], $plan['skipped_vlans']);
    }

    public function test_plan_trunk_port_changes_reports_drift_without_producing_a_removal_step(): void
    {
        $plan = RouterOsConnectionService::planTrunkPortChanges(
            desiredTrunkPorts: ['ether2'],
            lanBridgeName: 'bridge-lan',
            existingBridgePorts: [
                ['.id' => '*1', 'bridge' => 'bridge-lan', 'interface' => 'ether2', 'frame-types' => 'admit-only-vlan-tagged'],
                // A previously-configured trunk port no longer in settings --
                // still a bridge member, still tagged-only, but not desired.
                ['.id' => '*2', 'bridge' => 'bridge-lan', 'interface' => 'ether5', 'frame-types' => 'admit-only-vlan-tagged'],
                // A legitimate non-trunk bridge member (e.g. the pi/mgmt port)
                // must never be flagged as drift -- it isn't tagged-only.
                ['.id' => '*3', 'bridge' => 'bridge-lan', 'interface' => 'ether3', 'frame-types' => 'admit-only-untagged'],
            ],
            desiredVlanIds: [20],
            existingBridgeVlanRows: [
                ['.id' => '*10', 'bridge' => 'bridge-lan', 'vlan-ids' => '20', 'tagged' => 'bridge-lan,ether2,ether5'],
            ],
        );

        $this->assertSame(['ether5'], $plan['drift']['orphaned_bridge_ports']);
        $this->assertSame(['20' => ['ether5']], $plan['drift']['orphaned_vlan_tags']);
        // Drift is reporting-only -- never a removal step.
        $this->assertSame([], $plan['add_bridge_ports']);
        $this->assertSame([], $plan['add_vlan_tags']);
    }

    /**
     * Confirmed live 2026-12-08, twice, on two separate freshly-reset
     * routers: every physical port RouterOS ships pre-bridged into its
     * own factory-default bridge ("bridge", comment=defconf) collides
     * with generateFreshInfrastructureScript()'s own bridge-lan creation
     * and aborts the whole script -- see clearFactoryBridgePortCollisions()'s
     * own docblock.
     */
    public function test_plan_factory_bridge_port_collisions_matches_only_target_ports_on_the_literal_factory_bridge(): void
    {
        $matches = RouterOsConnectionService::planFactoryBridgePortCollisions(
            rows: [
                ['.id' => '*0', 'interface' => 'ether2', 'bridge' => 'bridge', 'comment' => 'defconf'],
                ['.id' => '*1', 'interface' => 'ether3', 'bridge' => 'bridge', 'comment' => 'defconf'],
                // Not one of this router's target ports -- must be left alone.
                ['.id' => '*2', 'interface' => 'ether4', 'bridge' => 'bridge', 'comment' => 'defconf'],
                // A target port, but already correctly in bridge-lan -- nothing to clear.
                ['.id' => '*9', 'interface' => 'ether5', 'bridge' => 'bridge-lan', 'comment' => ''],
            ],
            targetPorts: ['ether2', 'ether3', 'ether5'],
        );

        $this->assertSame(['*0' => 'ether2', '*1' => 'ether3'], $matches);
    }

    public function test_plan_factory_bridge_port_collisions_never_touches_a_non_factory_bridge_even_if_named_the_same_port(): void
    {
        $matches = RouterOsConnectionService::planFactoryBridgePortCollisions(
            rows: [
                // An admin's own unrelated bridge happens to use the same
                // interface name -- must never be touched, since it isn't
                // the literal factory bridge with the defconf comment.
                ['.id' => '*5', 'interface' => 'ether2', 'bridge' => 'bridge', 'comment' => 'manually configured'],
            ],
            targetPorts: ['ether2'],
        );

        $this->assertSame([], $matches);
    }

    public function test_plan_factory_bridge_port_collisions_returns_nothing_for_a_router_with_no_factory_bridge_at_all(): void
    {
        $matches = RouterOsConnectionService::planFactoryBridgePortCollisions(rows: [], targetPorts: ['ether2', 'ether3']);

        $this->assertSame([], $matches);
    }
}
