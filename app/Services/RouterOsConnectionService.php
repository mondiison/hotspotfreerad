<?php

namespace App\Services;

use App\Models\Router;
use App\Models\TrustedWifiDevice;
use App\Support\ContentFilter;
use App\Support\PaymentGatewayCatalog;
use Illuminate\Support\Collection;
use RouterOS\Client;
use RouterOS\Config;
use RouterOS\Query;

class RouterOsConnectionService
{
    public function __construct(private readonly MikroTikProvisioningService $provisioning) {}

    /**
     * Short timeouts so a "Test Connection" click or a monitoring page load
     * never hangs the web request on an offline router -- fail fast instead.
     *
     * For a router with a ZeroTier fallback configured (`tunnel_mode`), this
     * tries each candidate host in order and returns the first one that
     * actually connects -- `evilfreelancer/routeros-api-php`'s Client
     * connects synchronously in its constructor (confirmed), so a failed
     * attempt throws immediately and this can just try the next host. Every
     * caller in this file already wraps its whole client()+query() sequence
     * in one try/catch, so this fallback needed zero changes anywhere else.
     * Worst case for a fully-unreachable dual-mode router, this roughly
     * doubles the wait before reporting failure -- accepted deliberately
     * over splitting the timeout budget per host, which would risk a false
     * "offline" verdict on a slow-but-working link.
     */
    public function client(Router $router, int $timeoutSeconds = 5): Client
    {
        $lastException = null;

        foreach (self::candidateHosts($router) as $host) {
            try {
                return new Client(new Config([
                    'host' => $host,
                    'user' => (string) $router->api_username,
                    'pass' => (string) $router->api_password,
                    'port' => (int) ($router->api_port ?: Router::API_PORT),
                    'timeout' => $timeoutSeconds,
                    'socket_timeout' => $timeoutSeconds,
                    'attempts' => 1,
                ]));
            } catch (\Throwable $e) {
                $lastException = $e;
            }
        }

        throw $lastException ?? new \RuntimeException('No tunnel host configured for this router.');
    }

    /**
     * Which host(s) to try reaching this router on, in order, based on its
     * `tunnel_mode`. Pure branch, pulled out so it's unit testable without a
     * live connection -- matches this file's existing static-helper pattern
     * (mapLeaseRows(), missingWalledGardenEntries()).
     *
     * @return list<string>
     */
    public static function candidateHosts(Router $router): array
    {
        return match ($router->tunnel_mode) {
            'zerotier' => array_values(array_filter([$router->zerotier_ip])),
            'wireguard_zerotier' => array_values(array_filter([$router->wireguard_internal_ip, $router->zerotier_ip])),
            default => array_values(array_filter([$router->wireguard_internal_ip])),
        };
    }

    public function isConfigured(Router $router): bool
    {
        return filled($router->api_username) && filled($router->api_password);
    }

    /**
     * @return array{success: bool, identity?: string, error?: string}
     */
    public function testConnection(Router $router): array
    {
        if (! $this->isConfigured($router)) {
            return [
                'success' => false,
                'error' => 'No RouterOS API credentials generated for this router yet. Save the router again to generate them, then re-run the script on the physical router.',
            ];
        }

        try {
            $identity = $this->client($router)
                ->query(new Query('/system/identity/print'))
                ->read();

            return [
                'success' => true,
                'identity' => $identity[0]['name'] ?? null,
            ];
        } catch (\Throwable $e) {
            return [
                'success' => false,
                'error' => $e->getMessage(),
            ];
        }
    }

    /**
     * One instantaneous traffic sample for an interface, using RouterOS's
     * `once` flag so the command returns immediately instead of streaming.
     *
     * @return array{success: bool, rx_bits_per_second?: int, tx_bits_per_second?: int, error?: string}
     */
    public function liveTrafficSample(Router $router, string $interface = 'wg-saas'): array
    {
        if (! $this->isConfigured($router)) {
            return ['success' => false, 'error' => 'RouterOS API credentials not generated yet.'];
        }

        try {
            $response = $this->client($router)
                ->query(
                    (new Query('/interface/monitor-traffic'))
                        ->equal('interface', $interface)
                        ->equal('once', '')
                )
                ->read();

            return [
                'success' => true,
                'rx_bits_per_second' => (int) ($response[0]['rx-bits-per-second'] ?? 0),
                'tx_bits_per_second' => (int) ($response[0]['tx-bits-per-second'] ?? 0),
            ];
        } catch (\Throwable $e) {
            return ['success' => false, 'error' => $e->getMessage()];
        }
    }

    /**
     * Every interface RouterOS knows about, for populating a picker instead
     * of making an admin already know (and type out by hand) an interface
     * name like "wifi-mgmt" before Live Bandwidth can show anything.
     *
     * @return array{success: bool, interfaces?: list<array{name: string, type: ?string, running: bool, disabled: bool}>, error?: string}
     */
    public function listInterfaces(Router $router): array
    {
        if (! $this->isConfigured($router)) {
            return ['success' => false, 'error' => 'RouterOS API credentials not generated yet.'];
        }

        try {
            $response = $this->client($router)->query(new Query('/interface/print'))->read();

            $interfaces = collect($response)
                ->filter(fn ($row) => is_array($row) && filled($row['name'] ?? null))
                ->map(fn (array $row): array => [
                    'name' => (string) $row['name'],
                    'type' => $row['type'] ?? null,
                    'running' => filled($row['running'] ?? null) && $row['running'] !== 'false',
                    'disabled' => filled($row['disabled'] ?? null) && $row['disabled'] !== 'false',
                ])
                ->sortBy('name')
                ->values()
                ->all();

            return ['success' => true, 'interfaces' => $interfaces];
        } catch (\Throwable $e) {
            return ['success' => false, 'error' => $e->getMessage()];
        }
    }

    /**
     * A batch of nearby Wi-Fi networks. `/interface/wireless/scan` (and its
     * wifiwave2 equivalent `/interface/wifi/scan`) normally streams results
     * until cancelled; this reads a limited batch via the `count` option and
     * closes the connection, which should implicitly stop the scan on the
     * router side. Verify this actually stops cleanly on your RouterOS
     * version/hardware -- an interrupted scan command has historically been
     * a source of stuck API sessions on some RouterOS releases.
     *
     * @return array{success: bool, networks?: list<array{ssid: ?string, frequency: ?string, signal: ?string}>, error?: string}
     */
    public function scanWifi(Router $router, string $interface, bool $legacyWireless = false): array
    {
        if (! $this->isConfigured($router)) {
            return ['success' => false, 'error' => 'RouterOS API credentials not generated yet.'];
        }

        $path = $legacyWireless ? '/interface/wireless/scan' : '/interface/wifi/scan';

        try {
            $response = $this->client($router, 8)
                ->query((new Query($path))->equal('interface', $interface))
                ->read(true, ['count' => 20]);

            $networks = collect($response)
                ->filter(fn ($row) => is_array($row))
                ->map(fn (array $row): array => [
                    'ssid' => $row['ssid'] ?? null,
                    'frequency' => $row['frequency'] ?? null,
                    'signal' => $row['signal-strength'] ?? $row['rssi'] ?? null,
                ])
                ->filter(fn (array $network): bool => filled($network['ssid']))
                ->values()
                ->all();

            return ['success' => true, 'networks' => $networks];
        } catch (\Throwable $e) {
            return ['success' => false, 'error' => $e->getMessage()];
        }
    }

    /**
     * DHCP leases for a network, optionally filtered to one DHCP server
     * (e.g. "dhcp-mgmt"). Deliberately DHCP-based rather than reading the
     * wireless/wifi registration-table -- a registration-table query would
     * only ever show clients associated to the MikroTik's own radio, which
     * is useless once a network's AP is an external device (e.g. a Ruijie
     * AP bridged into the same VLAN) that never associates to the MikroTik
     * radio at all. DHCP leases are recorded by the router regardless of
     * which physical AP the client came through, as long as it's bridged
     * into the router-managed network -- see the fixed dhcp-mgmt/dhcp-staff/
     * dhcp-pos/dhcp-hotspot server names in MikroTikProvisioningService.
     *
     * @return array{success: bool, leases?: list<array{mac_address: string, ip_address: ?string, hostname: ?string, status: ?string, last_seen: ?string, server: ?string}>, error?: string}
     */
    public function dhcpLeases(Router $router, ?string $server = null): array
    {
        if (! $this->isConfigured($router)) {
            return ['success' => false, 'error' => 'RouterOS API credentials not generated yet.'];
        }

        try {
            $query = new Query('/ip/dhcp-server/lease/print');

            if ($server !== null) {
                $query->where('server', $server);
            }

            $response = $this->client($router)->query($query)->read();

            return ['success' => true, 'leases' => self::mapLeaseRows($response, $server)];
        } catch (\Throwable $e) {
            return ['success' => false, 'error' => $e->getMessage()];
        }
    }

    /**
     * Pure row-mapping logic pulled out of dhcpLeases() so it can be unit
     * tested without a live RouterOS connection.
     *
     * @param  list<array<string,mixed>>  $rows
     * @return list<array{mac_address: string, ip_address: ?string, hostname: ?string, status: ?string, last_seen: ?string, server: ?string}>
     */
    public static function mapLeaseRows(array $rows, ?string $server = null): array
    {
        return collect($rows)
            ->filter(fn ($row) => is_array($row) && filled($row['mac-address'] ?? null))
            ->map(fn (array $row): array => [
                'mac_address' => (string) $row['mac-address'],
                'ip_address' => $row['active-address'] ?? $row['address'] ?? null,
                'hostname' => $row['host-name'] ?? null,
                'status' => $row['status'] ?? null,
                'last_seen' => $row['last-seen'] ?? null,
                'server' => $row['server'] ?? $server,
            ])
            ->values()
            ->all();
    }

    /**
     * Forces a device off an already-authenticated hotspot session the
     * moment its access is revoked (subscription/POS device expiry) --
     * confirmed live 2026-09-28, from a direct report: revoking RADIUS
     * access alone leaves an already-connected phone's Wi-Fi/DHCP lease
     * completely untouched, since RouterOS only consults RADIUS at
     * login/session-renewal time, not on every packet, so its traffic just
     * silently stops working. Most phones don't spontaneously re-open their
     * captive-portal login screen once they've already decided they have
     * working internet, so a customer sees what looks like a bad network
     * rather than an expired plan, until they manually disconnect and
     * reconnect. Removing the matching `/ip/hotspot/active` entry is the
     * actual mechanism that ends an authenticated hotspot session --
     * RouterOS then intercepts the device's very next request and serves
     * the login page again. The DHCP lease is removed too, forcing a fresh
     * DHCP negotiation on reconnect as a second layer -- but the active-
     * session removal is what actually solves the "customer has no idea
     * they need to log in again" problem; the lease alone would not.
     *
     * A no-op, not a failure, when the mac isn't currently active on this
     * router at all -- the common case, since most expiries happen well
     * after a device already went idle/out of range on its own.
     *
     * @return array{success: bool, steps: list<array{label: string, success: bool, error: ?string}>}
     */
    public function disconnectHotspotUser(Router $router, string $macAddress): array
    {
        if (! $this->isConfigured($router)) {
            return [
                'success' => false,
                'steps' => [['label' => 'Disconnect hotspot user', 'success' => false, 'error' => 'No RouterOS API credentials generated for this router yet.']],
            ];
        }

        $needle = self::normalizeMacAddress($macAddress);

        try {
            $client = $this->client($router, 8);

            $activeRow = collect($client->query(new Query('/ip/hotspot/active/print'))->read())
                ->first(fn ($row) => is_array($row) && self::normalizeMacAddress((string) ($row['mac-address'] ?? '')) === $needle);

            $leaseRow = collect($client->query(new Query('/ip/dhcp-server/lease/print'))->read())
                ->first(fn ($row) => is_array($row) && self::normalizeMacAddress((string) ($row['mac-address'] ?? '')) === $needle);
        } catch (\Throwable $e) {
            return ['success' => false, 'steps' => [['label' => 'Disconnect hotspot user', 'success' => false, 'error' => $e->getMessage()]]];
        }

        if ($activeRow === null && $leaseRow === null) {
            return [
                'success' => true,
                'steps' => [['label' => 'Disconnect hotspot user', 'success' => true, 'error' => 'Device is not currently active on this router, skipped.']],
            ];
        }

        $steps = [];

        if ($activeRow !== null) {
            $steps['Remove active hotspot session'] = (new Query('/ip/hotspot/active/remove'))
                ->equal('numbers', (string) ($activeRow['.id'] ?? ''));
        }

        if ($leaseRow !== null) {
            $steps['Remove DHCP lease'] = (new Query('/ip/dhcp-server/lease/remove'))
                ->equal('numbers', (string) ($leaseRow['.id'] ?? ''));
        }

        return $this->runSteps($router, $steps);
    }

    /**
     * Makes the router ask RADIUS about [macAddress] again. A MAC-auth
     * hotspot (POS/Staff/Mgmt) only tries a device's MAC once, when the
     * device first appears; a "no" is then kept on its /ip hotspot host
     * entry and never re-checked. Confirmed live 2026-12-31: a phone that
     * joined POS Wi-Fi before it was registered stayed blocked after
     * registering until its host entry was removed by hand, then logged
     * in on its very next request. Only an unauthorized host entry is
     * removed, so a device that is already browsing is never interrupted.
     */
    public function forgetHotspotHost(Router $router, string $macAddress): array
    {
        if (! $this->isConfigured($router)) {
            return ['success' => false, 'error' => 'No RouterOS API credentials generated for this router yet.'];
        }

        $needle = self::normalizeMacAddress($macAddress);

        try {
            $rows = $this->client($router, 8)
                ->query(new Query('/ip/hotspot/host/print'))
                ->read();
        } catch (\Throwable $e) {
            return ['success' => false, 'error' => $e->getMessage()];
        }

        $ids = collect($rows)
            ->filter(fn ($row) => is_array($row)
                && self::normalizeMacAddress((string) ($row['mac-address'] ?? '')) === $needle
                && ! in_array(strtolower((string) ($row['authorized'] ?? 'false')), ['true', 'yes'], true))
            ->map(fn ($row) => (string) ($row['.id'] ?? ''))
            ->filter()
            ->values();

        if ($ids->isEmpty()) {
            return ['success' => true, 'removed' => 0];
        }

        $steps = [];

        foreach ($ids as $index => $id) {
            $steps['Forget hotspot host '.($index + 1)] = (new Query('/ip/hotspot/host/remove'))
                ->equal('numbers', $id);
        }

        $result = $this->runSteps($router, $steps);

        return ['success' => (bool) ($result['success'] ?? false), 'removed' => $ids->count()];
    }

    /**
     * The PPPoE sibling of disconnectHotspotUser() above -- confirmed live
     * 2026-11-10, direct report: an expired PPPoE subscriber's already-
     * established PPP session kept passing traffic until the router was
     * manually restarted, the exact same "RADIUS only gets checked at
     * login/renewal, never mid-session" root cause the hotspot version was
     * fixed for. Genuinely simpler than the hotspot case -- a PPP session
     * is identified by its own username (`name` on `/ppp/active/print`),
     * never a MAC address, so there's no DHCP lease to also remove (PPPoE
     * addresses a session via IPCP, not DHCP) and no MAC-normalization
     * matching needed at all.
     *
     * A no-op, not a failure, when this username isn't currently active on
     * this router -- the common case, since most expiries happen well
     * after a session already went idle/disconnected on its own.
     *
     * @return array{success: bool, steps: list<array{label: string, success: bool, error: ?string}>}
     */
    public function disconnectPppoeUser(Router $router, string $username): array
    {
        if (! $this->isConfigured($router)) {
            return [
                'success' => false,
                'steps' => [['label' => 'Disconnect PPPoE session', 'success' => false, 'error' => 'No RouterOS API credentials generated for this router yet.']],
            ];
        }

        try {
            $client = $this->client($router, 8);

            $activeRow = collect($client->query(new Query('/ppp/active/print'))->read())
                ->first(fn ($row) => is_array($row) && (string) ($row['name'] ?? '') === $username);
        } catch (\Throwable $e) {
            return ['success' => false, 'steps' => [['label' => 'Disconnect PPPoE session', 'success' => false, 'error' => $e->getMessage()]]];
        }

        if ($activeRow === null) {
            return [
                'success' => true,
                'steps' => [['label' => 'Disconnect PPPoE session', 'success' => true, 'error' => 'Session is not currently active on this router, skipped.']],
            ];
        }

        return $this->runSteps($router, [
            'Remove active PPPoE session' => (new Query('/ppp/active/remove'))
                ->equal('numbers', (string) ($activeRow['.id'] ?? '')),
        ]);
    }

    /**
     * Same shape as RadiusProvisioningService's own private mac-address
     * normalizer -- kept separate rather than shared, since that one lives
     * on a class this service doesn't otherwise depend on, and both are
     * simple one-liners unlikely to drift.
     */
    private static function normalizeMacAddress(string $macAddress): string
    {
        $hex = strtoupper(preg_replace('/[^A-Fa-f0-9]/', '', $macAddress) ?? '');

        return implode(':', str_split(substr($hex, 0, 12), 2));
    }

    /**
     * A read-only RouterOS "terminal" -- accepts a CLI-style `print` command
     * (e.g. "/interface print", "/ip hotspot active print where server=hotspot1")
     * and runs it as a live API query. Only `print` is accepted; this is
     * belt-and-braces on top of the API user's own read-only policy
     * (`policy=read,api,!write,...`), which already rejects any write
     * command RouterOS-side regardless of what's typed here.
     *
     * @return array{success: bool, path?: string, rows?: list<array<string,mixed>>, error?: string}
     */
    public function runReadOnlyCommand(Router $router, string $command): array
    {
        if (! $this->isConfigured($router)) {
            return ['success' => false, 'error' => 'RouterOS API credentials not generated yet.'];
        }

        $parsed = self::parseReadOnlyCommand($command);

        if ($parsed === null) {
            return [
                'success' => false,
                'error' => 'Only read-only "print" commands run in this box, for example "/interface print". To change configuration, use "Run a write script (add/set/remove)" below it.',
            ];
        }

        try {
            $query = new Query(self::readOnlyQueryPath($parsed['path']));

            foreach ($parsed['filters'] as $key => $value) {
                $query->where($key, $value);
            }

            $response = $this->client($router, 8)->query($query)->read();

            $rows = collect($response)->filter(fn ($row) => is_array($row))->values()->all();

            return ['success' => true, 'path' => $parsed['path'], 'rows' => $rows];
        } catch (\Throwable $e) {
            return ['success' => false, 'error' => $e->getMessage()];
        }
    }

    /**
     * Parses a CLI-style RouterOS command into an API path plus simple
     * equality filters. Returns null for anything that isn't a plain
     * `print` command (no `add`/`set`/`remove`/`monitor`/etc.), so callers
     * can reject it before it ever reaches the router.
     *
     * @return array{path: string, filters: array<string,string>}|null
     */
    public static function parseReadOnlyCommand(string $command): ?array
    {
        $command = trim($command);

        if ($command === '' || ! preg_match_all('/[^\s"]+="[^"]*"|"[^"]*"|\S+/', $command, $matches)) {
            return null;
        }

        $tokens = $matches[0];
        $lowerTokens = array_map('strtolower', $tokens);

        $disallowed = ['add', 'set', 'remove', 'enable', 'disable', 'reset', 'export', 'import', 'reboot', 'shutdown', 'monitor', 'scan', 'flush', 'reset-configuration'];
        if (array_intersect($lowerTokens, $disallowed) !== []) {
            return null;
        }

        $printIndex = array_search('print', $lowerTokens, true);
        if ($printIndex === false || $printIndex === 0) {
            return null;
        }

        $pathSegments = array_filter(
            array_map(fn (string $token): string => trim($token, '/'), array_slice($tokens, 0, $printIndex)),
            fn (string $segment): bool => $segment !== ''
        );

        if ($pathSegments === []) {
            return null;
        }

        $path = '/'.implode('/', $pathSegments);
        $filters = [];

        $whereIndex = array_search('where', array_slice($lowerTokens, $printIndex + 1), true);
        if ($whereIndex !== false) {
            foreach (array_slice($tokens, $printIndex + 1 + $whereIndex + 1) as $clause) {
                if (! str_contains($clause, '=')) {
                    continue;
                }

                [$key, $value] = explode('=', $clause, 2);
                $key = trim($key);

                if ($key === '' || ! preg_match('/^[a-zA-Z0-9\-]+$/', $key)) {
                    return null;
                }

                $value = trim($value);
                if (strlen($value) >= 2 && str_starts_with($value, '"') && str_ends_with($value, '"')) {
                    $value = substr($value, 1, -1);
                }

                $filters[$key] = $value;
            }
        }

        return ['path' => $path, 'filters' => $filters];
    }

    /**
     * `parseReadOnlyCommand()` returns the bare menu path (e.g. "/system/resource")
     * for display purposes -- the actual RouterOS API command needs the trailing
     * verb, since "/system/resource" alone isn't executable ("no such command").
     */
    public static function readOnlyQueryPath(string $menuPath): string
    {
        return rtrim($menuPath, '/').'/print';
    }

    /**
     * CPU/RAM/disk/uptime snapshot from `/system/resource/print`.
     *
     * @return array{success: bool, cpu_percent?: int, ram_used_bytes?: int, ram_total_bytes?: int, disk_used_bytes?: int, disk_total_bytes?: int, uptime_seconds?: int, board_name?: ?string, version?: ?string, error?: string}
     */
    public function systemResource(Router $router): array
    {
        if (! $this->isConfigured($router)) {
            return ['success' => false, 'error' => 'RouterOS API credentials not generated yet.'];
        }

        try {
            $response = $this->client($router)->query(new Query('/system/resource/print'))->read();
            $row = $response[0] ?? [];

            $totalMemory = (int) ($row['total-memory'] ?? 0);
            $freeMemory = (int) ($row['free-memory'] ?? 0);
            $totalHdd = (int) ($row['total-hdd-space'] ?? 0);
            $freeHdd = (int) ($row['free-hdd-space'] ?? 0);

            return [
                'success' => true,
                'cpu_percent' => (int) ($row['cpu-load'] ?? 0),
                'ram_used_bytes' => max(0, $totalMemory - $freeMemory),
                'ram_total_bytes' => $totalMemory,
                'disk_used_bytes' => max(0, $totalHdd - $freeHdd),
                'disk_total_bytes' => $totalHdd,
                'uptime_seconds' => self::parseRouterOsUptime((string) ($row['uptime'] ?? '')),
                'board_name' => $row['board-name'] ?? null,
                'version' => $row['version'] ?? null,
            ];
        } catch (\Throwable $e) {
            return ['success' => false, 'error' => $e->getMessage()];
        }
    }

    /**
     * 2026-10-14, direct request after a live incident: onboarding routers
     * meant guessing port counts/wireless capability/switch-chip presence by
     * hand, with no way to confirm any of it against the real hardware --
     * which is exactly what led to a manual bridge-port remove/re-add
     * silently corrupting a live bridge-vlan table on a board that turned
     * out to have hardware switch offload, something nobody realized until
     * after the fact. Backs the router wizard's "Detect from live router"
     * action: board/RouterOS version (same fields systemResource() already
     * reads, reused here via runReadOnlyCommand() rather than a second
     * direct client()+Query() pair), the real physical Ethernet port list,
     * whether any of those ports has a hardware switch chip behind it (the
     * `switch` property RouterOS reports per interface -- non-empty means
     * VLAN filtering on that port is chip-offloaded, which is the exact
     * class of board where a bridge-port remove/re-add needs extra care),
     * and whether built-in wireless exists at all. A board can legitimately
     * have neither wireless driver installed (a pure switch/CCR model), so
     * each wireless check tolerates its own command simply not existing on
     * this RouterOS version/package rather than failing the whole
     * detection -- only `/system resource print` failing is treated as "this
     * router is unreachable."
     *
     * @return array{success: bool, board_name?: ?string, routeros_version?: ?string, port_count?: int, ports?: list<array{name: string, has_switch: bool}>, has_switch_chip?: bool, has_builtin_wireless?: bool, wireless_driver?: ?string, error?: string}
     */
    public function detectHardware(Router $router): array
    {
        if (! $this->isConfigured($router)) {
            return ['success' => false, 'error' => 'RouterOS API credentials not generated yet.'];
        }

        $resource = $this->runReadOnlyCommand($router, '/system resource print');

        if (! $resource['success']) {
            return ['success' => false, 'error' => $resource['error'] ?? 'Could not reach this router.'];
        }

        $resourceRow = $resource['rows'][0] ?? [];

        $ethernet = $this->runReadOnlyCommand($router, '/interface ethernet print');
        $ports = $ethernet['success'] ? self::mapEthernetRows($ethernet['rows']) : [];

        $hasLegacyWireless = self::readOnlyCommandHasRows($this->runReadOnlyCommand($router, '/interface wireless print'));
        $hasNewWifi = self::readOnlyCommandHasRows($this->runReadOnlyCommand($router, '/interface wifi print'));

        return [
            'success' => true,
            'board_name' => $resourceRow['board-name'] ?? null,
            'routeros_version' => $resourceRow['version'] ?? null,
            'port_count' => count($ports),
            'ports' => $ports,
            'has_switch_chip' => collect($ports)->contains('has_switch', true),
            'has_builtin_wireless' => $hasLegacyWireless || $hasNewWifi,
            'wireless_driver' => $hasNewWifi ? 'wifi' : ($hasLegacyWireless ? 'wireless' : null),
        ];
    }

    /**
     * Pure row-mapping logic pulled out of detectHardware() so it can be
     * unit tested without a live RouterOS connection.
     *
     * @param  list<array<string,mixed>>  $rows
     * @return list<array{name: string, has_switch: bool}>
     */
    public static function mapEthernetRows(array $rows): array
    {
        return collect($rows)
            ->filter(fn ($row) => is_array($row) && filled($row['name'] ?? null))
            ->map(fn (array $row): array => [
                'name' => (string) $row['name'],
                'has_switch' => filled($row['switch'] ?? null),
            ])
            ->values()
            ->all();
    }

    private static function readOnlyCommandHasRows(array $result): bool
    {
        return ($result['success'] ?? false) && filled($result['rows'] ?? []);
    }

    /**
     * Raw hardware health fields from `/system/health/print` -- voltage,
     * temperature, fan speeds, PSU state, etc. What's actually present
     * varies a lot by hardware (many small routers report nothing useful
     * here), so this returns whatever RouterOS sends back unmodified
     * rather than assuming specific fields exist.
     *
     * @return array{success: bool, fields?: array<string,mixed>, error?: string}
     */
    public function systemHealth(Router $router): array
    {
        if (! $this->isConfigured($router)) {
            return ['success' => false, 'error' => 'RouterOS API credentials not generated yet.'];
        }

        try {
            $response = $this->client($router)->query(new Query('/system/health/print'))->read();

            // Older RouterOS returns one row of key=>value pairs; newer
            // versions return one row PER sensor with name/value/type keys.
            $isPerSensorFormat = collect($response)->every(
                fn ($row) => is_array($row) && array_key_exists('name', $row) && array_key_exists('value', $row)
            );

            $fields = $isPerSensorFormat
                ? collect($response)->mapWithKeys(fn (array $row) => [$row['name'] => $row['value']])->all()
                : (array) ($response[0] ?? []);

            unset($fields['.id']);

            return ['success' => true, 'fields' => $fields];
        } catch (\Throwable $e) {
            return ['success' => false, 'error' => $e->getMessage()];
        }
    }

    /**
     * Pushes the hotspot/RADIUS side of `MikroTikProvisioningService::generateScript()`
     * live over the API, once a router already has WireGuard + API credentials
     * from the bootstrap script. Each step runs independently -- a failure on
     * one (e.g. the walled-garden entry already exists) doesn't stop the rest.
     * The final step points any existing hotspot server at the new profile --
     * see applyHotspotProfile() for why that's a best-effort step, not a
     * guarantee the router ends up with a working hotspot server.
     *
     * @return array{success: bool, steps: list<array{label: string, success: bool, error: ?string}>}
     */
    /**
     * Applies the shop's content filter to this router (2026-12-26), see
     * App\Support\ContentFilter for how it works. Idempotent: only touches
     * DNS entries and firewall rules carrying this app's own comment, adds
     * what's missing and removes what's no longer wanted. Needs RouterOS 7
     * (NXDOMAIN static entries with match-subdomain).
     *
     * @return array{success: bool, steps: list<array{label: string, success: bool, error: ?string}>}
     */
    public function syncContentFilter(Router $router): array
    {
        if (! $this->isConfigured($router)) {
            return ['success' => false, 'steps' => [['label' => 'Content filter', 'success' => false, 'error' => 'No RouterOS API credentials generated for this router yet.']]];
        }
        if ((string) (($router->provisioning_settings ?? [])['ros_version'] ?? '7') === '6') {
            return ['success' => false, 'steps' => [['label' => 'Content filter', 'success' => false, 'error' => 'Content filter needs RouterOS 7 on this router.']]];
        }

        $router->loadMissing('shop.tenant');
        $wanted = ContentFilter::effective($router->shop);
        $comment = ContentFilter::COMMENT;

        try {
            $client = $this->client($router, 8);
            $existing = $this->rowsAt($client, '/ip/dns/static/print')
                ->filter(fn (array $row): bool => ($row['comment'] ?? null) === $comment);
            $dotRules = $this->rowsAt($client, '/ip/firewall/filter/print')
                ->filter(fn (array $row): bool => ($row['comment'] ?? null) === $comment);
        } catch (\Throwable $e) {
            return ['success' => false, 'steps' => [['label' => 'Content filter', 'success' => false, 'error' => $e->getMessage()]]];
        }

        $steps = [];
        $kept = [];
        foreach ($existing as $row) {
            $name = strtolower((string) ($row['name'] ?? ''));
            if (in_array($name, $wanted['domains'], true) && ! isset($kept[$name])) {
                $kept[$name] = true;

                continue;
            }
            $steps['Unblock '.$name] = (new Query('/ip/dns/static/remove'))->equal('.id', $row['.id']);
        }

        foreach ($wanted['domains'] as $domain) {
            if (! isset($kept[$domain])) {
                $steps['Block '.$domain] = (new Query('/ip/dns/static/add'))
                    ->equal('name', $domain)
                    ->equal('type', 'NXDOMAIN')
                    ->equal('match-subdomain', 'yes')
                    ->equal('comment', $comment);
            }
        }

        $steps['Set DNS servers'] = (new Query('/ip/dns/set'))->equal('servers', $wanted['dns_servers']);

        if ($wanted['active'] && $dotRules->isEmpty()) {
            $steps['Block private DNS (DNS-over-TLS)'] = (new Query('/ip/firewall/filter/add'))
                ->equal('chain', 'forward')
                ->equal('in-interface', 'vlan-hotspot')
                ->equal('protocol', 'tcp')
                ->equal('dst-port', '853')
                ->equal('action', 'drop')
                ->equal('comment', $comment);
        } elseif (! $wanted['active']) {
            foreach ($dotRules->values() as $index => $row) {
                $steps['Remove private DNS block'.($index ? ' ('.($index + 1).')' : '')] = (new Query('/ip/firewall/filter/remove'))->equal('.id', $row['.id']);
            }
        }

        // Without this, sites already looked up stay reachable until their
        // cached answer expires.
        $steps['Clear DNS cache'] = new Query('/ip/dns/cache/flush');

        return $this->runSteps($router, $steps);
    }

    /**
     * Adds or removes the hotspot sharing-prevention mangle rule to match
     * provisioning_settings.prevent_tethering (2026-12-18, Phase 5).
     * Idempotent: lists rules carrying this app's own comment first and only
     * touches those, never an admin's unrelated mangle rules.
     *
     * @return array{success: bool, steps: list<array{label: string, success: bool, error?: string}>}
     */
    public function syncAntiTethering(Router $router): array
    {
        $wanted = (bool) (($router->provisioning_settings ?? [])['prevent_tethering'] ?? false);

        try {
            $client = $this->client($router);
            $existing = $client->query(
                (new Query('/ip/firewall/mangle/print'))->where('comment', MikroTikProvisioningService::ANTI_TETHERING_COMMENT)
            )->read();
        } catch (\Throwable $e) {
            return ['success' => false, 'steps' => [['label' => 'Hotspot sharing prevention', 'success' => false, 'error' => $e->getMessage()]]];
        }

        $existing = array_values(array_filter($existing, fn ($row) => isset($row['.id'])));

        if ($wanted && $existing === []) {
            return $this->runSteps($router, [
                'Enable hotspot sharing prevention' => (new Query('/ip/firewall/mangle/add'))
                    ->equal('chain', 'postrouting')
                    ->equal('out-interface', 'vlan-hotspot')
                    ->equal('action', 'change-ttl')
                    ->equal('new-ttl', 'set:1')
                    ->equal('passthrough', 'yes')
                    ->equal('comment', MikroTikProvisioningService::ANTI_TETHERING_COMMENT),
            ]);
        }

        if (! $wanted && $existing !== []) {
            $steps = [];
            foreach ($existing as $index => $row) {
                $steps['Disable hotspot sharing prevention'.($index > 0 ? ' ('.($index + 1).')' : '')] = (new Query('/ip/firewall/mangle/remove'))->equal('.id', $row['.id']);
            }

            return $this->runSteps($router, $steps);
        }

        return ['success' => true, 'steps' => []];
    }

    public function provisionHotspot(Router $router): array
    {
        if (! $this->isConfigured($router)) {
            return [
                'success' => false,
                'steps' => [['label' => 'RouterOS API credentials', 'success' => false, 'error' => 'No RouterOS API credentials generated for this router yet.']],
            ];
        }

        $apiRestrictionResult = $this->syncApiServiceRestriction($router);
        $managementRestrictionResult = $this->syncManagementServiceRestriction($router);
        $antiTetheringResult = $this->syncAntiTethering($router);
        $radiusResult = $this->syncRadiusClients($router, 'hotspot,ppp');
        $zeroTierResult = $this->syncZeroTierNetworkMembership($router);
        $mgmtInfraResult = $this->ensureMgmtInfrastructure($router);
        $hotspotInfraResult = $this->ensureHotspotInfrastructure($router);

        // Confirmed live 2026-09-22: this was a plain, unconditional /add -- the router's
        // very first successful provisionHotspot() run created "saas-prof" fine, but every
        // subsequent "Provision via API" click (or auto-provisioning retry) then failed this
        // one step forever after with "server profile with such name already exists", even
        // though nothing was actually wrong. Checks first and updates in place if it's
        // already there, matching the idempotent shape every other step here already has.
        $existingProfileId = $this->existingHotspotProfileId($router, 'saas-prof');

        // Confirmed live 2026-09-22, alongside the idempotency fix above: this also
        // hardcoded "flash/hotspot" regardless of where pushHotspotLoginPage() (below) was
        // actually told to push the file -- a router with a saved hotspot_login_directory
        // override had its login.html living in one directory while this profile still
        // pointed RouterOS's HTTP server at a different one, so nobody could ever log in.
        $htmlDirectory = filled($router->hotspot_login_directory) ? $router->hotspot_login_directory : self::DEFAULT_HOTSPOT_DIRECTORY;

        // Confirmed live 2026-09-22: this hardcoded login-by omitted "http-pap" entirely,
        // unlike both script generators (MikroTikProvisioningService::generateScript()/
        // generateFreshInfrastructureScript()), which correctly include it. http-pap is the
        // method that accepts a plain, directly-submitted username/password -- exactly what
        // hotspot.access-granted.blade.php's login form sends -- while http-chap requires a
        // router-issued challenge/response handshake the form never performs. With http-pap
        // missing, RouterOS never recognized the login submission as valid at all and just
        // re-served the static login.html page, before ever reaching a RADIUS check -- this
        // was the actual root cause of a redirect loop that survived several other genuine
        // fixes (DNS name, link-login-only capture, GET vs POST) because none of them
        // addressed this. Every router provisioned live via "Provision via API" since this
        // profile-management code was written has been missing http-pap.
        $loginBy = 'http-pap,http-chap,cookie,mac-cookie';

        $profileQuery = $existingProfileId !== null
            ? (new Query('/ip/hotspot/profile/set'))
                ->equal('numbers', $existingProfileId)
                ->equal('use-radius', 'yes')
                ->equal('login-by', $loginBy)
                ->equal('html-directory', $htmlDirectory)
                ->equal('dns-name', (string) config('services.mikrotik.hotspot_dns_name'))
                ->equal('radius-accounting', 'yes')
            : (new Query('/ip/hotspot/profile/add'))
                ->equal('name', 'saas-prof')
                ->equal('use-radius', 'yes')
                ->equal('login-by', $loginBy)
                ->equal('html-directory', $htmlDirectory)
                ->equal('dns-name', (string) config('services.mikrotik.hotspot_dns_name'))
                ->equal('radius-accounting', 'yes');

        $steps = [
            'Add hotspot profile' => $profileQuery,
        ];

        $result = $this->runSteps($router, $steps);
        $result['steps'] = array_merge($apiRestrictionResult['steps'], $managementRestrictionResult['steps'], $antiTetheringResult['steps'], $radiusResult['steps'], $zeroTierResult['steps'], $mgmtInfraResult['steps'], $hotspotInfraResult['steps'], $result['steps']);
        $result['success'] = $apiRestrictionResult['success'] && $managementRestrictionResult['success'] && $radiusResult['success'] && $zeroTierResult['success'] && $mgmtInfraResult['success'] && $hotspotInfraResult['success'] && $result['success'];

        $walledGardenResult = $this->syncWalledGarden($router);
        // $router->hotspot_login_directory is null for a router freshly onboarded through
        // this app, which is exactly when pushHotspotLoginPage()'s own default
        // (DEFAULT_HOTSPOT_DIRECTORY) is correct -- passing it through here just means a
        // router whose admin saved a different directory (via the "Hotspot Login Page"
        // section on the Live tab) keeps getting THAT directory on every future
        // "Provision via API"/auto-provisioning push too, instead of this method silently
        // reverting to the wrong default every time.
        // Server and profile first (2026-12-25): pushHotspotLoginPage() finds
        // the hotspot server through the profile's html-directory to restore
        // RouterOS's full page set, so both must exist before it runs.
        $hotspotServerStep = $this->applyHotspotServer($router);
        $profileStep = $this->applyHotspotProfile($router);
        $loginPageResult = $this->pushHotspotLoginPage($router, $router->hotspot_login_directory);

        $result['steps'] = array_merge($result['steps'], $walledGardenResult['steps'], $loginPageResult['steps']);
        $result['steps'][] = $hotspotServerStep;
        $result['steps'][] = $profileStep;
        $result['success'] = $result['success'] && $walledGardenResult['success'] && $loginPageResult['success'] && $hotspotServerStep['success'] && $profileStep['success'];

        return $result;
    }

    /**
     * Confirmed live 2026-09-23: the POS VLAN's WPA2/WPA3 SSID had a shared
     * password but no per-device enforcement at all -- any device that knew
     * the password got a DHCP lease and full internet access on the POS
     * VLAN, completely independent of whether it was registered (or paid)
     * as a PosDevice. RadiusProvisioningService::provisionPosDevice() has
     * always written a correct RADIUS MAC-auth record (radcheck username =
     * MAC, password = MAC) on register/renew, but nothing on the router
     * side ever queried it -- MikroTikProvisioningService's own POS hotspot
     * binding existed only as commented-out lines in the script generator,
     * and this live-API path had no equivalent step at all. This closes
     * that gap the same way provisionHotspot() closes it for the customer
     * hotspot: an idempotent add-or-set of a `login-by=mac use-radius=yes`
     * hotspot profile, then a hotspot server object bound to it. Unlike the
     * customer hotspot (whose interface/pool are router-specific and can
     * come from a manual `/ip hotspot setup`), the POS VLAN's `vlan-pos`/
     * `pool-pos` names are always exactly what this app's own script
     * generator creates, so this is safe to also CREATE the hotspot server
     * object itself, not just re-point an existing one -- see
     * applyPosHotspotServer() below.
     *
     * A sibling of provisionHotspot()/provisionPppoe(), not nested inside
     * either -- called from its own "POS Script" tab button
     * (RouterController::provisionPos()) and from
     * RouterAutoProvisioningService (conditionally on enable_pos, mirroring
     * how that service already calls provisionPppoe() conditionally on
     * enable_pppoe), rather than always tagging along inside
     * provisionHotspot(). Deliberately never adds its own `/radius` client
     * entry -- POS uses the "hotspot" RADIUS service, which provisionHotspot()
     * (via syncRadiusClients()) already establishes, and a second `/radius add`
     * for the same service would just be a genuine duplicate RouterOS never
     * dedupes on its own. This does mean a router that's never had
     * provisionHotspot() succeed at least once will fail RADIUS auth for POS
     * MAC-auth too, even if this method's own steps report success.
     *
     * A no-op (not a failure) for a router with POS disabled, or missing
     * `vlan-pos`/`pool-pos` (a router that has never had the fresh
     * infrastructure script applied since POS was added) -- RouterOS will
     * reject the hotspot-server add in that case, which applyPosHotspotServer()
     * surfaces as a normal failed step rather than something this method
     * needs to detect in advance.
     *
     * @return array{success: bool, steps: list<array{label: string, success: bool, error: ?string}>}
     */
    public function provisionPos(Router $router): array
    {
        if (! $this->isConfigured($router)) {
            return [
                'success' => false,
                'steps' => [['label' => 'POS MAC-auth hotspot', 'success' => false, 'error' => 'No RouterOS API credentials generated for this router yet.']],
            ];
        }

        if (! (bool) (((array) $router->provisioning_settings)['enable_pos'] ?? true)) {
            return ['success' => true, 'steps' => []];
        }

        $infraResult = $this->ensurePosInfrastructure($router);

        $existingProfileId = $this->existingHotspotProfileId($router, 'mms-pos-profile');

        // mac-auth-password is set explicitly rather than left blank --
        // confirmed live 2026-09-23 via freeradius -X that RouterOS's own
        // "defaults to the client's MAC" blank behavior doesn't actually
        // send a CHAP-hashable password matching the MAC in radcheck,
        // rejecting every MAC-auth attempt ("password is incorrect") even
        // though the username/group lookup succeeded. Matches the fixed
        // value RadiusProvisioningService::provisionPosDevice() now stores
        // as every POS device's Cleartext-Password.
        $profileQuery = $existingProfileId !== null
            ? (new Query('/ip/hotspot/profile/set'))
                ->equal('numbers', $existingProfileId)
                ->equal('use-radius', 'yes')
                ->equal('login-by', 'mac')
                ->equal('mac-auth-password', RadiusProvisioningService::POS_MAC_AUTH_PASSWORD)
                ->equal('html-directory', self::DEFAULT_POS_DIRECTORY)
                ->equal('radius-accounting', 'yes')
            : (new Query('/ip/hotspot/profile/add'))
                ->equal('name', 'mms-pos-profile')
                ->equal('use-radius', 'yes')
                ->equal('login-by', 'mac')
                ->equal('mac-auth-password', RadiusProvisioningService::POS_MAC_AUTH_PASSWORD)
                ->equal('html-directory', self::DEFAULT_POS_DIRECTORY)
                ->equal('radius-accounting', 'yes');

        $result = $this->runSteps($router, ['Add POS MAC-auth hotspot profile' => $profileQuery]);
        $result['steps'] = array_merge($infraResult['steps'], $result['steps']);
        $result['success'] = $infraResult['success'] && $result['success'];

        $serverStep = $this->applyPosHotspotServer($router);
        $result['steps'][] = $serverStep;
        $result['success'] = $result['success'] && $serverStep['success'];

        $loginPageResult = $this->pushNetworkLoginPage($router, 'pos');
        $result['steps'] = array_merge($result['steps'], $loginPageResult['steps']);
        $result['success'] = $result['success'] && $loginPageResult['success'];

        return $result;
    }

    /**
     * Confirmed live 2026-09-23 from a router (bebeji-router01) where
     * enable_pos was flipped on *after* Fresh Infrastructure Script had
     * already been applied once: since that script is explicitly not safe
     * to re-run, the router had no vlan-pos interface, pool-pos, or POS DHCP
     * server at all, and applyPosHotspotServer()'s `/ip/hotspot/add
     * interface=vlan-pos` step failed outright with RouterOS's "input does
     * not match any value of interface" -- previously only recoverable by
     * hand-deriving and pasting the missing pieces individually on the
     * router console. Closes that gap live over the API: an idempotent
     * list-then-create of the VLAN interface, its IP address, the address
     * pool, and the DHCP server/network -- the same objects
     * generatePosScript() now also creates for the paste-by-hand path (see
     * that method's own docblock). Reads the exact same defaulted settings
     * generatePosScript() uses via MikroTikProvisioningService::
     * provisioningSettings() (made public for exactly this) rather than a
     * second, narrower copy that could drift from it.
     *
     * Deliberately scoped to just these four simple, uniquely-named objects
     * -- each is a single "does an object with this name/interface already
     * exist" check, safe to run on every provisionPos() call (including the
     * unconditional one every 5-minute auto-provisioning cycle makes).
     * Bridge-vlan table entries, the virtual POS Wi-Fi SSID, and extra
     * untagged access ports are deliberately NOT auto-created here -- unlike
     * these four, they can't be reduced to a single "does this exist"
     * check without a much larger bridge-vlan reconciliation system (a
     * bridge-vlan row can already exist covering other VLANs and just need
     * POS's ID added to it, the same complexity generateFreshInfrastructureScript()'s
     * own bridge-vlan-line logic has to handle for the paste-by-hand case).
     * A router missing those still needs the Fresh Infrastructure Script
     * (or generatePosScript()'s now-more-complete output) pasted by hand for
     * that part.
     *
     * @return array{success: bool, steps: list<array{label: string, success: bool, error: ?string}>}
     */
    private function ensurePosInfrastructure(Router $router): array
    {
        $settings = $this->provisioning->provisioningSettings($router, (string) (((array) $router->provisioning_settings)['profile'] ?? 'starlink_plaza'));

        $posVlan = (string) $settings['pos_vlan'];
        $posGateway = (string) $settings['pos_gateway'];
        $posNetwork = (string) $settings['pos_network'];
        $posPool = (string) $settings['pos_pool'];
        $posGatewayIp = str($posGateway)->before('/')->toString();

        try {
            $client = $this->client($router, 8);
        } catch (\Throwable $e) {
            return [
                'success' => false,
                'steps' => [['label' => 'Check POS VLAN infrastructure', 'success' => false, 'error' => $e->getMessage()]],
            ];
        }

        $steps = [];

        $vlanExists = collect($client->query(new Query('/interface/vlan/print'))->read())
            ->contains(fn ($row) => is_array($row) && ($row['name'] ?? null) === 'vlan-pos');

        if (! $vlanExists) {
            $steps['Create POS VLAN interface'] = (new Query('/interface/vlan/add'))
                ->equal('interface', 'bridge-lan')
                ->equal('name', 'vlan-pos')
                ->equal('vlan-id', $posVlan);
        }

        $addressExists = collect($client->query(new Query('/ip/address/print'))->read())
            ->contains(fn ($row) => is_array($row) && ($row['interface'] ?? null) === 'vlan-pos');

        if (! $addressExists) {
            $steps['Create POS VLAN IP address'] = (new Query('/ip/address/add'))
                ->equal('address', $posGateway)
                ->equal('interface', 'vlan-pos');
        }

        $poolExists = collect($client->query(new Query('/ip/pool/print'))->read())
            ->contains(fn ($row) => is_array($row) && ($row['name'] ?? null) === 'pool-pos');

        if (! $poolExists) {
            $steps['Create POS address pool'] = (new Query('/ip/pool/add'))
                ->equal('name', 'pool-pos')
                ->equal('ranges', $posPool);
        }

        $dhcpServerExists = collect($client->query(new Query('/ip/dhcp-server/print'))->read())
            ->contains(fn ($row) => is_array($row) && ($row['name'] ?? null) === 'dhcp-pos');

        if (! $dhcpServerExists) {
            $steps['Create POS DHCP server'] = (new Query('/ip/dhcp-server/add'))
                ->equal('name', 'dhcp-pos')
                ->equal('interface', 'vlan-pos')
                ->equal('address-pool', 'pool-pos')
                ->equal('lease-time', '12h')
                ->equal('disabled', 'no');
        }

        $dhcpNetworkExists = collect($client->query(new Query('/ip/dhcp-server/network/print'))->read())
            ->contains(fn ($row) => is_array($row) && ($row['address'] ?? null) === $posNetwork);

        if (! $dhcpNetworkExists) {
            $steps['Create POS DHCP network'] = (new Query('/ip/dhcp-server/network/add'))
                ->equal('address', $posNetwork)
                ->equal('gateway', $posGatewayIp)
                ->equal('dns-server', $posGatewayIp);
        }

        if ($steps === []) {
            return ['success' => true, 'steps' => []];
        }

        return $this->runSteps($router, $steps);
    }

    /**
     * The "pure LAN" port (2026-11-06, direct request): a plain routed
     * network other routers/devices plug directly into, no RADIUS/MAC-auth/
     * login page at all -- trusted because it's a physical cable into a
     * dedicated port/VLAN, unlike POS/Staff's registered-device model. Only
     * ensureLanInfrastructure() (VLAN/address/pool/DHCP, mirroring
     * ensurePosInfrastructure() exactly) plus the PCQ bandwidth-cap sync are
     * needed here -- there's no hotspot profile/server step the way POS/
     * Staff need, since there's nothing to authenticate.
     */
    public function provisionLan(Router $router): array
    {
        if (! $this->isConfigured($router)) {
            return [
                'success' => false,
                'steps' => [['label' => 'Pure LAN port', 'success' => false, 'error' => 'No RouterOS API credentials generated for this router yet.']],
            ];
        }

        if (! (bool) (((array) $router->provisioning_settings)['enable_lan'] ?? false)) {
            return ['success' => true, 'steps' => []];
        }

        $infraResult = $this->ensureLanInfrastructure($router);
        $queueResult = $this->syncLanBandwidthQueue($router);

        return [
            'success' => $infraResult['success'] && $queueResult['success'],
            'steps' => array_merge($infraResult['steps'], $queueResult['steps']),
        ];
    }

    /**
     * Mirrors ensurePosInfrastructure() exactly (VLAN interface, its IP
     * address, the address pool, the DHCP server/network) -- the same four
     * "does an object with this name/interface already exist" checks, safe
     * to run on every provisionLan() call including the unconditional one
     * every 5-minute auto-provisioning cycle makes. No hotspot profile/
     * server step, since there's nothing to authenticate on this network.
     *
     * @return array{success: bool, steps: list<array{label: string, success: bool, error: ?string}>}
     */
    private function ensureLanInfrastructure(Router $router): array
    {
        $settings = $this->provisioning->provisioningSettings($router, (string) (((array) $router->provisioning_settings)['profile'] ?? 'starlink_plaza'));

        $lanVlan = (string) $settings['lan_vlan'];
        $lanGateway = (string) $settings['lan_gateway'];
        $lanNetwork = (string) $settings['lan_network'];
        $lanPool = (string) $settings['lan_pool'];
        $lanGatewayIp = str($lanGateway)->before('/')->toString();

        try {
            $client = $this->client($router, 8);
        } catch (\Throwable $e) {
            return [
                'success' => false,
                'steps' => [['label' => 'Check LAN VLAN infrastructure', 'success' => false, 'error' => $e->getMessage()]],
            ];
        }

        $steps = [];

        $vlanExists = collect($client->query(new Query('/interface/vlan/print'))->read())
            ->contains(fn ($row) => is_array($row) && ($row['name'] ?? null) === 'vlan-lan');

        if (! $vlanExists) {
            $steps['Create LAN VLAN interface'] = (new Query('/interface/vlan/add'))
                ->equal('interface', 'bridge-lan')
                ->equal('name', 'vlan-lan')
                ->equal('vlan-id', $lanVlan);
        }

        $addressExists = collect($client->query(new Query('/ip/address/print'))->read())
            ->contains(fn ($row) => is_array($row) && ($row['interface'] ?? null) === 'vlan-lan');

        if (! $addressExists) {
            $steps['Create LAN VLAN IP address'] = (new Query('/ip/address/add'))
                ->equal('address', $lanGateway)
                ->equal('interface', 'vlan-lan');
        }

        $poolExists = collect($client->query(new Query('/ip/pool/print'))->read())
            ->contains(fn ($row) => is_array($row) && ($row['name'] ?? null) === 'pool-lan');

        if (! $poolExists) {
            $steps['Create LAN address pool'] = (new Query('/ip/pool/add'))
                ->equal('name', 'pool-lan')
                ->equal('ranges', $lanPool);
        }

        $dhcpServerExists = collect($client->query(new Query('/ip/dhcp-server/print'))->read())
            ->contains(fn ($row) => is_array($row) && ($row['name'] ?? null) === 'dhcp-lan');

        if (! $dhcpServerExists) {
            $steps['Create LAN DHCP server'] = (new Query('/ip/dhcp-server/add'))
                ->equal('name', 'dhcp-lan')
                ->equal('interface', 'vlan-lan')
                ->equal('address-pool', 'pool-lan')
                ->equal('lease-time', '12h')
                ->equal('disabled', 'no');
        }

        $dhcpNetworkExists = collect($client->query(new Query('/ip/dhcp-server/network/print'))->read())
            ->contains(fn ($row) => is_array($row) && ($row['address'] ?? null) === $lanNetwork);

        if (! $dhcpNetworkExists) {
            $steps['Create LAN DHCP network'] = (new Query('/ip/dhcp-server/network/add'))
                ->equal('address', $lanNetwork)
                ->equal('gateway', $lanGatewayIp)
                ->equal('dns-server', $lanGatewayIp);
        }

        if ($steps === []) {
            return ['success' => true, 'steps' => []];
        }

        return $this->runSteps($router, $steps);
    }

    /**
     * Idempotent add-or-set of the two PCQ queue types plus the simple queue
     * that targets the whole LAN subnet with them -- the same MikroTik-
     * documented "cap each user on a shared network independently" pattern
     * generateLanScript() emits for the paste-by-hand path. Re-running this
     * (every auto-provisioning cycle, or a manual re-click after the admin
     * changes lan_download_limit/lan_upload_limit) updates an existing
     * queue's pcq-rate in place rather than leaving it stale, and repoints
     * the simple queue's target if lan_network itself ever changes.
     */
    private function syncLanBandwidthQueue(Router $router): array
    {
        $settings = $this->provisioning->provisioningSettings($router, (string) (((array) $router->provisioning_settings)['profile'] ?? 'starlink_plaza'));

        $downloadLimit = (string) $settings['lan_download_limit'];
        $uploadLimit = (string) $settings['lan_upload_limit'];
        $lanNetwork = (string) $settings['lan_network'];

        try {
            $client = $this->client($router, 8);
        } catch (\Throwable $e) {
            return [
                'success' => false,
                'steps' => [['label' => 'Sync LAN per-device bandwidth cap', 'success' => false, 'error' => $e->getMessage()]],
            ];
        }

        $steps = [];
        $queueTypes = collect($client->query(new Query('/queue/type/print'))->read())->filter(fn ($row) => is_array($row));

        foreach ([
            'lan-pcq-download' => ['rate' => $downloadLimit, 'classifier' => 'dst-address'],
            'lan-pcq-upload' => ['rate' => $uploadLimit, 'classifier' => 'src-address'],
        ] as $name => $config) {
            $existing = $queueTypes->first(fn ($row) => ($row['name'] ?? null) === $name);

            if ($existing === null) {
                $steps["Create {$name} queue type"] = (new Query('/queue/type/add'))
                    ->equal('name', $name)
                    ->equal('kind', 'pcq')
                    ->equal('pcq-rate', $config['rate'])
                    ->equal('pcq-classifier', $config['classifier']);
            } elseif (($existing['pcq-rate'] ?? null) !== $config['rate']) {
                $steps["Update {$name} queue type rate"] = (new Query('/queue/type/set'))
                    ->equal('numbers', $existing['.id'])
                    ->equal('pcq-rate', $config['rate']);
            }
        }

        $simpleQueue = collect($client->query(new Query('/queue/simple/print'))->read())
            ->first(fn ($row) => is_array($row) && ($row['name'] ?? null) === 'mms-lan-throttle');

        if ($simpleQueue === null) {
            $steps['Create LAN per-device bandwidth queue'] = (new Query('/queue/simple/add'))
                ->equal('name', 'mms-lan-throttle')
                ->equal('target', $lanNetwork)
                ->equal('queue', 'lan-pcq-upload/lan-pcq-download');
        } elseif (($simpleQueue['target'] ?? null) !== $lanNetwork) {
            $steps['Repoint LAN per-device bandwidth queue'] = (new Query('/queue/simple/set'))
                ->equal('numbers', $simpleQueue['.id'])
                ->equal('target', $lanNetwork);
        }

        if ($steps === []) {
            return ['success' => true, 'steps' => []];
        }

        return $this->runSteps($router, $steps);
    }

    /**
     * Mirrors ensurePosInfrastructure()/ensureStaffInfrastructure() exactly
     * for the Management and customer Hotspot VLANs -- added 2026-10-16
     * after a live report of a freshly re-provisioned router having no
     * dhcp-mgmt/dhcp-hotspot (or pool-mgmt/pool-hotspot) at all, despite
     * "Push Fresh Infrastructure Script" reporting a clean, fully-successful
     * run. The live-API trap check on /system/script/run can only ever see
     * whether the RUN COMMAND ITSELF came back clean -- a plain RouterOS
     * script does not abort on an individual command's own failure (unlike
     * this app's own guardedAdd()-wrapped lines, which just skip when
     * something already exists; an unguarded line that fails for some other
     * reason just gets logged and the script carries on to the next line),
     * so a mid-script failure on these two networks' specific lines can be
     * completely invisible to the admin even though later sections (Staff/
     * POS/PPPoE, which come after them in the generated script) go on to
     * succeed -- confirmed live: dhcp-staff/dhcp-pos/pool-staff/pool-pos all
     * existed on the affected router, dhcp-mgmt/dhcp-hotspot/pool-mgmt/
     * pool-hotspot did not, and /log print had already rotated past
     * whatever RouterOS logged internally at the time.
     *
     * Unlike POS/Staff, Management and the customer Hotspot are both core,
     * always-needed networks with no enable_* toggle of their own -- so
     * both of these now run unconditionally from provisionHotspot() itself
     * (the one live-API action already invoked on every auto-provisioning
     * cycle and every manual "Provision via API" click), the same way
     * ensurePosInfrastructure()/ensureStaffInfrastructure() are unconditional
     * from their own provision*() callers. This makes "Provision via API"
     * on the Hotspot Script tab self-healing for exactly this failure mode
     * going forward, the same safety net POS/Staff/PPPoE already had that
     * Management/Hotspot never did.
     */
    private function ensureMgmtInfrastructure(Router $router): array
    {
        $settings = $this->provisioning->provisioningSettings($router, (string) (((array) $router->provisioning_settings)['profile'] ?? 'starlink_plaza'));

        $mgmtVlan = (string) $settings['mgmt_vlan'];
        $mgmtGateway = (string) $settings['mgmt_gateway'];
        $mgmtNetwork = (string) $settings['mgmt_network'];
        $mgmtPool = (string) $settings['mgmt_pool'];
        $mgmtGatewayIp = str($mgmtGateway)->before('/')->toString();

        try {
            $client = $this->client($router, 8);
        } catch (\Throwable $e) {
            return [
                'success' => false,
                'steps' => [['label' => 'Check Management VLAN infrastructure', 'success' => false, 'error' => $e->getMessage()]],
            ];
        }

        $steps = [];

        $vlanExists = collect($client->query(new Query('/interface/vlan/print'))->read())
            ->contains(fn ($row) => is_array($row) && ($row['name'] ?? null) === 'vlan-mgmt');

        if (! $vlanExists) {
            $steps['Create Management VLAN interface'] = (new Query('/interface/vlan/add'))
                ->equal('interface', 'bridge-lan')
                ->equal('name', 'vlan-mgmt')
                ->equal('vlan-id', $mgmtVlan);
        }

        $addressExists = collect($client->query(new Query('/ip/address/print'))->read())
            ->contains(fn ($row) => is_array($row) && ($row['interface'] ?? null) === 'vlan-mgmt');

        if (! $addressExists) {
            $steps['Create Management VLAN IP address'] = (new Query('/ip/address/add'))
                ->equal('address', $mgmtGateway)
                ->equal('interface', 'vlan-mgmt');
        }

        $poolExists = collect($client->query(new Query('/ip/pool/print'))->read())
            ->contains(fn ($row) => is_array($row) && ($row['name'] ?? null) === 'pool-mgmt');

        if (! $poolExists) {
            $steps['Create Management address pool'] = (new Query('/ip/pool/add'))
                ->equal('name', 'pool-mgmt')
                ->equal('ranges', $mgmtPool);
        }

        $dhcpServerExists = collect($client->query(new Query('/ip/dhcp-server/print'))->read())
            ->contains(fn ($row) => is_array($row) && ($row['name'] ?? null) === 'dhcp-mgmt');

        if (! $dhcpServerExists) {
            $steps['Create Management DHCP server'] = (new Query('/ip/dhcp-server/add'))
                ->equal('name', 'dhcp-mgmt')
                ->equal('interface', 'vlan-mgmt')
                ->equal('address-pool', 'pool-mgmt')
                ->equal('lease-time', '8h')
                ->equal('disabled', 'no');
        }

        $dhcpNetworkExists = collect($client->query(new Query('/ip/dhcp-server/network/print'))->read())
            ->contains(fn ($row) => is_array($row) && ($row['address'] ?? null) === $mgmtNetwork);

        if (! $dhcpNetworkExists) {
            $steps['Create Management DHCP network'] = (new Query('/ip/dhcp-server/network/add'))
                ->equal('address', $mgmtNetwork)
                ->equal('gateway', $mgmtGatewayIp)
                ->equal('dns-server', $mgmtGatewayIp);
        }

        if ($steps === []) {
            return ['success' => true, 'steps' => []];
        }

        return $this->runSteps($router, $steps);
    }

    /**
     * See ensureMgmtInfrastructure()'s own docblock -- this is its sibling
     * for the customer-facing Hotspot VLAN. Deliberately does not create
     * the `/ip hotspot` server object itself (mms-hotspot) -- that stays
     * applyHotspotProfile()'s own job, unchanged, since (per that method's
     * existing docblock) the customer hotspot's interface/pool could
     * legitimately come from a manual `/ip hotspot setup` instead of this
     * app's own fixed vlan-hotspot/pool-hotspot names, unlike POS/Staff's
     * MAC-auth hotspot servers, which this app always creates itself.
     */
    private function ensureHotspotInfrastructure(Router $router): array
    {
        $settings = $this->provisioning->provisioningSettings($router, (string) (((array) $router->provisioning_settings)['profile'] ?? 'starlink_plaza'));

        $hotspotVlan = (string) $settings['hotspot_vlan'];
        $hotspotGateway = (string) $settings['hotspot_gateway'];
        $hotspotNetwork = (string) $settings['hotspot_network'];
        $hotspotPool = (string) $settings['hotspot_pool'];
        $hotspotGatewayIp = str($hotspotGateway)->before('/')->toString();

        try {
            $client = $this->client($router, 8);
        } catch (\Throwable $e) {
            return [
                'success' => false,
                'steps' => [['label' => 'Check Hotspot VLAN infrastructure', 'success' => false, 'error' => $e->getMessage()]],
            ];
        }

        $steps = [];

        $vlanExists = collect($client->query(new Query('/interface/vlan/print'))->read())
            ->contains(fn ($row) => is_array($row) && ($row['name'] ?? null) === 'vlan-hotspot');

        if (! $vlanExists) {
            $steps['Create Hotspot VLAN interface'] = (new Query('/interface/vlan/add'))
                ->equal('interface', 'bridge-lan')
                ->equal('name', 'vlan-hotspot')
                ->equal('vlan-id', $hotspotVlan);
        }

        $addressExists = collect($client->query(new Query('/ip/address/print'))->read())
            ->contains(fn ($row) => is_array($row) && ($row['interface'] ?? null) === 'vlan-hotspot');

        if (! $addressExists) {
            $steps['Create Hotspot VLAN IP address'] = (new Query('/ip/address/add'))
                ->equal('address', $hotspotGateway)
                ->equal('interface', 'vlan-hotspot');
        }

        $poolExists = collect($client->query(new Query('/ip/pool/print'))->read())
            ->contains(fn ($row) => is_array($row) && ($row['name'] ?? null) === 'pool-hotspot');

        if (! $poolExists) {
            $steps['Create Hotspot address pool'] = (new Query('/ip/pool/add'))
                ->equal('name', 'pool-hotspot')
                ->equal('ranges', $hotspotPool);
        }

        $dhcpServerExists = collect($client->query(new Query('/ip/dhcp-server/print'))->read())
            ->contains(fn ($row) => is_array($row) && ($row['name'] ?? null) === 'dhcp-hotspot');

        if (! $dhcpServerExists) {
            $steps['Create Hotspot DHCP server'] = (new Query('/ip/dhcp-server/add'))
                ->equal('name', 'dhcp-hotspot')
                ->equal('interface', 'vlan-hotspot')
                ->equal('address-pool', 'pool-hotspot')
                ->equal('lease-time', '30m')
                ->equal('disabled', 'no');
        }

        $dhcpNetworkExists = collect($client->query(new Query('/ip/dhcp-server/network/print'))->read())
            ->contains(fn ($row) => is_array($row) && ($row['address'] ?? null) === $hotspotNetwork);

        if (! $dhcpNetworkExists) {
            $steps['Create Hotspot DHCP network'] = (new Query('/ip/dhcp-server/network/add'))
                ->equal('address', $hotspotNetwork)
                ->equal('gateway', $hotspotGatewayIp)
                ->equal('dns-server', $hotspotGatewayIp);
        }

        if ($steps === []) {
            return ['success' => true, 'steps' => []];
        }

        return $this->runSteps($router, $steps);
    }

    /**
     * Points the POS hotspot server (interface=vlan-pos) at mms-pos-profile,
     * creating it first if it doesn't exist yet -- unlike applyHotspotProfile()
     * for the customer hotspot, this is safe to create because vlan-pos/
     * pool-pos are fixed names this app's own script generator always uses,
     * never a router-specific choice from a manual `/ip hotspot setup`.
     *
     * @return array{label: string, success: bool, error: ?string}
     */
    /**
     * Confirmed live 2026-12-08, twice, on two separate fresh routers:
     * applyHotspotProfile() (below) only ever REASSIGNS an existing
     * hotspot server's profile -- it deliberately never creates one,
     * since a customer-facing hotspot server's interface/pool could
     * legitimately come from a manual `/ip hotspot setup` wizard run
     * instead of this app's own scripts. On a brand-new router whose
     * Fresh Infrastructure Script run aborted before reaching its own
     * "mms-hotspot" creation line (a real, confirmed failure mode --
     * see CLAUDE.md), that assumption meant provisionHotspot() reported
     * a clean "0 errors" result while the customer-facing hotspot
     * server simply never existed at all, and devices joining the open
     * SSID got a normal DHCP lease with nothing ever intercepting their
     * traffic. Mirrors applyPosHotspotServer()'s exact create-or-update
     * shape -- this app always owns "mms-hotspot" as a fixed name
     * (both the script generators and the live API agree on it), so
     * creating it here is safe the same way owning mms-pos/mms-staff
     * already is; applyHotspotProfile()'s own reassign-loop then points
     * it (and anything else already present) at the live "saas-prof"
     * profile right after this runs.
     */
    private function applyHotspotServer(Router $router): array
    {
        $label = 'Create customer-facing hotspot server';

        try {
            $client = $this->client($router, 8);
            $existing = collect($client->query(new Query('/ip/hotspot/print'))->read())
                ->first(fn ($row) => is_array($row) && ($row['interface'] ?? null) === 'vlan-hotspot');

            if ($existing !== null) {
                return ['label' => $label, 'success' => true, 'error' => null];
            }

            $raw = $client->query(
                (new Query('/ip/hotspot/add'))
                    ->equal('name', 'mms-hotspot')
                    ->equal('interface', 'vlan-hotspot')
                    ->equal('address-pool', 'pool-hotspot')
                    ->equal('profile', 'saas-prof')
                    ->equal('disabled', 'no')
            )->read(false);

            if ($trapMessage = self::extractTrapMessage($raw)) {
                throw new \RuntimeException($trapMessage);
            }

            return ['label' => $label, 'success' => true, 'error' => null];
        } catch (\Throwable $e) {
            return ['label' => $label, 'success' => false, 'error' => $e->getMessage()];
        }
    }

    private function applyPosHotspotServer(Router $router): array
    {
        $label = 'Point POS hotspot server at "mms-pos-profile"';

        try {
            $client = $this->client($router, 8);
            $existing = collect($client->query(new Query('/ip/hotspot/print'))->read())
                ->first(fn ($row) => is_array($row) && ($row['interface'] ?? null) === 'vlan-pos');

            $query = $existing !== null
                ? (new Query('/ip/hotspot/set'))
                    ->equal('numbers', $existing['.id'])
                    ->equal('profile', 'mms-pos-profile')
                : (new Query('/ip/hotspot/add'))
                    ->equal('name', 'mms-pos')
                    ->equal('interface', 'vlan-pos')
                    ->equal('address-pool', 'pool-pos')
                    ->equal('profile', 'mms-pos-profile')
                    ->equal('disabled', 'no');

            $raw = $client->query($query)->read(false);

            if ($trapMessage = self::extractTrapMessage($raw)) {
                throw new \RuntimeException($trapMessage);
            }

            return ['label' => $label, 'success' => true, 'error' => null];
        } catch (\Throwable $e) {
            return ['label' => $label, 'success' => false, 'error' => $e->getMessage()];
        }
    }

    /**
     * The live-API counterpart to MikroTikProvisioningService::
     * generateStaffScript(). Confirmed live 2026-09-23 this used to no-op
     * entirely without enable_builtin_wifi, even though a router with an
     * extra Staff access port configured (for a wired device or external AP
     * bridged into vlan-staff) has real, working infrastructure this method
     * could and should be maintaining -- the same gap the script generator
     * had, fixed the same way: the VLAN/pool/DHCP existence checks
     * (ensureStaffInfrastructure()) and the MAC-auth hotspot profile/server
     * (applyMacAuthHotspotServer(), mirroring provisionPos()'s own
     * applyPosHotspotServer() exactly) now always run whenever enable_staff
     * is on, regardless of wireless -- this is what actually makes Staff
     * enforcement work with or without built-in Wi-Fi, the same way POS
     * already does. Management gets the same MAC-auth hotspot
     * unconditionally too, since its VLAN is core/always assumed present.
     *
     * Creating the virtual Wi-Fi SSID itself (security + configuration +
     * interface + bridge port) is still NOT attempted live, matching POS's
     * own precedent of deferring that harder, bridge-vlan-table-adjacent
     * work to the paste-by-hand script -- and the wifi access-list sync
     * step is still skipped entirely without enable_builtin_wifi, since
     * that mechanism is genuinely wireless-radio-only.
     *
     * @return array{success: bool, steps: list<array{label: string, success: bool, error: ?string}>}
     */
    public function provisionStaffWifi(Router $router): array
    {
        if (! $this->isConfigured($router)) {
            return [
                'success' => false,
                'steps' => [['label' => 'Staff/Management Wi-Fi trusted-device enforcement', 'success' => false, 'error' => 'No RouterOS API credentials generated for this router yet.']],
            ];
        }

        $settings = (array) $router->provisioning_settings;
        $enableBuiltinWifi = (bool) ($settings['enable_builtin_wifi'] ?? false);
        $enableStaff = (bool) ($settings['enable_staff'] ?? true);
        $enableMgmtWifi = (bool) ($settings['enable_mgmt_wifi'] ?? false);
        $enableMgmtMacAuth = (bool) ($settings['enable_mgmt_mac_auth'] ?? false);

        $result = ['success' => true, 'steps' => []];

        if ($enableStaff) {
            $infraResult = $this->ensureStaffInfrastructure($router);
            $result['steps'] = array_merge($result['steps'], $infraResult['steps']);
            $result['success'] = $result['success'] && $infraResult['success'];

            $hotspotStep = $this->applyMacAuthHotspotServer(
                $router,
                'Apply Staff MAC-auth hotspot',
                'mms-staff-profile',
                'mms-staff',
                'vlan-staff',
                'pool-staff',
                self::DEFAULT_STAFF_DIRECTORY,
            );
            $result['steps'][] = $hotspotStep;
            $result['success'] = $result['success'] && $hotspotStep['success'];

            $loginPageResult = $this->pushNetworkLoginPage($router, 'staff');
            $result['steps'] = array_merge($result['steps'], $loginPageResult['steps']);
            $result['success'] = $result['success'] && $loginPageResult['success'];

            if ($enableBuiltinWifi) {
                $step = $this->syncWifiAccessList($router, 'wifi-staff', 'MMS Staff', TrustedWifiDevice::NETWORK_STAFF);
                $result['steps'][] = $step;
                $result['success'] = $result['success'] && $step['success'];
            }
        }

        // Confirmed live 2026-09-24: this used to be unconditional (Management's
        // VLAN/pool are core infrastructure, assumed already present -- see
        // ensureStaffInfrastructure()'s own docblock -- so the reasoning was
        // "attempt the hotspot unconditionally, the same way the VLAN itself
        // is always assumed present"). That turned out to be a real problem:
        // an admin plugging a laptop into a wired mgmt access port for a
        // quick test lost general internet access outright, since RouterOS's
        // hotspot subsystem intercepts traffic from any unauthenticated
        // client the moment a hotspot server is active on that interface,
        // and there's no reason to assume every mgmt-network device is
        // pre-registered under Trusted Wi-Fi Devices. Unlike Staff (whose
        // whole reason for existing as a separate SSID/VLAN is trusted-device
        // enforcement), Management already existed as core infrastructure
        // before this feature, and forcing MAC-auth onto it by default risks
        // locking out the Pi's own port (pi_port) if its MAC is ever
        // missing/out of sync -- severing the tunnel this whole app depends
        // on with no remote way to fix it. enable_mgmt_mac_auth (default
        // false) now gates this deliberately, matching MikroTikProvisioningService::
        // generateStaffScript()'s own gating exactly.
        if ($enableMgmtMacAuth) {
            $mgmtHotspotStep = $this->applyMacAuthHotspotServer(
                $router,
                'Apply Management MAC-auth hotspot',
                'mms-mgmt-profile',
                'mms-mgmt',
                'vlan-mgmt',
                'pool-mgmt',
                self::DEFAULT_MGMT_DIRECTORY,
            );
            $result['steps'][] = $mgmtHotspotStep;
            $result['success'] = $result['success'] && $mgmtHotspotStep['success'];

            $mgmtLoginPageResult = $this->pushNetworkLoginPage($router, 'mgmt');
            $result['steps'] = array_merge($result['steps'], $mgmtLoginPageResult['steps']);
            $result['success'] = $result['success'] && $mgmtLoginPageResult['success'];

            if ($enableMgmtWifi && $enableBuiltinWifi) {
                $step = $this->syncWifiAccessList($router, 'wifi-mgmt', 'MMS Mgmt', TrustedWifiDevice::NETWORK_MGMT);
                $result['steps'][] = $step;
                $result['success'] = $result['success'] && $step['success'];
            }
        }

        return $result;
    }

    /**
     * Idempotent add-or-set of a MAC-auth hotspot profile/server pair,
     * mirroring provisionPos()'s applyPosHotspotServer() exactly but shared
     * across Staff and Management (both new, written together, so sharing
     * this doesn't carry the "don't refactor working, heavily-tested code"
     * risk POS's own existing method is deliberately left alone for). Safe
     * to create the hotspot object itself (unlike applyHotspotProfile() for
     * the customer hotspot) since vlan-staff/vlan-mgmt and their pools are
     * fixed names this app's own script generator always uses, never a
     * router-specific choice from a manual `/ip hotspot setup`.
     *
     * @return array{label: string, success: bool, error: ?string}
     */
    private function applyMacAuthHotspotServer(Router $router, string $label, string $profileName, string $hotspotName, string $interfaceName, string $addressPool, string $htmlDirectory): array
    {
        try {
            $client = $this->client($router, 8);

            $existingProfileId = collect($client->query(new Query('/ip/hotspot/profile/print'))->read())
                ->first(fn ($row) => is_array($row) && ($row['name'] ?? null) === $profileName)['.id'] ?? null;

            $profileQuery = $existingProfileId !== null
                ? (new Query('/ip/hotspot/profile/set'))
                    ->equal('numbers', $existingProfileId)
                    ->equal('use-radius', 'yes')
                    ->equal('login-by', 'mac')
                    ->equal('mac-auth-password', RadiusProvisioningService::TRUSTED_WIFI_MAC_AUTH_PASSWORD)
                    ->equal('html-directory', $htmlDirectory)
                    ->equal('radius-accounting', 'yes')
                : (new Query('/ip/hotspot/profile/add'))
                    ->equal('name', $profileName)
                    ->equal('use-radius', 'yes')
                    ->equal('login-by', 'mac')
                    ->equal('mac-auth-password', RadiusProvisioningService::TRUSTED_WIFI_MAC_AUTH_PASSWORD)
                    ->equal('html-directory', $htmlDirectory)
                    ->equal('radius-accounting', 'yes');

            $raw = $client->query($profileQuery)->read(false);

            if ($trapMessage = self::extractTrapMessage($raw)) {
                throw new \RuntimeException($trapMessage);
            }

            $existingHotspot = collect($client->query(new Query('/ip/hotspot/print'))->read())
                ->first(fn ($row) => is_array($row) && ($row['interface'] ?? null) === $interfaceName);

            $hotspotQuery = $existingHotspot !== null
                ? (new Query('/ip/hotspot/set'))
                    ->equal('numbers', $existingHotspot['.id'])
                    ->equal('profile', $profileName)
                : (new Query('/ip/hotspot/add'))
                    ->equal('name', $hotspotName)
                    ->equal('interface', $interfaceName)
                    ->equal('address-pool', $addressPool)
                    ->equal('profile', $profileName)
                    ->equal('disabled', 'no');

            $raw = $client->query($hotspotQuery)->read(false);

            if ($trapMessage = self::extractTrapMessage($raw)) {
                throw new \RuntimeException($trapMessage);
            }

            return ['label' => $label, 'success' => true, 'error' => null];
        } catch (\Throwable $e) {
            return ['label' => $label, 'success' => false, 'error' => $e->getMessage()];
        }
    }

    /**
     * Mirrors ensurePosInfrastructure() exactly, for Staff instead of POS --
     * see that method's own docblock for why this is scoped to just these
     * four simple, uniquely-named objects. Management has no equivalent:
     * vlan-mgmt/pool-mgmt/dhcp-mgmt are core infrastructure
     * generateFreshInfrastructureScript() always creates unconditionally,
     * so a router reachable over the API at all has almost certainly
     * already had them created some other way.
     *
     * @return array{success: bool, steps: list<array{label: string, success: bool, error: ?string}>}
     */
    private function ensureStaffInfrastructure(Router $router): array
    {
        $settings = $this->provisioning->provisioningSettings($router, (string) (((array) $router->provisioning_settings)['profile'] ?? 'starlink_plaza'));

        $staffVlan = (string) $settings['staff_vlan'];
        $staffGateway = (string) $settings['staff_gateway'];
        $staffNetwork = (string) $settings['staff_network'];
        $staffPool = (string) $settings['staff_pool'];
        $staffGatewayIp = str($staffGateway)->before('/')->toString();

        try {
            $client = $this->client($router, 8);
        } catch (\Throwable $e) {
            return [
                'success' => false,
                'steps' => [['label' => 'Check Staff VLAN infrastructure', 'success' => false, 'error' => $e->getMessage()]],
            ];
        }

        $steps = [];

        $vlanExists = collect($client->query(new Query('/interface/vlan/print'))->read())
            ->contains(fn ($row) => is_array($row) && ($row['name'] ?? null) === 'vlan-staff');

        if (! $vlanExists) {
            $steps['Create Staff VLAN interface'] = (new Query('/interface/vlan/add'))
                ->equal('interface', 'bridge-lan')
                ->equal('name', 'vlan-staff')
                ->equal('vlan-id', $staffVlan);
        }

        $addressExists = collect($client->query(new Query('/ip/address/print'))->read())
            ->contains(fn ($row) => is_array($row) && ($row['interface'] ?? null) === 'vlan-staff');

        if (! $addressExists) {
            $steps['Create Staff VLAN IP address'] = (new Query('/ip/address/add'))
                ->equal('address', $staffGateway)
                ->equal('interface', 'vlan-staff');
        }

        $poolExists = collect($client->query(new Query('/ip/pool/print'))->read())
            ->contains(fn ($row) => is_array($row) && ($row['name'] ?? null) === 'pool-staff');

        if (! $poolExists) {
            $steps['Create Staff address pool'] = (new Query('/ip/pool/add'))
                ->equal('name', 'pool-staff')
                ->equal('ranges', $staffPool);
        }

        $dhcpServerExists = collect($client->query(new Query('/ip/dhcp-server/print'))->read())
            ->contains(fn ($row) => is_array($row) && ($row['name'] ?? null) === 'dhcp-staff');

        if (! $dhcpServerExists) {
            $steps['Create Staff DHCP server'] = (new Query('/ip/dhcp-server/add'))
                ->equal('name', 'dhcp-staff')
                ->equal('interface', 'vlan-staff')
                ->equal('address-pool', 'pool-staff')
                ->equal('lease-time', '8h')
                ->equal('disabled', 'no');
        }

        $dhcpNetworkExists = collect($client->query(new Query('/ip/dhcp-server/network/print'))->read())
            ->contains(fn ($row) => is_array($row) && ($row['address'] ?? null) === $staffNetwork);

        if (! $dhcpNetworkExists) {
            $steps['Create Staff DHCP network'] = (new Query('/ip/dhcp-server/network/add'))
                ->equal('address', $staffNetwork)
                ->equal('gateway', $staffGatewayIp)
                ->equal('dns-server', $staffGatewayIp);
        }

        if ($steps === []) {
            return ['success' => true, 'steps' => []];
        }

        return $this->runSteps($router, $steps);
    }

    /**
     * Reconciles one SSID's `/interface/wifi/access-list` against MMS
     * Radius's current Trusted Wi-Fi Devices for that shop/network --
     * removes every existing entry for this interface (one at a time, by
     * `.id`, rather than a single bulk `numbers=` call, matching this file's
     * existing per-row pattern elsewhere) and re-adds the current desired
     * state: one accept entry per active, non-expired device, followed by a
     * single catch-all reject -- unless zero devices are registered, in
     * which case no reject is added at all, so a brand-new SSID doesn't
     * silently lock out every device before anything has been registered
     * (mirrors MikroTikProvisioningService::wifiAccessListLines()'s own
     * "no devices yet" behavior exactly). A full remove-then-rebuild is used
     * instead of a true diff deliberately -- ordering matters here (the
     * reject entry must always sort last, or a device added after it would
     * never be reached), and a real-world trusted-device list is small
     * enough that this is cheap and avoids an entire class of ordering bugs
     * a partial diff would need to get right. Not yet confirmed against real
     * hardware -- in particular, whether `/interface/wifi/access-list/print`
     * actually surfaces `interface` the way this assumes, the same "not yet
     * confirmed" caveat this file already carries for other freshly-added
     * RouterOS behavior.
     *
     * Confirmed live 2026-09-23: on a router where enable_staff/
     * enable_builtin_wifi were both on but the wireless SSID itself had
     * never actually been pasted (only the VLAN/pool/DHCP infrastructure had,
     * via ensureStaffInfrastructure()'s own live create step), this used to
     * attempt the `/interface/wifi/access-list/add` below anyway and let
     * RouterOS reject it with a raw, unhelpful "input does not match any
     * value of interface" -- true, but the actual list-then-diff design
     * intentionally never creates the wireless SSID itself live (see this
     * method's own docblock above and provisionStaffWifi()'s), so this
     * failure mode was always expected, just not reported clearly. Now
     * checks the interface's actual live existence first via
     * `/interface/wifi/print` and fails fast with an actionable message
     * instead of a confusing RouterOS trap -- the config-level
     * enable_builtin_wifi/enable_staff/enable_mgmt_wifi toggles only say
     * whether a wireless SSID is *supposed* to exist, not whether it
     * *actually* does yet on this specific router.
     *
     * @return array{label: string, success: bool, error: ?string}
     */
    private function syncWifiAccessList(Router $router, string $interfaceName, string $ssidLabel, string $network): array
    {
        $label = "Sync {$ssidLabel} trusted-device access list";

        try {
            $client = $this->client($router, 8);

            // 2026-12-25: legacy-driver boards keep their access list under
            // /interface/wireless, with authentication= instead of action=.
            $legacy = $this->liveWirelessDriver($client) === 'legacy';
            $menu = $legacy ? '/interface/wireless' : '/interface/wifi';

            $interfaceExists = $this->rowsAt($client, $menu.'/print')
                ->contains(fn (array $row) => ($row['name'] ?? null) === $interfaceName);

            if (! $interfaceExists) {
                return [
                    'label' => $label,
                    'success' => false,
                    'error' => "The {$ssidLabel} Wi-Fi interface ({$interfaceName}) doesn't exist on this router yet -- paste the wireless SSID lines from the Staff Script tab (security, configuration, interface, and bridge port) first, then retry.",
                ];
            }

            // pluck('.id') would misparse the leading dot as dot-notation
            // nesting and return nothing at all for every row -- confirmed
            // live 2026-12-08 (see planFactoryBridgePortCollisions()'s own
            // docblock for the twin discovery) -- meaning this "remove every
            // existing entry" step has never actually removed anything since
            // this method was written; the access list only ever grew.
            $existingIds = collect($client->query(new Query($menu.'/access-list/print'))->read())
                ->filter(fn ($row) => is_array($row) && ($row['interface'] ?? null) === $interfaceName)
                ->map(fn (array $row) => $row['.id'] ?? null)
                ->filter()
                ->values();

            foreach ($existingIds as $id) {
                $raw = $client->query((new Query($menu.'/access-list/remove'))->equal('numbers', $id))->read(false);

                if ($trapMessage = self::extractTrapMessage($raw)) {
                    throw new \RuntimeException($trapMessage);
                }
            }

            $devices = TrustedWifiDevice::query()
                ->where('shop_id', $router->shop_id)
                ->where('network', $network)
                ->get()
                ->filter(fn (TrustedWifiDevice $device): bool => $device->isCurrentlyActive());

            foreach ($devices as $device) {
                $comment = trim($device->device_name.($device->owner_name ? ' ('.$device->owner_name.')' : ''));
                $query = (new Query($menu.'/access-list/add'))
                    ->equal('interface', $interfaceName)
                    ->equal('mac-address', $device->mac_address)
                    ->equal('comment', $comment);
                $legacy ? $query->equal('authentication', 'yes')->equal('forwarding', 'yes') : $query->equal('action', 'accept');
                $raw = $client->query($query)->read(false);

                if ($trapMessage = self::extractTrapMessage($raw)) {
                    throw new \RuntimeException($trapMessage);
                }
            }

            if ($devices->isNotEmpty()) {
                $query = (new Query($menu.'/access-list/add'))
                    ->equal('interface', $interfaceName)
                    ->equal('comment', "Default-deny: only registered {$ssidLabel} devices may join");
                // Legacy: an entry with no MAC address matches every client.
                $legacy ? $query->equal('authentication', 'no')->equal('forwarding', 'no') : $query->equal('action', 'reject');
                $raw = $client->query($query)->read(false);

                if ($trapMessage = self::extractTrapMessage($raw)) {
                    throw new \RuntimeException($trapMessage);
                }
            }

            return ['label' => $label, 'success' => true, 'error' => null];
        } catch (\Throwable $e) {
            return ['label' => $label, 'success' => false, 'error' => $e->getMessage()];
        }
    }

    /**
     * The `.id` of an existing `/ip/hotspot/profile` row named `$name`, or
     * null if none exists yet (or the router can't currently be reached --
     * failing open to "doesn't exist" here just means provisionHotspot()
     * falls back to attempting an `/add`, the same behavior this had before
     * this check existed).
     */
    private function existingHotspotProfileId(Router $router, string $name): ?string
    {
        try {
            $row = collect($this->client($router, 8)->query(new Query('/ip/hotspot/profile/print'))->read())
                ->first(fn ($r) => is_array($r) && ($r['name'] ?? null) === $name);

            return $row['.id'] ?? null;
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Rename the open hotspot SSID, or the management SSID, or change the
     * management password, live (from the app's Remote access tab).
     *
     * Fixed 2026-12-25 after "change Wi-Fi name does nothing": for the wifi
     * driver the radio carries its own inline configuration.ssid (the
     * 2026-12-09 fix sets it at setup), which overrides the named profile,
     * so changing only the profile never changed the broadcast name. Now
     * both the profile and every interface using it are updated. Routers
     * on the legacy wireless driver (RB951Ui etc.) are handled too, where
     * the SSID lives directly on the interface and the password on a
     * security profile.
     *
     * @return array{success: bool, error: ?string}
     */
    public function applySsid(Router $router, string $ssid): array
    {
        $settings = (array) $router->provisioning_settings;
        $separateSecond = filled($settings['hotspot_ssid_2'] ?? null) ? (string) ($settings['builtin_wifi_interface_2'] ?? '') : '';

        return $this->applyWifiChange(
            $router,
            'Set hotspot SSID',
            'This router has no built-in Wi-Fi hotspot configured yet -- run "Push Fresh Infrastructure Script" once first, then try again.',
            fn (array $row): bool => ($row['configuration'] ?? null) === 'mms-open-hotspot-cfg',
            fn (array $row): bool => ($row['security-profile'] ?? null) === 'mms-open-hotspot-sec'
                && ($separateSecond === '' || ($row['default-name'] ?? null) !== $separateSecond),
            ['ssid' => $ssid],
            ['configuration.ssid' => $ssid],
            ['ssid' => $ssid],
            configurationName: 'mms-open-hotspot-cfg',
            savedSettings: ['hotspot_ssid' => $ssid],
        );
    }

    /**
     * The virtual Wi-Fi networks a router can have, with the RouterOS
     * object names the setup scripts give each one. Same names on the
     * legacy driver (security profile + virtual interface).
     */
    private const VIRTUAL_WIFI = [
        'mgmt' => [
            'label' => 'management',
            'configuration' => 'mms-mgmt-cfg',
            'security' => 'mms-mgmt-sec',
            'interface' => 'wifi-mgmt',
            'ssid_key' => 'mgmt_wifi_ssid',
            'password_key' => 'mgmt_wifi_password',
        ],
        'pos' => [
            'label' => 'POS',
            'configuration' => 'mms-pos-cfg',
            'security' => 'mms-pos-sec',
            'interface' => 'wifi-pos',
            'ssid_key' => 'pos_ssid',
            'password_key' => 'pos_wifi_password',
        ],
    ];

    /** @return array{success: bool, error: ?string} */
    public function applyMgmtSsid(Router $router, string $ssid): array
    {
        return $this->applyVirtualWifiSsid($router, 'mgmt', $ssid);
    }

    /** @return array{success: bool, error: ?string} */
    public function applyMgmtWifiPassword(Router $router, string $password): array
    {
        return $this->applyVirtualWifiPassword($router, 'mgmt', $password);
    }

    /** @return array{success: bool, error: ?string} */
    public function applyPosSsid(Router $router, string $ssid): array
    {
        return $this->applyVirtualWifiSsid($router, 'pos', $ssid);
    }

    /** @return array{success: bool, error: ?string} */
    public function applyPosWifiPassword(Router $router, string $password): array
    {
        return $this->applyVirtualWifiPassword($router, 'pos', $password);
    }

    /** @return array{success: bool, error: ?string} */
    private function applyVirtualWifiSsid(Router $router, string $network, string $ssid): array
    {
        $wifi = self::VIRTUAL_WIFI[$network];

        return $this->applyWifiChange(
            $router,
            'Set '.$wifi['label'].' Wi-Fi SSID',
            $this->missingVirtualWifiMessage($wifi['label']),
            fn (array $row): bool => ($row['configuration'] ?? null) === $wifi['configuration'],
            fn (array $row): bool => ($row['name'] ?? null) === $wifi['interface'],
            ['ssid' => $ssid],
            ['configuration.ssid' => $ssid],
            ['ssid' => $ssid],
            configurationName: $wifi['configuration'],
            savedSettings: [$wifi['ssid_key'] => $ssid],
        );
    }

    /** @return array{success: bool, error: ?string} */
    private function applyVirtualWifiPassword(Router $router, string $network, string $password): array
    {
        $wifi = self::VIRTUAL_WIFI[$network];
        $label = 'Set '.$wifi['label'].' Wi-Fi password';

        if (! $this->isConfigured($router)) {
            return ['success' => false, 'error' => 'RouterOS API credentials not generated yet.'];
        }

        try {
            $client = $this->client($router, 8);
            $driver = $this->liveWirelessDriver($client);
        } catch (\Throwable $e) {
            return ['success' => false, 'error' => $e->getMessage()];
        }

        $steps = [];
        if ($driver === 'legacy') {
            $profile = $this->rowsAt($client, '/interface/wireless/security-profiles/print')
                ->first(fn (array $row): bool => ($row['name'] ?? null) === $wifi['security']);
            if ($profile) {
                $steps[$label] = (new Query('/interface/wireless/security-profiles/set'))
                    ->equal('numbers', $profile['.id'])
                    ->equal('wpa2-pre-shared-key', $password);
            }
        } elseif ($driver === 'wifi') {
            $security = $this->rowsAt($client, '/interface/wifi/security/print')
                ->first(fn (array $row): bool => ($row['name'] ?? null) === $wifi['security']);
            if ($security) {
                $steps[$label] = (new Query('/interface/wifi/security/set'))
                    ->equal('numbers', $security['.id'])
                    ->equal('passphrase', $password);
            }
            foreach ($this->rowsAt($client, '/interface/wifi/print')->filter(fn (array $row): bool => ($row['configuration'] ?? null) === $wifi['configuration']) as $row) {
                $steps['Set password on '.($row['name'] ?? 'interface')] = (new Query('/interface/wifi/set'))
                    ->equal('numbers', $row['.id'])
                    ->equal('security.passphrase', $password);
            }
        }

        return $this->finishWifiChange($router, $steps, $this->missingVirtualWifiMessage($wifi['label']), [$wifi['password_key'] => $password]);
    }

    private function missingVirtualWifiMessage(string $label): string
    {
        return 'This router has no '.$label.' Wi-Fi configured yet -- run "Push Fresh Infrastructure Script" once first, then try again.';
    }

    /**
     * Shared by applySsid()/applyMgmtSsid(): updates the wifi-driver
     * profile plus every interface using it, or the matching legacy
     * interfaces.
     *
     * @return array{success: bool, error: ?string}
     */
    private function applyWifiChange(
        Router $router,
        string $label,
        string $missingMessage,
        callable $wifiInterfaceMatches,
        callable $legacyInterfaceMatches,
        array $profileValues,
        array $wifiInterfaceValues,
        array $legacyInterfaceValues,
        string $configurationName,
        array $savedSettings,
    ): array {
        if (! $this->isConfigured($router)) {
            return ['success' => false, 'error' => 'RouterOS API credentials not generated yet.'];
        }

        try {
            $client = $this->client($router, 8);
            $driver = $this->liveWirelessDriver($client);
        } catch (\Throwable $e) {
            return ['success' => false, 'error' => $e->getMessage()];
        }

        $steps = [];
        if ($driver === 'legacy') {
            foreach ($this->rowsAt($client, '/interface/wireless/print')->filter($legacyInterfaceMatches) as $row) {
                $query = (new Query('/interface/wireless/set'))->equal('numbers', $row['.id']);
                foreach ($legacyInterfaceValues as $key => $value) {
                    $query->equal($key, $value);
                }
                $steps[$label.' on '.($row['name'] ?? 'interface')] = $query;
            }
        } elseif ($driver === 'wifi') {
            $profile = $this->rowsAt($client, '/interface/wifi/configuration/print')
                ->first(fn (array $row): bool => ($row['name'] ?? null) === $configurationName);
            if ($profile) {
                $query = (new Query('/interface/wifi/configuration/set'))->equal('numbers', $profile['.id']);
                foreach ($profileValues as $key => $value) {
                    $query->equal($key, $value);
                }
                $steps[$label] = $query;
            }
            foreach ($this->rowsAt($client, '/interface/wifi/print')->filter($wifiInterfaceMatches) as $row) {
                $query = (new Query('/interface/wifi/set'))->equal('numbers', $row['.id']);
                foreach ($wifiInterfaceValues as $key => $value) {
                    $query->equal($key, $value);
                }
                $steps[$label.' on '.($row['name'] ?? 'interface')] = $query;
            }
        }

        return $this->finishWifiChange($router, $steps, $missingMessage, $savedSettings);
    }

    /** @return array{success: bool, error: ?string} */
    private function finishWifiChange(Router $router, array $steps, string $missingMessage, array $savedSettings): array
    {
        if ($steps === []) {
            return ['success' => false, 'error' => $missingMessage];
        }

        $result = $this->runSteps($router, $steps);

        if ($result['success']) {
            $router->forceFill([
                'provisioning_settings' => array_merge((array) $router->provisioning_settings, $savedSettings),
            ])->save();
        }

        $failed = collect($result['steps'])->first(fn (array $step): bool => ! $step['success']);

        return [
            'success' => $result['success'],
            'error' => $result['success'] ? null : ($failed['error'] ?? 'Unknown error.'),
        ];
    }

    /**
     * Which wireless driver the router really has: 'wifi' (the newer
     * package, /interface wifi), 'legacy' (/interface wireless), or null
     * when it has no radio at all. A menu that doesn't exist on this board
     * returns a trap, which simply yields no rows here.
     */
    private function liveWirelessDriver(Client $client): ?string
    {
        if ($this->rowsAt($client, '/interface/wifi/print')->isNotEmpty()) {
            return 'wifi';
        }

        return $this->rowsAt($client, '/interface/wireless/print')->isNotEmpty() ? 'legacy' : null;
    }

    /**
     * Before a setup script is pushed: if the saved wireless driver (or the
     * radio's interface name) doesn't match the real hardware, save the
     * real values. Returns true when something changed.
     */
    private function syncWirelessDriver(Client $client, Router $router): bool
    {
        $settings = (array) $router->provisioning_settings;
        if (! ($settings['enable_builtin_wifi'] ?? false)) {
            return false;
        }

        $driver = $this->liveWirelessDriver($client);
        if ($driver === null) {
            return false;
        }

        $physical = $this->rowsAt($client, $driver === 'legacy' ? '/interface/wireless/print' : '/interface/wifi/print')
            ->filter(fn (array $row): bool => blank($row['master-interface'] ?? null))
            ->map(fn (array $row): string => (string) ($row['default-name'] ?? $row['name'] ?? ''))
            ->filter()
            ->values();

        $interface = (string) ($settings['builtin_wifi_interface'] ?? '');
        $changes = [];
        if (($settings['wireless_driver'] ?? 'wifi') !== $driver) {
            $changes['wireless_driver'] = $driver;
        }
        if ($physical->isNotEmpty() && ! $physical->contains($interface)) {
            $changes['builtin_wifi_interface'] = $physical->first();
        }

        if ($changes === []) {
            return false;
        }

        $router->forceFill(['provisioning_settings' => array_merge($settings, $changes)])->save();

        return true;
    }

    /** @return Collection<int, array<string, mixed>> */
    private function rowsAt(Client $client, string $path): Collection
    {
        try {
            return collect($client->query(new Query($path))->read())
                ->filter(fn ($row) => is_array($row) && isset($row['.id']))
                ->values();
        } catch (\Throwable) {
            return collect();
        }
    }

    /**
     * 2026-12-07, VPS migration (Part A): each router's WireGuard peer
     * `endpoint-address`/`endpoint-port` is baked in as a literal value at
     * provisioning time (see MikroTikProvisioningService's own docblock --
     * WIREGUARD_ENDPOINT_HOST isn't a DNS hostname on this install today),
     * so moving the tunnel server to a new box needs this one property
     * updated per router. Deliberately scoped to just this property -- the
     * router's RADIUS client address (10.8.0.1, tunnel-internal) and the
     * WireGuard server's own public key never need to change as part of
     * this migration, see docs/freeradius-mysql-setup.md and the plan this
     * was built from.
     */
    public function applyWireguardEndpoint(Router $router, string $host, int $port): array
    {
        if (! $this->isConfigured($router)) {
            return ['success' => false, 'error' => 'RouterOS API credentials not generated yet.'];
        }

        $existingId = $this->existingWireguardPeerId($router);

        if ($existingId === null) {
            return [
                'success' => false,
                'error' => 'This router has no WireGuard peer configured yet -- paste the Bootstrap Script first, then try again.',
            ];
        }

        $query = (new Query('/interface/wireguard/peers/set'))
            ->equal('numbers', $existingId)
            ->equal('endpoint-address', $host)
            ->equal('endpoint-port', (string) $port);

        $result = $this->runSteps($router, ['Update WireGuard peer endpoint' => $query]);

        return [
            'success' => $result['success'],
            'error' => $result['success'] ? null : ($result['steps'][0]['error'] ?? 'Unknown error.'),
        ];
    }

    /**
     * A router has exactly one WireGuard peer -- the tunnel server itself
     * (this app never models a router with more than one peer) -- so this
     * just takes the first row rather than matching by name, mirroring
     * existingWifiConfigurationId()'s shape for the one property that
     * genuinely has no natural "name" to match on instead.
     */
    private function existingWireguardPeerId(Router $router): ?string
    {
        try {
            $row = collect($this->client($router, 8)->query(new Query('/interface/wireguard/peers/print'))->read())
                ->first(fn ($r) => is_array($r));

            return $row['.id'] ?? null;
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * The directory this app's own hotspot profile (`saas-prof`, created by
     * `provisionHotspot()`) uses -- correct as a default for a router being
     * freshly onboarded through this app, but NOT guaranteed for a router
     * that already had a hotspot server set up another way (MikroTik's own
     * `/ip hotspot setup` wizard, a differently-named profile, or an older
     * RouterOS version that doesn't prefix paths with "flash/" at all --
     * confirmed live: the same file shows as "hotspot/login.html" on some
     * routers, not "flash/hotspot/login.html"). listHotspotDirectories()
     * lets an admin see what's actually on THIS router and override this
     * default via pushHotspotLoginPage()'s $directory parameter instead of
     * guessing wrong and silently writing to a directory nothing serves.
     */
    public const DEFAULT_HOTSPOT_DIRECTORY = 'flash/hotspot';

    /**
     * Replaces a router's local login.html with the redirect stub from
     * MikroTikProvisioningService::hotspotLoginPageHtml(), fetched directly
     * by the router itself over `/tool fetch` rather than written through
     * the API -- RouterOS's binary API has no reliable way to write
     * arbitrary file content directly across versions, but every router
     * already has outbound reach to the portal host (it's the same host the
     * walled-garden entries above allow customer devices to reach), so
     * having the router pull the file itself is both simpler and more
     * reliable than trying to push bytes through the API connection.
     * Without this, a router keeps serving MikroTik's stock local hotspot
     * login form forever -- customers would "log in" against RouterOS
     * directly and never reach this app's portal, payment gateways, or
     * RADIUS provisioning at all. The API user's policy already grants
     * "test", which is what `/tool fetch` needs (see
     * MikroTikProvisioningService::apiUserProvisioningLines()).
     *
     * $directory defaults to DEFAULT_HOTSPOT_DIRECTORY (correct for this
     * app's own hotspot profile) -- pass the router's actual directory
     * (see listHotspotDirectories()) when it already has a different
     * hotspot setup, so the file lands where RouterOS is actually serving
     * login pages from rather than an unused directory.
     *
     * @return array{success: bool, steps: list<array{label: string, success: bool, error: ?string}>}
     */
    public function pushHotspotLoginPage(Router $router, ?string $directory = null): array
    {
        if (! $this->isConfigured($router)) {
            return [
                'success' => false,
                'steps' => [['label' => 'RouterOS API credentials', 'success' => false, 'error' => 'No RouterOS API credentials generated for this router yet.']],
            ];
        }

        $steps = $this->restoreHotspotPageSetSteps($router, self::resolveHotspotDirectory($directory)) + [
            'Push hotspot login page' => (new Query('/tool/fetch'))
                ->equal('url', $this->provisioning->loginPageUrl())
                ->equal('dst-path', self::resolveHotspotDirectory($directory).'/login.html')
                ->equal('mode', 'https')
                ->equal('check-certificate', 'no'),
        ];

        return $this->writeLoginPageIfFetchBlocked($router, self::resolveHotspotDirectory($directory).'/login.html', $this->provisioning->hotspotLoginPageHtml(), $this->runSteps($router, $steps));
    }

    /**
     * A hotspot needs RouterOS's full set of page files in its
     * html-directory, not just our login.html. Without rlogin.html etc. a
     * signed-out phone's captive-portal check gets nothing back, so it
     * shows "connected, no internet" and never opens the sign-in page
     * (confirmed live 2026-12-25 on an RB951Ui whose `hotspot` folder held
     * only login.html; `/ip hotspot reset-html` fixed it). When the folder
     * is missing that set, this restores RouterOS's defaults first via the
     * hotspot server using it; our login.html is fetched right after, so
     * it replaces the default one. Returns no steps when the set is there
     * or the router can't be read.
     *
     * @return array<string, Query>
     */
    private function restoreHotspotPageSetSteps(Router $router, string $directory): array
    {
        try {
            $client = $this->client($router, 8);

            $hasPageSet = $this->rowsAt($client, '/file/print')
                ->contains(fn (array $row): bool => ($row['name'] ?? null) === $directory.'/rlogin.html');
            if ($hasPageSet) {
                return [];
            }

            $profiles = $this->rowsAt($client, '/ip/hotspot/profile/print')
                ->filter(fn (array $row): bool => trim((string) ($row['html-directory'] ?? ''), '/') === $directory)
                ->pluck('name');
            $server = $this->rowsAt($client, '/ip/hotspot/print')
                ->first(fn (array $row): bool => $profiles->contains($row['profile'] ?? null));
        } catch (\Throwable) {
            return [];
        }

        if (! $server) {
            return [];
        }

        return [
            'Restore hotspot page files ('.$directory.')' => (new Query('/ip/hotspot/reset-html'))
                ->equal('numbers', $server['.id']),
        ];
    }

    /**
     * Defaults and trims a caller-supplied directory -- pulled out of
     * pushHotspotLoginPage() so the resolution logic itself (default
     * fallback, leading/trailing slash trimming) can be unit tested without
     * a live RouterOS connection.
     */
    public static function resolveHotspotDirectory(?string $directory): string
    {
        return trim($directory ?? self::DEFAULT_HOTSPOT_DIRECTORY, '/');
    }

    /**
     * Fixed directories for the POS/Staff/Management MAC-auth hotspot
     * profiles' own login pages (2026-09-27, "not allowed on this network"
     * for an unregistered device) -- unlike DEFAULT_HOTSPOT_DIRECTORY (which
     * needs an override escape hatch, since a router might already have a
     * customer hotspot set up another way), these three objects are always
     * app-created with fixed names this app's own script generator always
     * uses, so there's no equivalent "might already exist differently" case
     * to guard against -- no admin-facing override needed.
     */
    public const DEFAULT_POS_DIRECTORY = 'flash/pos';

    public const DEFAULT_STAFF_DIRECTORY = 'flash/staff';

    public const DEFAULT_MGMT_DIRECTORY = 'flash/mgmt';

    /**
     * The live-API sibling of pushHotspotLoginPage(), for the POS/Staff/
     * Management MAC-auth hotspot profiles instead of the open customer
     * hotspot. Pushes a login page stub carrying `&network={$network}` baked
     * into its own redirect target (MikroTikProvisioningService::
     * hotspotLoginPageHtml()'s `$network` parameter) -- the one signal
     * PortalController::show() needs to tell an unregistered device on one
     * of these networks apart from a brand-new hotspot customer, so it can
     * be shown "not allowed on this network" instead of the generic
     * package-purchase portal. Called from provisionPos()/provisionStaffWifi()
     * the same way pushHotspotLoginPage() is called from provisionHotspot() --
     * an admin who only pastes the generated script by hand (never clicking
     * "Provision via API") still gets a correctly-directoried profile, just
     * without this automatic push; docs/router-onboarding.md's existing
     * manual-login-page fallback applies here too.
     *
     * @return array{success: bool, steps: list<array{label: string, success: bool, error: ?string}>}
     */
    public function pushNetworkLoginPage(Router $router, string $network): array
    {
        if (! $this->isConfigured($router)) {
            return [
                'success' => false,
                'steps' => [['label' => 'RouterOS API credentials', 'success' => false, 'error' => 'No RouterOS API credentials generated for this router yet.']],
            ];
        }

        $directory = match ($network) {
            'pos' => self::DEFAULT_POS_DIRECTORY,
            'staff' => self::DEFAULT_STAFF_DIRECTORY,
            'mgmt' => self::DEFAULT_MGMT_DIRECTORY,
        };

        $steps = $this->restoreHotspotPageSetSteps($router, $directory) + [
            "Push {$network} login page" => (new Query('/tool/fetch'))
                ->equal('url', $this->provisioning->loginPageUrl($network))
                ->equal('dst-path', $directory.'/login.html')
                ->equal('mode', 'https')
                ->equal('check-certificate', 'no'),
        ];

        return $this->writeLoginPageIfFetchBlocked($router, $directory.'/login.html', $this->provisioning->hotspotLoginPageHtml($network), $this->runSteps($router, $steps));
    }

    /**
     * The login page is pushed with /tool fetch, which some boards (e.g. a
     * hAP ax3, confirmed live 2027-01-01) block through RouterOS's own
     * device-mode even when Hotspot itself is allowed. RouterOS only says
     * "not allowed by device-mode", so this adds the actual fix.
     *
     * @param  array{success: bool, steps: list<array{label: string, success: bool, error: ?string}>}  $result
     * @return array{success: bool, steps: list<array{label: string, success: bool, error: ?string}>}
     */
    public static function explainFetchBlockedByDeviceMode(array $result): array
    {
        return self::appendDeviceModeFix($result);
    }

    /**
     * When device-mode blocks /tool fetch, writes the login page's contents
     * straight into the router's file over the API instead. Changing
     * device-mode needs someone at the router (button press or power-cycle),
     * so this is the only fix that works remotely. The page is ~1.3 KB, well
     * under RouterOS's limit for file contents set over the API. Not yet
     * confirmed against real hardware.
     *
     * @param  array{success: bool, steps: list<array{label: string, success: bool, error: ?string}>}  $result
     * @return array{success: bool, steps: list<array{label: string, success: bool, error: ?string}>}
     */
    private function writeLoginPageIfFetchBlocked(Router $router, string $path, string $html, array $result): array
    {
        $failedIndex = collect($result['steps'])
            ->search(fn (array $step): bool => ! $step['success'] && str_contains((string) $step['error'], 'device-mode'));
        if ($failedIndex === false) {
            return $result;
        }

        try {
            $existing = $this->rowsAt($this->client($router, 8), '/file/print')
                ->first(fn (array $row): bool => ($row['name'] ?? null) === $path);
        } catch (\Throwable) {
            $existing = null;
        }

        $query = $existing
            ? (new Query('/file/set'))->equal('numbers', $existing['.id'])->equal('contents', $html)
            : (new Query('/file/add'))->equal('name', $path)->equal('contents', $html);

        $write = $this->runSteps($router, ['Write login page directly (fetch is blocked by device-mode)' => $query]);
        $writeStep = $write['steps'][0] ?? null;

        if ($writeStep !== null && $writeStep['success']) {
            $result['steps'][$failedIndex] = $writeStep;
            $result['success'] = collect($result['steps'])->every(fn (array $step): bool => $step['success']);

            return $result;
        }

        if ($writeStep !== null) {
            $result['steps'][] = $writeStep;
        }

        return self::appendDeviceModeFix($result);
    }

    /**
     * @param  array{success: bool, steps: list<array{label: string, success: bool, error: ?string}>}  $result
     * @return array{success: bool, steps: list<array{label: string, success: bool, error: ?string}>}
     */
    private static function appendDeviceModeFix(array $result): array
    {
        foreach ($result['steps'] as $i => $step) {
            if (! $step['success'] && str_contains((string) $step['error'], 'device-mode')) {
                $result['steps'][$i]['error'] .= ' -- this router\'s device-mode blocks /tool fetch. On the router console run "/system device-mode update mode=advanced", then power-cycle the router (unplug and replug) within 5 minutes to confirm, and provision again.';
            }
        }

        return $result;
    }

    private const FRESH_INFRASTRUCTURE_SCRIPT_NAME = 'mms-radius-fresh-infra';

    private const ADHOC_CONSOLE_SCRIPT_NAME = 'mms-radius-adhoc-console';

    /**
     * Pushes MikroTikProvisioningService::generateFreshInfrastructureScript()'s
     * output (VLANs, bridge, management/hotspot/POS/staff networks, QoS,
     * firewall -- everything a fresh router needs beyond what the Bootstrap
     * Script/provisionHotspot()/provisionPppoe() cover) and runs it live,
     * instead of it being copy-pasted onto the router console by hand.
     *
     * Deliberately NOT idempotent, unlike every other live-API action in
     * this file. Most of what the generated script does (bridge VLAN
     * entries, DHCP servers, the hotspot profile/server, queue types,
     * firewall rules) are plain "add" commands with no "does this already
     * exist?" check -- the same as pasting the script by hand. Running this
     * twice on the same router creates duplicate objects, exactly as
     * re-pasting the script manually would; there is no equivalent of
     * syncWalledGarden()'s "list what's there, only add what's missing"
     * here. This is meant for a router that hasn't had it applied yet, not
     * a repeatable sync.
     *
     * Implemented via RouterOS's own /system script object rather than
     * translating the generated script's ~50 lines (:global variables, :if
     * guards) into individual API Query calls one-for-one -- uploading and
     * running it through /system/script/add + /system/script/run executes
     * the EXACT same script RouterOS's own terminal would from a paste, with
     * identical behavior, and needs no per-line reimplementation. Any
     * leftover script object from a previous attempt that didn't finish
     * cleanly (e.g. the connection dropped mid-run) is removed first so this
     * always starts from a known state; the object is removed again after a
     * successful run so nothing is left behind on the router either way.
     *
     * The temporary script object's `policy=` reuses
     * `MikroTikProvisioningService::apiGroupPolicy()` -- the exact same
     * string already confirmed live against real RouterOS 7 hardware for the
     * persistent `mmsradius-api-group` user -- via the narrower
     * `scriptObjectPolicy()` wrapper, not the raw string directly. An earlier
     * version of this method hand-rolled its own shorter, allow-only policy
     * string instead of reusing that one, on the theory that "a script's
     * policy can't exceed what the running user already has, so any subset
     * of it is safe" -- confirmed live 2026-09-26 that this was wrong in
     * practice: RouterOS rejected it outright with `input does not match any
     * value of policy`, the identical failure mode `apiGroupPolicy()`'s own
     * docblock already documents for a policy string with an invalid or
     * malformed token, since a script object's policy property apparently
     * doesn't accept a partial/implicit-deny list the same way `/user/group`
     * does. Switching to `apiGroupPolicy()` verbatim didn't fully close this,
     * though, confirmed live 2026-10-15 in two rounds directly on a real
     * RouterOS 7.18.2 router. Round one: stripping just `rest-api` wasn't
     * enough, the identical trap persisted -- the router's own Tab-
     * completion (`/system script add name=t policy=<Tab>`) found
     * `/system script`'s `policy=` property only recognizes 10 tokens total
     * (`ftp`/`policy`/`reboot`/`sensitive`/`test`/`password`/`read`/`romon`/
     * `sniff`/`write`), excluding every connection-method token `/user
     * group` also carries. Round two: even filtered down to just those 10
     * recognized tokens, `apiGroupPolicy()`'s mixed allow+explicit-deny
     * shorthand (e.g. `read,write,...,!reboot,!policy,...`) was STILL
     * rejected when typed directly on the router's own terminal -- the
     * identical allow tokens alone with every `!deny` token dropped
     * entirely was what actually got accepted. `/system script`'s policy
     * doesn't support `/user group`'s deny-shorthand syntax at all; it's a
     * pure allow-list. `scriptObjectPolicy()` is that confirmed, final
     * allow-only set -- see its own docblock for the full two-round
     * reasoning.
     *
     * @return array{success: bool, steps: list<array{label: string, success: bool, error: ?string}>}
     */
    public function pushFreshInfrastructureScript(Router $router, string $scriptContent): array
    {
        if (! $this->isConfigured($router)) {
            return [
                'success' => false,
                'steps' => [['label' => 'Push Fresh Infrastructure Script', 'success' => false, 'error' => 'No RouterOS API credentials generated for this router yet.']],
            ];
        }

        try {
            $client = $this->client($router, 30);
        } catch (\Throwable $e) {
            return ['success' => false, 'steps' => [['label' => 'Push Fresh Infrastructure Script', 'success' => false, 'error' => $e->getMessage()]]];
        }

        $steps = [];
        $scriptName = self::FRESH_INFRASTRUCTURE_SCRIPT_NAME;

        try {
            // 2026-12-25: check which wireless driver the radio really uses
            // before uploading. A script written for the wrong driver fails
            // as a whole on RouterOS (confirmed on an RB951Ui: nothing was
            // created at all), so a mismatch is saved and the script rebuilt.
            if ($this->syncWirelessDriver($client, $router)) {
                $scriptContent = $this->provisioning->generateFreshInfrastructureScript($router);
                $steps[] = [
                    'label' => 'Detect wireless driver',
                    'success' => true,
                    'error' => 'This router uses the '.($router->provisioning_settings['wireless_driver'] ?? 'wifi').' wireless driver ('.($router->provisioning_settings['builtin_wifi_interface'] ?? '').'); script updated to match.',
                ];
            }

            $clearedPorts = $this->clearFactoryBridgePortCollisions($client, $router);
            $steps[] = [
                'label' => 'Clear factory bridge-port collisions',
                'success' => true,
                'error' => $clearedPorts === [] ? null : 'Removed '.implode(', ', $clearedPorts).' from the factory-default bridge first.',
            ];

            $leftover = collect($client->query(new Query('/system/script/print'))->read())
                ->first(fn ($row) => is_array($row) && ($row['name'] ?? null) === $scriptName);

            if ($leftover !== null) {
                $client->query((new Query('/system/script/remove'))->equal('numbers', $leftover['.id']))->read(false);
            }

            $addRaw = $client->query(
                (new Query('/system/script/add'))
                    ->equal('name', $scriptName)
                    ->equal('policy', $this->provisioning->scriptObjectPolicy())
                    ->equal('source', $scriptContent)
            )->read(false);

            if ($trapMessage = self::extractTrapMessage($addRaw)) {
                throw new \RuntimeException('Could not upload the script: '.$trapMessage);
            }

            $steps[] = ['label' => 'Upload Fresh Infrastructure Script', 'success' => true, 'error' => null];

            $uploaded = collect($client->query(new Query('/system/script/print'))->read())
                ->first(fn ($row) => is_array($row) && ($row['name'] ?? null) === $scriptName);

            if ($uploaded === null) {
                throw new \RuntimeException('Script was uploaded but could not be found afterward to run it.');
            }

            // Confirmed live 2026-10-15, via the router's own Tab-completion
            // ("/system script run" + Tab showed "number:", not "numbers:"):
            // unlike /add, /remove, /enable, /disable -- generic bulk-selector
            // verbs every other object type's CRUD commands in this file use
            // "numbers=" for -- /system script's own "run" action is a
            // distinct, non-generic command that takes a singular "number="
            // parameter instead. Easy to miss since every other usage of this
            // exact pattern in this file really is "numbers".
            $runRaw = $client->query((new Query('/system/script/run'))->equal('number', $uploaded['.id']))->read(false);

            if ($trapMessage = self::extractTrapMessage($runRaw)) {
                throw new \RuntimeException('The script ran but reported an error: '.$trapMessage);
            }

            $steps[] = ['label' => 'Run Fresh Infrastructure Script', 'success' => true, 'error' => null];

            $client->query((new Query('/system/script/remove'))->equal('numbers', $uploaded['.id']))->read(false);

            return ['success' => true, 'steps' => $steps];
        } catch (\Throwable $e) {
            $steps[] = ['label' => 'Push Fresh Infrastructure Script', 'success' => false, 'error' => $e->getMessage()];

            return ['success' => false, 'steps' => $steps];
        }
    }

    /**
     * Super-admin-only "write" console action (2026-12-11), the sibling of
     * runReadOnlyCommand() above -- that one is deliberately restricted to
     * plain `print` commands, with no way to add/set/remove anything, which
     * covers routine inspection but leaves genuine ad hoc fixes/diagnostics
     * (confirmed needed repeatedly this same debugging session -- forcing
     * hw=no on a bridge port, moving a misordered firewall rule) with no
     * path except SSH-ing into the VPS and hand-writing a Tinker script
     * against RouterOsConnectionService directly. Reuses the exact same
     * upload-run-remove temporary `/system/script` mechanism
     * pushFreshInfrastructureScript() already uses (and the same, already
     * live-confirmed scriptObjectPolicy()) rather than writing a second
     * CLI-to-API parser capable of handling add/set/remove's own syntax --
     * this runs the admin's own RouterOS script text exactly as the
     * terminal would, with no per-command allow-list to maintain or get
     * wrong. Deliberately offers no read-back of `print` output here (the
     * router's own response to `/system/script/run` is just success/trap,
     * never the printed rows a script's own `print` commands would show on
     * an interactive terminal) -- this is for WRITE actions specifically;
     * runReadOnlyCommand() already covers reading data back. Safe to expose
     * this broadly within this app's own trust model: RouterConsole (the
     * only caller) is already gated to super_admin via
     * RouterController::show() itself, and the API user's own RouterOS
     * policy already grants write/sensitive/etc, so this adds no new
     * RouterOS-level privilege -- only a UI path to something the app's own
     * API user could already do.
     */
    public function runAdHocScript(Router $router, string $scriptText): array
    {
        if (! $this->isConfigured($router)) {
            return ['success' => false, 'error' => 'RouterOS API credentials not generated yet.'];
        }

        if (trim($scriptText) === '') {
            return ['success' => false, 'error' => 'Nothing to run.'];
        }

        try {
            $client = $this->client($router, 15);
        } catch (\Throwable $e) {
            return ['success' => false, 'error' => $e->getMessage()];
        }

        $scriptName = self::ADHOC_CONSOLE_SCRIPT_NAME;

        try {
            $leftover = collect($client->query(new Query('/system/script/print'))->read())
                ->first(fn ($row) => is_array($row) && ($row['name'] ?? null) === $scriptName);

            if ($leftover !== null) {
                $client->query((new Query('/system/script/remove'))->equal('numbers', $leftover['.id']))->read(false);
            }

            $addRaw = $client->query(
                (new Query('/system/script/add'))
                    ->equal('name', $scriptName)
                    ->equal('policy', $this->provisioning->scriptObjectPolicy())
                    ->equal('source', $scriptText)
            )->read(false);

            if ($trapMessage = self::extractTrapMessage($addRaw)) {
                return ['success' => false, 'error' => 'Could not upload the script: '.$trapMessage];
            }

            $uploaded = collect($client->query(new Query('/system/script/print'))->read())
                ->first(fn ($row) => is_array($row) && ($row['name'] ?? null) === $scriptName);

            if ($uploaded === null) {
                return ['success' => false, 'error' => 'Script was uploaded but could not be found afterward to run it.'];
            }

            $runRaw = $client->query((new Query('/system/script/run'))->equal('number', $uploaded['.id']))->read(false);
            $trapMessage = self::extractTrapMessage($runRaw);

            $client->query((new Query('/system/script/remove'))->equal('numbers', $uploaded['.id']))->read(false);

            if ($trapMessage) {
                return ['success' => false, 'error' => 'The script ran but reported an error: '.$trapMessage];
            }

            return ['success' => true, 'error' => null];
        } catch (\Throwable $e) {
            return ['success' => false, 'error' => $e->getMessage()];
        }
    }

    /**
     * Confirmed live 2026-12-08, twice, on two separate freshly-reset
     * routers: RouterOS ships every physical Ethernet port (and the
     * built-in wifi radio, when the board has one) as a member of its
     * own factory-default bridge out of the box -- literally named
     * "bridge", every row tagged comment=defconf. generateFreshInfrastructureScript()'s
     * own bridge-lan creation tries to claim exactly the ports this
     * router's provisioning_settings actually need (the trunk/pi ports,
     * any extra access ports, and the built-in wifi radio when enabled)
     * -- RouterOS refuses to add a port to a second bridge while it's
     * still a member of the first one ("failure: device already added
     * as bridge port"), and /system/script/run aborts the ENTIRE rest
     * of the script the first time that happens, leaving everything
     * after that point (VLANs, the customer-facing hotspot server,
     * wireless SSIDs) never created. Pasting the script by hand hits
     * the exact same wall -- this isn't an API-only gap.
     *
     * Scoped deliberately narrow and safe: only ever removes a port
     * from the LITERAL factory bridge (named "bridge", tagged defconf)
     * when it's one of this router's OWN target ports -- never touches
     * an admin's own unrelated bridge/port setup, and never touches a
     * port that's already correctly in bridge-lan or any other bridge.
     * Best-effort: a router with no factory bridge at all (already
     * provisioned once, or hardware that never shipped with one) simply
     * has nothing to clear, same as this file's other idempotent
     * "ensure" helpers.
     *
     * @return list<string> the interface names actually cleared, for the step's own error/info message
     */
    private function clearFactoryBridgePortCollisions(Client $client, Router $router): array
    {
        $profile = (string) ($router->provisioning_settings['profile'] ?? 'starlink_plaza');
        $settings = $this->provisioning->provisioningSettings($router, $profile);

        $targetPorts = collect(array_merge(
            [$settings['trunk_port'] ?? null, $settings['pi_port'] ?? null],
            self::csvToInterfaceList($settings['extra_trunk_ports'] ?? ''),
            self::csvToInterfaceList($settings['extra_mgmt_ports'] ?? ''),
            self::csvToInterfaceList($settings['extra_hotspot_ports'] ?? ''),
            self::csvToInterfaceList($settings['extra_staff_ports'] ?? ''),
            self::csvToInterfaceList($settings['extra_pos_ports'] ?? ''),
            self::csvToInterfaceList($settings['extra_pppoe_ports'] ?? ''),
            self::csvToInterfaceList($settings['extra_lan_ports'] ?? ''),
            ($settings['enable_builtin_wifi'] ?? false) ? [$settings['builtin_wifi_interface'] ?? null] : [],
        ))->filter()->unique()->values()->all();

        if ($targetPorts === []) {
            return [];
        }

        $rows = $client->query(new Query('/interface/bridge/port/print'))->read();
        $matches = self::planFactoryBridgePortCollisions($rows, $targetPorts);

        if ($matches === []) {
            return [];
        }

        $client->query((new Query('/interface/bridge/port/remove'))->equal('numbers', implode(',', array_keys($matches))))->read();

        return array_values($matches);
    }

    /**
     * Pure decision half of clearFactoryBridgePortCollisions() -- no live
     * connection, so this is the part that's actually unit-testable (this
     * file has no mocking infrastructure for a RouterOS API success
     * response, matching every other live-API method's honest test-
     * coverage limitation elsewhere in this codebase).
     *
     * @param  array<int,mixed>  $rows  raw /interface/bridge/port/print rows
     * @param  list<string>  $targetPorts
     * @return array<string,string> RouterOS .id => interface name, for every row to remove
     */
    public static function planFactoryBridgePortCollisions(array $rows, array $targetPorts): array
    {
        return collect($rows)
            ->filter(fn ($row) => is_array($row)
                && filled($row['.id'] ?? null)
                && ($row['bridge'] ?? null) === 'bridge'
                && ($row['comment'] ?? null) === 'defconf'
                && in_array($row['interface'] ?? null, $targetPorts, true))
            // pluck('interface', '.id') would misparse the leading dot as
            // dot-notation nesting and collapse every row onto one key --
            // confirmed live by this method's own test suite -- so this
            // builds the map by hand instead.
            ->mapWithKeys(fn (array $row): array => [$row['.id'] => $row['interface']])
            ->all();
    }

    /**
     * @return list<string>
     */
    private static function csvToInterfaceList(string $csv): array
    {
        return collect(explode(',', $csv))
            ->map(fn (string $piece): string => trim($piece))
            ->filter(fn (string $piece): bool => $piece !== '')
            ->values()
            ->all();
    }

    /**
     * Every directory RouterOS's own file storage actually has, so an admin
     * can see the real layout of a router instead of guessing whether
     * pushHotspotLoginPage()'s default (DEFAULT_HOTSPOT_DIRECTORY) is
     * correct for THIS router -- see the caveat on that constant. `/file
     * print` already covers whatever storage the router has (just "flash"
     * on most boards); this only keeps entries RouterOS itself reports as
     * type=directory, not individual files.
     *
     * @return array{success: bool, directories?: list<string>, error?: string}
     */
    public function listHotspotDirectories(Router $router): array
    {
        if (! $this->isConfigured($router)) {
            return ['success' => false, 'error' => 'RouterOS API credentials not generated yet.'];
        }

        try {
            $response = $this->client($router)->query(new Query('/file/print'))->read();

            return ['success' => true, 'directories' => self::mapDirectoryRows($response)];
        } catch (\Throwable $e) {
            return ['success' => false, 'error' => $e->getMessage()];
        }
    }

    /**
     * Pure row-mapping logic pulled out of listHotspotDirectories() so it
     * can be unit tested without a live RouterOS connection.
     *
     * @param  list<array<string,mixed>>  $rows
     * @return list<string>
     */
    public static function mapDirectoryRows(array $rows): array
    {
        return collect($rows)
            ->filter(fn ($row) => is_array($row) && ($row['type'] ?? null) === 'directory' && filled($row['name'] ?? null))
            ->map(fn (array $row): string => (string) $row['name'])
            ->sort()
            ->values()
            ->all();
    }

    /**
     * Pushes only the walled-garden allow-list live: the portal host, the shop's
     * *currently active* payment gateway's hosted-checkout domain(s), and Cloudflare.
     * For HTTPS destinations RouterOS can't inject the captive portal's login
     * redirect (it can't rewrite an encrypted response), so a host that isn't
     * allow-listed gets its connection reset outright rather than redirected --
     * this is what makes checkout unreachable after switching gateways until the
     * new gateway's host is added. Safe and cheap to re-run any time the shop's
     * gateway changes -- lists the router's current walled-garden entries first
     * and only sends `/add` for hosts that aren't already there, instead of
     * unconditionally re-adding (and duplicating, since RouterOS doesn't dedupe
     * dst-host on its own) every entry on every call. Reused as-is by
     * `provisionHotspot()` rather than duplicated.
     *
     * @return array{success: bool, steps: list<array{label: string, success: bool, error: ?string}>}
     */
    public function syncWalledGarden(Router $router): array
    {
        if (! $this->isConfigured($router)) {
            return [
                'success' => false,
                'steps' => [['label' => 'RouterOS API credentials', 'success' => false, 'error' => 'No RouterOS API credentials generated for this router yet.']],
            ];
        }

        $portalUrl = $this->provisioning->portalUrl();
        $portalHost = parse_url($portalUrl, PHP_URL_HOST) ?: config('services.mikrotik.hotspot_dns_name');

        $entries = ['Add walled-garden entry (portal)' => (string) $portalHost];

        foreach (PaymentGatewayCatalog::walledGardenHosts($router->shop?->paymentGateway()) as $host) {
            $entries['Add walled-garden entry ('.$host.')'] = $host;
        }

        $entries['Add walled-garden entry (*.cloudflare.com)'] = '*.cloudflare.com';
        $entries['Add walled-garden entry (wa.me)'] = 'wa.me';
        $entries['Add walled-garden entry (*.wa.me)'] = '*.wa.me';

        $existingHosts = $this->existingWalledGardenHosts($router);
        $missingEntries = self::missingWalledGardenEntries($entries, $existingHosts);

        $queries = collect($missingEntries)->map(
            fn (string $host): Query => (new Query('/ip/hotspot/walled-garden/add'))->equal('dst-host', $host)->equal('action', 'allow')
        )->all();

        $added = $queries === [] ? ['success' => true, 'steps' => []] : $this->runSteps($router, $queries);
        $addedByLabel = collect($added['steps'])->keyBy('label');

        $steps = [];
        foreach ($entries as $label => $host) {
            $steps[] = array_key_exists($label, $missingEntries)
                ? $addedByLabel[$label]
                : ['label' => $label, 'success' => true, 'error' => 'Already present on the router, skipped.'];
        }

        return ['success' => $added['success'], 'steps' => $steps];
    }

    /**
     * Which of `$entries` (label => dst-host) still need a live `/add` --
     * pure filtering logic pulled out of syncWalledGarden() so it can be
     * unit tested without a live RouterOS connection.
     *
     * @param  array<string,string>  $entries
     * @param  list<string>  $existingHosts
     * @return array<string,string>
     */
    public static function missingWalledGardenEntries(array $entries, array $existingHosts): array
    {
        return array_filter($entries, fn (string $host): bool => ! in_array($host, $existingHosts, true));
    }

    /**
     * The dst-host values already on the router's walled garden, so
     * syncWalledGarden() can skip re-adding ones that are already there.
     * Falls back to an empty list -- meaning every entry gets attempted, the
     * same behavior as before this existed -- if the router can't be reached
     * to list them; a failed listing shouldn't block the sync itself.
     *
     * @return list<string>
     */
    private function existingWalledGardenHosts(Router $router): array
    {
        try {
            $rows = $this->client($router, 8)->query(new Query('/ip/hotspot/walled-garden/print'))->read();

            return collect($rows)
                ->filter(fn ($row) => is_array($row) && filled($row['dst-host'] ?? null))
                ->map(fn (array $row): string => (string) $row['dst-host'])
                ->values()
                ->all();
        } catch (\Throwable) {
            return [];
        }
    }

    /**
     * Read-only snapshot for the network documentation's live check
     * (App\Support\RouterNetworkDocumentation::compare()): ethernet ports,
     * bridge ports, the bridge VLAN table, VLAN interfaces, IP addresses
     * and DHCP servers. Never writes anything.
     *
     * @return array{success: bool, error: ?string, ethernet: list<array>, bridge_ports: list<array>, bridge_vlans: list<array>, vlans: list<array>, addresses: list<array>, dhcp_servers: list<array>}
     */
    public function networkSnapshot(Router $router): array
    {
        $empty = ['ethernet' => [], 'bridge_ports' => [], 'bridge_vlans' => [], 'vlans' => [], 'addresses' => [], 'dhcp_servers' => []];

        if (! $this->isConfigured($router)) {
            return ['success' => false, 'error' => 'No RouterOS API credentials generated for this router yet.', ...$empty];
        }

        try {
            $client = $this->client($router, 8);

            $read = fn (string $path): array => array_values(array_filter(
                (array) $client->query(new Query($path))->read(),
                fn ($row): bool => is_array($row)
            ));

            return [
                'success' => true,
                'error' => null,
                'ethernet' => $read('/interface/ethernet/print'),
                'bridge_ports' => $read('/interface/bridge/port/print'),
                'bridge_vlans' => $read('/interface/bridge/vlan/print'),
                'vlans' => $read('/interface/vlan/print'),
                'addresses' => $read('/ip/address/print'),
                'dhcp_servers' => $read('/ip/dhcp-server/print'),
            ];
        } catch (\Throwable $e) {
            return ['success' => false, 'error' => $e->getMessage(), ...$empty];
        }
    }

    /**
     * Phase 3 of the router-wizard request (2026-10-15), scoped deliberately
     * narrow after a real live incident: manually removing/re-adding a
     * bridge port on a board with hardware switch-chip offload silently
     * corrupted static `/interface bridge vlan` rows into empty dynamic
     * placeholders. This is the first live-API method in this whole
     * codebase to ever touch `/interface bridge port` or
     * `/interface bridge vlan` at all -- every other bridge/VLAN object is
     * only ever created via generated script text, pasted by hand or
     * uploaded once via pushFreshInfrastructureScript()'s non-idempotent
     * "run the whole script" mechanism. Every other live-reconciliation
     * method in this file (syncRadiusClients(), syncWalledGarden(),
     * ensurePosInfrastructure() and its Staff/PPPoE siblings) deliberately
     * stops short of bridge-vlan for exactly this reason -- their own
     * docblocks say a bridge-vlan row "can't be reduced to a single 'does
     * this exist' check... reconciling that safely over the API is a
     * meaningfully larger effort, deferred."
     *
     * Scoped to the one concrete gap Phase 2's multi-trunk-port feature
     * actually created, and strictly additive -- never removes anything:
     * (1) adds a configured trunk port as a bridge-lan member with the same
     * admit-only-vlan-tagged lockdown the script generator always uses, if
     * it isn't a member yet; (2) appends a missing trunk port onto an
     * already-existing VLAN row's `tagged=` list, preserving every member
     * already there. A VLAN with no existing row at all is reported under
     * `skipped_vlans`, never created here -- matches
     * ensurePosInfrastructure()'s own documented boundary (a brand-new row
     * needs its full tagged+untagged member set decided correctly, not just
     * trunk ports). `drift` is a read-only report of live config that no
     * longer matches current settings -- surfaced to the admin, never
     * auto-removed; cleaning up a stale entry stays a manual Winbox/console
     * action, since this app has no reliable way yet to tell "genuinely
     * orphaned" apart from "an admin's own unrelated config" on this
     * RouterOS menu -- this is the direct lesson of the incident that
     * motivated this whole feature.
     *
     * Runs its own fresh, live switch-chip check first and refuses outright
     * (zero write attempts) if any configured trunk port reports a hardware
     * `switch` property -- never trusts a stale/never-run "Detect from live
     * router" wizard result, since that's a separate, point-in-time action
     * that may never have been clicked for this router.
     *
     * Not yet confirmed against real hardware -- matching this codebase's
     * honesty pattern for every other freshly-added RouterOS interaction.
     * Try this first on a non-switch-chip test router before trusting it on
     * a live customer-facing one.
     *
     * @return array{success: bool, steps: list<array{label: string, success: bool, error: ?string}>, skipped_vlans: list<string>, drift: array{orphaned_bridge_ports: list<string>, orphaned_vlan_tags: array<string,list<string>>}}
     */
    public function syncTrunkPorts(Router $router): array
    {
        $emptyDrift = ['orphaned_bridge_ports' => [], 'orphaned_vlan_tags' => []];

        if (! $this->isConfigured($router)) {
            return [
                'success' => false,
                'steps' => [['label' => 'Sync trunk ports', 'success' => false, 'error' => 'No RouterOS API credentials generated for this router yet.']],
                'skipped_vlans' => [],
                'drift' => $emptyDrift,
            ];
        }

        $settings = $this->provisioning->provisioningSettings($router, (string) (((array) $router->provisioning_settings)['profile'] ?? 'starlink_plaza'));

        // 2026-12-13: skip_vlan_trunk means this router has no trunk port
        // at all by design -- deliberately a clean no-op rather than
        // letting "zero desired trunk ports" fall through the normal
        // reconciliation below, which could otherwise read as "remove
        // whatever's physically still there." A router might still be
        // physically wired as a trunk from before the toggle was flipped
        // on and simply hasn't had its script re-pasted yet; this method
        // should never be the thing that rips that out live.
        if ($settings['skip_vlan_trunk'] ?? false) {
            return [
                'success' => true,
                'steps' => [['label' => 'Sync trunk ports', 'success' => true, 'error' => 'VLAN trunk is disabled for this router (dedicated access ports/Wi-Fi only) -- nothing to sync.']],
                'skipped_vlans' => [],
                'drift' => $emptyDrift,
            ];
        }

        $desiredTrunkPorts = collect(explode(',', $this->provisioning->trunkPortsCsv($settings)))
            ->map(fn (string $port): string => trim($port))
            ->filter(fn (string $port): bool => $port !== '')
            ->values()
            ->all();

        $lanBridgeName = 'bridge-lan';

        try {
            $client = $this->client($router, 8);
        } catch (\Throwable $e) {
            return [
                'success' => false,
                'steps' => [['label' => 'Sync trunk ports', 'success' => false, 'error' => $e->getMessage()]],
                'skipped_vlans' => [],
                'drift' => $emptyDrift,
            ];
        }

        $ethernetPorts = self::mapEthernetRows($client->query(new Query('/interface/ethernet/print'))->read());
        $switchChipTrunkPort = collect($ethernetPorts)
            ->first(fn (array $port): bool => in_array($port['name'], $desiredTrunkPorts, true) && $port['has_switch']);

        if ($switchChipTrunkPort !== null) {
            return [
                'success' => false,
                'steps' => [['label' => 'Sync trunk ports', 'success' => false, 'error' => 'This board offloads VLAN filtering to a hardware switch chip ('.$switchChipTrunkPort['name'].') -- use a fresh script paste instead of live trunk-port sync on this router.']],
                'skipped_vlans' => [],
                'drift' => $emptyDrift,
            ];
        }

        $existingBridgePorts = $client->query(new Query('/interface/bridge/port/print'))->read();
        $existingBridgeVlanRows = $client->query(new Query('/interface/bridge/vlan/print'))->read();

        $desiredVlanIds = array_values(array_filter([
            $settings['mgmt_vlan'],
            $settings['hotspot_vlan'],
            $settings['enable_staff'] ? $settings['staff_vlan'] : null,
            $settings['enable_pos'] ? $settings['pos_vlan'] : null,
            $settings['enable_pppoe'] ? $settings['pppoe_vlan'] : null,
        ]));

        $plan = self::planTrunkPortChanges($desiredTrunkPorts, $lanBridgeName, $existingBridgePorts, $desiredVlanIds, $existingBridgeVlanRows);

        $steps = [];

        foreach ($plan['add_bridge_ports'] as $label => $interface) {
            $steps[$label] = (new Query('/interface/bridge/port/add'))
                ->equal('bridge', $lanBridgeName)
                ->equal('interface', $interface)
                ->equal('frame-types', 'admit-only-vlan-tagged');
        }

        foreach ($plan['add_vlan_tags'] as $label => $change) {
            $steps[$label] = (new Query('/interface/bridge/vlan/set'))
                ->equal('numbers', $change['row_id'])
                ->equal('tagged', $change['tagged']);
        }

        $result = $steps === [] ? ['success' => true, 'steps' => []] : $this->runSteps($router, $steps);

        return [
            'success' => $result['success'],
            'steps' => $result['steps'],
            'skipped_vlans' => $plan['skipped_vlans'],
            'drift' => $plan['drift'],
        ];
    }

    /**
     * Pure diff logic for syncTrunkPorts() -- unit-testable without a live
     * RouterOS connection, mirroring planRadiusClientChanges()'s shape.
     * Only ever computes additions (new bridge-port membership, appended
     * VLAN tags) -- never a removal, by design, per syncTrunkPorts()'s own
     * docblock. `drift`/`skipped_vlans` are reporting only -- nothing here
     * ever produces a step to "fix" them.
     *
     * RouterOS also surfaces dynamic placeholder bridge-vlan rows (e.g.
     * "added by pvid"/"added by vlan on bridge") that aren't real, settable
     * static entries -- rows reporting a truthy `dynamic` property are
     * excluded from matching, since the live incident this whole feature
     * exists to avoid repeating involved exactly this kind of row silently
     * standing in for a real one. This exclusion is a best-effort guard
     * based on documented RouterOS behavior, not yet confirmed live.
     *
     * "Orphaned" bridge ports are scoped to members whose `frame-types` is
     * the same `admit-only-vlan-tagged` lockdown this app's own trunk ports
     * always carry -- not every bridge-lan member, which would otherwise
     * spuriously flag legitimate non-trunk members (a Pi/management port, a
     * virtual Wi-Fi SSID interface, an extra untagged access port) as if
     * they were a stale trunk port.
     *
     * @param  list<string>  $desiredTrunkPorts
     * @param  list<array<string,mixed>>  $existingBridgePorts  rows from /interface/bridge/port/print
     * @param  list<int|string>  $desiredVlanIds  only the VLAN IDs this router currently has enabled
     * @param  list<array<string,mixed>>  $existingBridgeVlanRows  rows from /interface/bridge/vlan/print
     * @return array{
     *     add_bridge_ports: array<string,string>,
     *     add_vlan_tags: array<string,array{row_id:string,tagged:string}>,
     *     skipped_vlans: list<string>,
     *     drift: array{orphaned_bridge_ports: list<string>, orphaned_vlan_tags: array<string,list<string>>},
     * }
     */
    public static function planTrunkPortChanges(
        array $desiredTrunkPorts,
        string $lanBridgeName,
        array $existingBridgePorts,
        array $desiredVlanIds,
        array $existingBridgeVlanRows,
    ): array {
        $desiredTrunkPorts = array_values(array_unique(array_filter($desiredTrunkPorts, fn (string $port): bool => $port !== '')));

        $bridgePortRows = collect($existingBridgePorts)
            ->filter(fn ($row): bool => is_array($row) && ($row['bridge'] ?? null) === $lanBridgeName);

        $bridgeMemberInterfaces = $bridgePortRows
            ->pluck('interface')
            ->map(fn ($name): string => (string) $name)
            ->all();

        $addBridgePorts = [];
        foreach ($desiredTrunkPorts as $port) {
            if (! in_array($port, $bridgeMemberInterfaces, true)) {
                $addBridgePorts['Add bridge port ('.$port.')'] = $port;
            }
        }

        $trunkLikeMembers = $bridgePortRows
            ->filter(fn ($row): bool => ($row['frame-types'] ?? null) === 'admit-only-vlan-tagged')
            ->pluck('interface')
            ->map(fn ($name): string => (string) $name)
            ->all();

        $staticVlanRows = collect($existingBridgeVlanRows)
            ->filter(fn ($row): bool => is_array($row)
                && ($row['bridge'] ?? null) === $lanBridgeName
                && ! in_array(strtolower((string) ($row['dynamic'] ?? '')), ['yes', 'true', '1'], true));

        $addVlanTags = [];
        $skippedVlans = [];
        $orphanedVlanTags = [];

        foreach ($desiredVlanIds as $vlanId) {
            $vlanId = (string) $vlanId;
            $row = $staticVlanRows->first(fn ($row): bool => (string) ($row['vlan-ids'] ?? '') === $vlanId);

            if ($row === null) {
                $skippedVlans[] = $vlanId;

                continue;
            }

            $existingTagged = collect(explode(',', (string) ($row['tagged'] ?? '')))
                ->map(fn (string $piece): string => trim($piece))
                ->filter(fn (string $piece): bool => $piece !== '')
                ->values();

            $missingTags = collect($desiredTrunkPorts)
                ->reject(fn (string $port): bool => $existingTagged->contains($port))
                ->values();

            if ($missingTags->isNotEmpty()) {
                $addVlanTags['Add VLAN '.$vlanId.' tag ('.$missingTags->implode(',').')'] = [
                    'row_id' => (string) ($row['.id'] ?? ''),
                    'tagged' => $existingTagged->merge($missingTags)->implode(','),
                ];
            }

            $orphaned = $existingTagged
                ->reject(fn (string $member): bool => $member === $lanBridgeName || in_array($member, $desiredTrunkPorts, true))
                ->values()
                ->all();

            if ($orphaned !== []) {
                $orphanedVlanTags[$vlanId] = $orphaned;
            }
        }

        $orphanedBridgePorts = collect($trunkLikeMembers)
            ->reject(fn (string $interface): bool => in_array($interface, $desiredTrunkPorts, true))
            ->values()
            ->all();

        return [
            'add_bridge_ports' => $addBridgePorts,
            'add_vlan_tags' => $addVlanTags,
            'skipped_vlans' => $skippedVlans,
            'drift' => [
                'orphaned_bridge_ports' => $orphanedBridgePorts,
                'orphaned_vlan_tags' => $orphanedVlanTags,
            ],
        ];
    }

    /**
     * Pushes the PPPoE/RADIUS side of `MikroTikProvisioningService::generatePppoeScript()`
     * live over the API. See provisionHotspot() for the per-step failure model.
     *
     * Confirmed live 2026-09-23, following a direct request to bring this up
     * to the same standard POS/Staff already got: `$pppoeInterface`'s default
     * was a stale `'bridge1'` placeholder -- the script generator switched to
     * the fixed `'vlan-pppoe'` interface days earlier, but neither caller of
     * this method (`RouterController::provisionPppoe()`,
     * `RouterAutoProvisioningService::provisionRouter()`) ever passed an
     * override, so every live PPPoE push (including every scheduled
     * auto-provisioning retry) had actually been binding the PPPoE server to
     * `bridge1` this whole time, silently disagreeing with the script.
     * `ensurePppoeInfrastructure()` (mirroring `ensureStaffInfrastructure()`/
     * `ensurePosInfrastructure()`) now also creates the VLAN/IP/pool live,
     * the same self-sufficiency fix already applied to those two, and the
     * profile/server steps below were also quietly never idempotent (plain
     * `/add`, no existing-row check) -- confirmed the same class of bug
     * `existingHotspotProfileId()` fixed for the customer hotspot profile,
     * just never hit here since this method was effectively binding the
     * wrong interface the whole time and presumably never actually
     * succeeded enough times in a row to expose it.
     *
     * @return array{success: bool, steps: list<array{label: string, success: bool, error: ?string}>}
     */
    public function provisionPppoe(Router $router, string $pppoeInterface = 'vlan-pppoe'): array
    {
        if (! $this->isConfigured($router)) {
            return [
                'success' => false,
                'steps' => [['label' => 'RouterOS API credentials', 'success' => false, 'error' => 'No RouterOS API credentials generated for this router yet.']],
            ];
        }

        $infraResult = $this->ensurePppoeInfrastructure($router, $pppoeInterface);
        $apiRestrictionResult = $this->syncApiServiceRestriction($router);
        $managementRestrictionResult = $this->syncManagementServiceRestriction($router);
        $radiusResult = $this->syncRadiusClients($router, 'hotspot,ppp');
        $zeroTierResult = $this->syncZeroTierNetworkMembership($router);

        $aaaResult = $this->runSteps($router, [
            'Enable RADIUS for PPP' => (new Query('/ppp/aaa/set'))
                ->equal('use-radius', 'yes')
                ->equal('accounting', 'yes')
                ->equal('interim-update', '5m'),
        ]);

        $profileServerStep = $this->applyPppoeProfileAndServer($router, $pppoeInterface);

        return [
            'success' => $infraResult['success'] && $apiRestrictionResult['success'] && $managementRestrictionResult['success'] && $radiusResult['success']
                && $zeroTierResult['success'] && $aaaResult['success'] && $profileServerStep['success'],
            'steps' => array_merge(
                $infraResult['steps'],
                $apiRestrictionResult['steps'],
                $managementRestrictionResult['steps'],
                $radiusResult['steps'],
                $zeroTierResult['steps'],
                $aaaResult['steps'],
                [$profileServerStep],
            ),
        ];
    }

    /**
     * Mirrors ensureStaffInfrastructure()/ensurePosInfrastructure() -- see
     * their own docblocks for the reasoning. Deliberately scoped to the
     * VLAN/IP/pool only, no DHCP server/network: PPP assigns each
     * subscriber's address itself via IPCP (bound to the profile's
     * `remote-address=` in applyPppoeProfileAndServer() below), not DHCP,
     * so `pool-pppoe` (a real `/ip pool`) is the actual "DHCP equivalent"
     * here and there's no `/ip dhcp-server`/network to ensure at all.
     *
     * Only runs for the app's own fixed `'vlan-pppoe'` interface name --
     * if a caller has overridden $pppoeInterface to something else (a
     * router not using this app's own VLAN scheme), this assumes that
     * infrastructure already exists some other way and does nothing,
     * matching generatePppoeScript()'s own "retype the interface" escape
     * hatch for the paste-by-hand path.
     *
     * @return array{success: bool, steps: list<array{label: string, success: bool, error: ?string}>}
     */
    private function ensurePppoeInfrastructure(Router $router, string $pppoeInterface): array
    {
        if ($pppoeInterface !== 'vlan-pppoe') {
            return ['success' => true, 'steps' => []];
        }

        $settings = $this->provisioning->provisioningSettings($router, (string) (((array) $router->provisioning_settings)['profile'] ?? 'starlink_plaza'));

        $pppoeVlan = (string) $settings['pppoe_vlan'];
        $pppoeGateway = (string) $settings['pppoe_gateway'];
        $pppoePool = (string) $settings['pppoe_pool'];

        try {
            $client = $this->client($router, 8);
        } catch (\Throwable $e) {
            return [
                'success' => false,
                'steps' => [['label' => 'Check PPPoE VLAN infrastructure', 'success' => false, 'error' => $e->getMessage()]],
            ];
        }

        $steps = [];

        $vlanExists = collect($client->query(new Query('/interface/vlan/print'))->read())
            ->contains(fn ($row) => is_array($row) && ($row['name'] ?? null) === 'vlan-pppoe');

        if (! $vlanExists) {
            $steps['Create PPPoE VLAN interface'] = (new Query('/interface/vlan/add'))
                ->equal('interface', 'bridge-lan')
                ->equal('name', 'vlan-pppoe')
                ->equal('vlan-id', $pppoeVlan);
        }

        $addressExists = collect($client->query(new Query('/ip/address/print'))->read())
            ->contains(fn ($row) => is_array($row) && ($row['interface'] ?? null) === 'vlan-pppoe');

        if (! $addressExists) {
            $steps['Create PPPoE VLAN IP address'] = (new Query('/ip/address/add'))
                ->equal('address', $pppoeGateway)
                ->equal('interface', 'vlan-pppoe');
        }

        $poolExists = collect($client->query(new Query('/ip/pool/print'))->read())
            ->contains(fn ($row) => is_array($row) && ($row['name'] ?? null) === 'pool-pppoe');

        if (! $poolExists) {
            $steps['Create PPPoE address pool'] = (new Query('/ip/pool/add'))
                ->equal('name', 'pool-pppoe')
                ->equal('ranges', $pppoePool);
        }

        if ($steps === []) {
            return ['success' => true, 'steps' => []];
        }

        return $this->runSteps($router, $steps);
    }

    /**
     * The bare (no CIDR suffix) gateway IP `applyPppoeProfileAndServer()`
     * should bind `mms-pppoe-profile`'s `local-address=` to -- RouterOS
     * requires an actual address or `/ip pool` name there, never an
     * interface name. Only has an answer for the app's own default
     * `vlan-pppoe` interface, whose gateway is this router's own
     * `pppoe_gateway` setting (the same one `ensurePppoeInfrastructure()`
     * uses to address that VLAN); returns null for a caller-overridden
     * custom interface, since this app has no way to know its real gateway.
     */
    private function pppoeLocalAddress(Router $router, string $pppoeInterface): ?string
    {
        if ($pppoeInterface !== 'vlan-pppoe') {
            return null;
        }

        $settings = $this->provisioning->provisioningSettings($router, (string) (((array) $router->provisioning_settings)['profile'] ?? 'starlink_plaza'));

        return (string) str((string) $settings['pppoe_gateway'])->before('/');
    }

    /**
     * Idempotent add-or-set of both the PPPoE PPP profile and server object
     * -- confirmed via the same reasoning as `existingHotspotProfileId()`'s
     * own docblock that a plain `/add` would fail every provisioning
     * attempt after the first with "already exists". Safe to create rather
     * than just re-point (unlike `applyHotspotProfile()` for the customer
     * hotspot): both `mms-pppoe-profile` and this server's binding to
     * `$pppoeInterface` are fixed, app-owned names/values, never a
     * router-specific choice from a manual setup elsewhere.
     *
     * `local-address=` was `$pppoeInterface` (the interface name) until
     * confirmed live 2026-09-26 that RouterOS's `local-address` property
     * only accepts an IP address or an `/ip pool` name -- it rejected an
     * interface name outright with "input does not match any value of
     * pool" / "invalid value for argument address", which also cascaded
     * into the `/interface/pppoe-server/server` step failing with "input
     * does not match any value of default-profile" since the profile it
     * references was never actually created. Fixed via `pppoeLocalAddress()`
     * below, which only has a real answer for the app's own default
     * `vlan-pppoe` interface (the same `pppoe_gateway` setting
     * `ensurePppoeInfrastructure()` already reads to address that VLAN) --
     * for a caller-overridden custom interface, this app has no way to know
     * the correct gateway, so `local-address` is simply omitted rather than
     * guessed, the same "assume the admin manages this another way" stance
     * `ensurePppoeInfrastructure()`'s own no-op already takes for that case.
     *
     * @return array{label: string, success: bool, error: ?string}
     */
    private function applyPppoeProfileAndServer(Router $router, string $pppoeInterface): array
    {
        $label = 'Apply PPPoE profile and server';
        $localAddress = $this->pppoeLocalAddress($router, $pppoeInterface);

        try {
            $client = $this->client($router, 8);

            $existingProfileId = collect($client->query(new Query('/ppp/profile/print'))->read())
                ->first(fn ($row) => is_array($row) && ($row['name'] ?? null) === 'mms-pppoe-profile')['.id'] ?? null;

            $profileQuery = $existingProfileId !== null
                ? (new Query('/ppp/profile/set'))
                    ->equal('numbers', $existingProfileId)
                    ->equal('only-one', 'yes')
                    ->equal('change-tcp-mss', 'yes')
                    ->equal('remote-address', 'pool-pppoe')
                : (new Query('/ppp/profile/add'))
                    ->equal('name', 'mms-pppoe-profile')
                    ->equal('only-one', 'yes')
                    ->equal('change-tcp-mss', 'yes')
                    ->equal('remote-address', 'pool-pppoe');

            if ($localAddress !== null) {
                $profileQuery->equal('local-address', $localAddress);
            }

            $raw = $client->query($profileQuery)->read(false);

            if ($trapMessage = self::extractTrapMessage($raw)) {
                throw new \RuntimeException($trapMessage);
            }

            $existingServer = collect($client->query(new Query('/interface/pppoe-server/server/print'))->read())
                ->first(fn ($row) => is_array($row) && ($row['interface'] ?? null) === $pppoeInterface);

            $serverQuery = $existingServer !== null
                ? (new Query('/interface/pppoe-server/server/set'))
                    ->equal('numbers', $existingServer['.id'])
                    ->equal('service-name', 'mms-radius')
                    ->equal('default-profile', 'mms-pppoe-profile')
                    ->equal('authentication', 'pap,chap,mschap1,mschap2')
                    ->equal('disabled', 'no')
                : (new Query('/interface/pppoe-server/server/add'))
                    ->equal('interface', $pppoeInterface)
                    ->equal('service-name', 'mms-radius')
                    ->equal('default-profile', 'mms-pppoe-profile')
                    ->equal('authentication', 'pap,chap,mschap1,mschap2')
                    ->equal('disabled', 'no');

            $raw = $client->query($serverQuery)->read(false);

            if ($trapMessage = self::extractTrapMessage($raw)) {
                throw new \RuntimeException($trapMessage);
            }

            return ['label' => $label, 'success' => true, 'error' => null];
        } catch (\Throwable $e) {
            return ['label' => $label, 'success' => false, 'error' => $e->getMessage()];
        }
    }

    /**
     * The RouterOS ZeroTier instance name this app always uses -- matches
     * the literal "zt1" MikroTikProvisioningService::zeroTierLines() emits
     * in the generated script (that method assumes an instance named "zt1"
     * already exists by default on the router, which held true on the real
     * hardware this was confirmed against 2026-08-19 -- RouterOS's zerotier
     * package ships with one pre-created default instance under that name).
     */
    private const ZEROTIER_INSTANCE_NAME = 'zt1';

    /**
     * The interface name RouterOS auto-assigns the first (and, for this app's
     * purposes, only) `/zerotier interface add` -- matches the same literal
     * MikroTikProvisioningService::zeroTierLines() now assumes, confirmed on
     * the same real hardware.
     */
    private const ZEROTIER_INTERFACE_NAME = 'zerotier1';

    /**
     * Reconciles this router's `/radius` client entries against what its
     * `tunnel_mode` currently needs -- the live-API equivalent of
     * MikroTikProvisioningService::radiusClientLines(), except idempotent:
     * changing a router's tunnel_mode after it's already been provisioned
     * (e.g. WireGuard-only -> wireguard_zerotier) used to need the WHOLE
     * script re-pasted by hand, since the old version of this method always
     * blindly ran `/radius/add` regardless of what already existed --
     * confirmed live 2026-08-19: switching tunnel_mode and re-provisioning
     * would have added a genuine duplicate WireGuard entry alongside the new
     * ZeroTier one. There is no `priority` property on RouterOS's `/radius`
     * menu at all (confirmed live the same day: RouterOS rejected it outright
     * with "unknown parameter priority", an assumption -- also baked into
     * radiusClientLines() until this fix -- that had never actually been
     * exercised against a real router before that report) -- failover order
     * is determined purely by list position, tried top to bottom, so
     * "WireGuard before ZeroTier" falls out for free as long as WireGuard's
     * entry (added first, whether by the original bootstrap script or an
     * earlier run of this method) is never removed and blindly re-added.
     * Lists what's actually on the router first (existingRadiusClients()),
     * diffs it against the desired set (planRadiusClientChanges()), and only
     * adds/removes what's actually wrong -- the same "list first, only touch
     * what's missing" shape as syncWalledGarden(). Removal is scoped to
     * entries whose address matches one of this app's own two known
     * endpoints (services.radius.server_ip / services.zerotier.pi_ip) --
     * mirroring the `proto` tag safety idea in WireGuardRouteSyncService --
     * so a RADIUS client an admin added by hand for something else entirely
     * is never touched, regardless of what tunnel_mode says.
     *
     * @return array{success: bool, steps: list<array{label: string, success: bool, error: ?string}>}
     */
    public function syncRadiusClients(Router $router, string $service): array
    {
        if (! $this->isConfigured($router)) {
            return [
                'success' => false,
                'steps' => [['label' => 'RADIUS client sync', 'success' => false, 'error' => 'No RouterOS API credentials generated for this router yet.']],
            ];
        }

        $desired = self::desiredRadiusClients($router, $service);
        $existing = $this->existingRadiusClients($router);

        // Never add blind: when the list can't be read, adding would stack
        // another copy onto entries that are already there.
        if ($existing === null) {
            return [
                'success' => false,
                'steps' => [['label' => 'RADIUS client sync', 'success' => false, 'error' => 'Could not read the router\x27s RADIUS clients, so nothing was changed. It will be retried.']],
            ];
        }
        $managedAddresses = array_values(array_filter([
            (string) config('services.radius.server_ip'),
            (string) config('services.zerotier.pi_ip'),
        ]));

        $plan = self::planRadiusClientChanges($desired, $existing, $managedAddresses);

        $steps = [];

        foreach ($plan['add'] as $label => $fields) {
            $query = new Query('/radius/add');
            foreach ($fields as $key => $value) {
                $query->equal($key, (string) $value);
            }
            $steps[$label] = $query;
        }

        foreach ($plan['remove'] as $label => $id) {
            $steps[$label] = (new Query('/radius/remove'))->equal('numbers', $id);
        }

        if ($plan['move'] !== null) {
            $steps['Reorder RADIUS clients (WireGuard before ZeroTier)'] = (new Query('/radius/move'))
                ->equal('numbers', $plan['move']['numbers'])
                ->equal('destination', $plan['move']['destination']);
        }

        $result = $steps === [] ? ['success' => true, 'steps' => []] : $this->runSteps($router, $steps);

        foreach ($plan['unchanged'] as $label) {
            $result['steps'][] = ['label' => $label, 'success' => true, 'error' => 'Already correct on the router, skipped.'];
        }

        return $result;
    }

    /**
     * What this router's RADIUS clients SHOULD be, keyed by tunnel
     * ('wireguard'/'zerotier') -- pure, pulled out of syncRadiusClients() so
     * it's unit testable without a live connection. Iteration/insertion order
     * matters here: WireGuard is always listed before ZeroTier, so a fresh
     * dual-tunnel router provisioned via this method alone still ends up
     * with WireGuard first in RouterOS's own `/radius print` list -- the
     * only thing that actually determines failover order (see
     * syncRadiusClients()'s docblock).
     *
     * @return array<string, array{address: string, secret: string, service: string, authentication-port: string, accounting-port: string, timeout: string}>
     */
    public static function desiredRadiusClients(Router $router, string $service): array
    {
        $includesWireguard = in_array($router->tunnel_mode, ['wireguard', 'wireguard_zerotier'], true);
        $includesZeroTier = in_array($router->tunnel_mode, ['wireguard_zerotier', 'zerotier'], true);
        $desired = [];

        if ($includesWireguard) {
            $desired['wireguard'] = [
                'address' => (string) config('services.radius.server_ip'),
                'secret' => (string) $router->shared_secret,
                'service' => $service,
                'authentication-port' => (string) config('services.radius.auth_port'),
                'accounting-port' => (string) config('services.radius.acct_port'),
                'timeout' => '1000ms',
            ];
        }

        if ($includesZeroTier) {
            $desired['zerotier'] = [
                'address' => (string) config('services.zerotier.pi_ip'),
                'secret' => (string) $router->shared_secret,
                'service' => $service,
                'authentication-port' => (string) config('services.radius.auth_port'),
                'accounting-port' => (string) config('services.radius.acct_port'),
                'timeout' => '1000ms',
            ];
        }

        return $desired;
    }

    /**
     * Diffs desired RADIUS clients against what's actually on the router --
     * pure, pulled out of syncRadiusClients() so it's unit testable without
     * a live connection. Matches an existing entry to a desired one purely
     * by `address` (RouterOS matches a NAS/client definition by the
     * request's source IP, so address is the only field that meaningfully
     * identifies "which tunnel is this entry for") -- if a match is found,
     * the entry is left alone entirely, since there's nothing meaningful
     * left to reconcile once `priority` turned out not to be a real
     * property (see syncRadiusClients()'s docblock).
     *
     * @param  array<string, array{address: string, secret: string, service: string, authentication-port: string, accounting-port: string, timeout: string}>  $desired
     * @param  list<array<string,mixed>>  $existing  raw "/radius print" rows
     * @param  list<string>  $managedAddresses  every address this app could ever desire (WireGuard + ZeroTier Pi IPs) -- an existing entry is only ever a remove candidate if its address is in this list, so a RADIUS client an admin added by hand for something unrelated is never touched
     * @return array{add: array<string, array>, remove: array<string, string>, unchanged: list<string>, move: ?array{numbers: string, destination: string}}
     */
    public static function planRadiusClientChanges(array $desired, array $existing, array $managedAddresses): array
    {
        $names = ['wireguard' => 'WireGuard', 'zerotier' => 'ZeroTier'];
        $existingAddresses = collect($existing)->pluck('address')->map(fn ($address) => (string) $address)->all();

        $add = [];
        $unchanged = [];

        foreach ($desired as $key => $fields) {
            $name = $names[$key] ?? ucfirst($key);

            if (in_array($fields['address'], $existingAddresses, true)) {
                $unchanged[] = 'RADIUS client ('.$name.')';

                continue;
            }

            $add['Add RADIUS client ('.$name.')'] = $fields;
        }

        // Confirmed live 2026-12-09: the add/unchanged logic above only ever
        // checks "does an entry exist for this address," never where in the
        // list it sits -- a router whose ZeroTier entry was added months
        // before its WireGuard one (e.g. switched to dual-mode later, which
        // is exactly what happened to RB5009) keeps the dead tunnel's entry
        // first forever, since this sync only ever appends a missing entry
        // at the end. RouterOS tries /radius clients strictly in list order,
        // so every single login paid the full ~1s timeout against the dead
        // entry before ever reaching the one that works -- slow enough to
        // break the captive-portal browser's own auto-submit/redirect flow,
        // producing the exact "Access provisioned <-> Opening internet
        // access" loop this app has chased several times before, even
        // though the login was technically succeeding (eventually) the
        // whole time. Detect wireguard listed after zerotier (both must
        // exist in $desired for this to ever apply, i.e. dual-mode only)
        // and move wireguard in front of it -- mirrors the exact live fix
        // (`/radius move 1 destination=0`) that resolved this on RB5009.
        $move = null;

        if (isset($desired['wireguard'], $desired['zerotier'])) {
            $wireguardRow = collect($existing)->first(fn ($row) => (string) ($row['address'] ?? '') === $desired['wireguard']['address']);
            $zerotierRow = collect($existing)->first(fn ($row) => (string) ($row['address'] ?? '') === $desired['zerotier']['address']);

            if ($wireguardRow !== null && $zerotierRow !== null) {
                $wireguardIndex = collect($existing)->search($wireguardRow);
                $zerotierIndex = collect($existing)->search($zerotierRow);

                if ($wireguardIndex !== false && $zerotierIndex !== false && $wireguardIndex > $zerotierIndex) {
                    $move = [
                        'numbers' => (string) ($wireguardRow['.id'] ?? ''),
                        'destination' => (string) ($zerotierRow['.id'] ?? ''),
                    ];
                }
            }
        }

        $desiredAddresses = collect($desired)->pluck('address')->all();
        $remove = [];
        $keptDesiredAddresses = [];

        foreach ($existing as $row) {
            $address = (string) ($row['address'] ?? '');

            if ($address === '') {
                continue;
            }

            if (in_array($address, $desiredAddresses, true)) {
                // A desired address should only ever have one entry. Confirmed
                // live 2026-09-25: a router ended up with two identical entries
                // at the same address (most likely its script pasted by hand
                // more than once -- unlike this reconciliation, a script paste
                // isn't idempotent), and RouterOS retrying a login across both
                // roughly doubled every RADIUS round-trip. This add/unchanged
                // logic above only ever checks "does *an* entry exist here" so
                // it never re-adds a duplicate, but it also never used to clean
                // one up. Keep the first entry seen for a given address, remove
                // any further ones.
                // The row id goes in the label: labels are array keys, so a
                // shared label kept only the last duplicate and each run
                // removed just one (confirmed live 2027-01-02, six entries
                // at one address on a hAP ax3).
                if (isset($keptDesiredAddresses[$address])) {
                    $remove['Remove duplicate RADIUS client ('.$address.', '.($row['.id'] ?? '?').')'] = (string) ($row['.id'] ?? '');
                } else {
                    $keptDesiredAddresses[$address] = true;
                }

                continue;
            }

            if (! in_array($address, $managedAddresses, true)) {
                continue;
            }

            $remove['Remove stale RADIUS client ('.$address.', '.($row['.id'] ?? '?').')'] = (string) ($row['.id'] ?? '');
        }

        return ['add' => $add, 'remove' => $remove, 'unchanged' => $unchanged, 'move' => $move];
    }

    /**
     * The RADIUS clients actually on this router right now, or null when
     * the router couldn't be read. It used to return an empty list instead,
     * which made the sync add every entry again on a flaky connection.
     *
     * @return list<array<string,mixed>>|null
     */
    private function existingRadiusClients(Router $router): ?array
    {
        try {
            $rows = $this->client($router, 8)->query(new Query('/radius/print'))->read();

            return collect($rows)->filter(fn ($row) => is_array($row) && filled($row['address'] ?? null))->values()->all();
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Keeps this router's RouterOS API service (`/ip service` "api" entry)
     * trusting the right tunnel subnet(s) for its current tunnel_mode --
     * this restriction is otherwise only ever set once, at script time
     * (MikroTikProvisioningService::apiServiceAddressRestriction(), reused
     * here directly rather than duplicated), so a router that had ZeroTier
     * added to it *after* its script was last pasted keeps trusting only
     * the WireGuard subnet forever. Confirmed live 2026-08-19: a router
     * moved to a genuinely remote site (no longer reachable over WireGuard
     * at all, exactly the scenario ZeroTier exists for) still failed every
     * API call over its now-working ZeroTier tunnel with a timeout --
     * RouterOS silently drops a connection from an address outside this
     * list rather than refusing it outright, which is indistinguishable
     * from the tunnel itself being down without checking this specifically.
     * As long as *either* tunnel is currently trusted, running this over
     * that working path pushes a restriction covering both -- so a router
     * that still has working WireGuard right now gets ZeroTier pre-trusted
     * before it's ever needed, and a router already reachable only via
     * ZeroTier gets WireGuard's subnet added back for whenever it returns.
     * A router trusted on *neither* currently-working path can't be reached
     * to fix this at all -- see docs/wireguard-server-setup.md /
     * docs/zerotier-fallback-setup.md for the one-time manual console fix
     * that's the only way out of that specific corner.
     *
     * @return array{success: bool, steps: list<array{label: string, success: bool, error: ?string}>}
     */
    public function syncApiServiceRestriction(Router $router): array
    {
        if (! $this->isConfigured($router)) {
            return [
                'success' => false,
                'steps' => [['label' => 'API service address restriction', 'success' => false, 'error' => 'No RouterOS API credentials generated for this router yet.']],
            ];
        }

        $desired = $this->provisioning->apiServiceAddressRestriction($router);

        try {
            $client = $this->client($router, 8);

            $apiServiceRow = collect($client->query(new Query('/ip/service/print'))->read())
                ->first(fn ($row) => is_array($row) && ($row['name'] ?? null) === 'api');
        } catch (\Throwable $e) {
            return ['success' => false, 'steps' => [['label' => 'API service address restriction', 'success' => false, 'error' => $e->getMessage()]]];
        }

        if ($apiServiceRow === null) {
            return [
                'success' => false,
                'steps' => [['label' => 'API service address restriction', 'success' => false, 'error' => 'No "api" entry found under /ip/service -- this should always exist on a router with the RouterOS API enabled.']],
            ];
        }

        $current = (string) ($apiServiceRow['address'] ?? '');

        if (self::normalizeAddressList($current) === self::normalizeAddressList($desired)) {
            return ['success' => true, 'steps' => [['label' => 'API service address restriction', 'success' => true, 'error' => 'Already correct on the router, skipped.']]];
        }

        $steps = [
            'Update API service address restriction' => (new Query('/ip/service/set'))
                ->equal('numbers', (string) ($apiServiceRow['.id'] ?? ''))
                ->equal('address', $desired),
        ];

        return $this->runSteps($router, $steps);
    }

    /**
     * Keeps this router's admin-facing services (Winbox, WebFig on
     * 80/443, SSH) restricted to trusted sources only -- confirmed live
     * 2026-09-28, from a direct report of a phone on the open customer
     * hotspot Wi-Fi being able to discover and log into the router via
     * mobile Winbox using its IP: the hotspot VLAN's own captive-portal
     * firewall accept rule (ports 80/443) doubles as an open door to
     * RouterOS's own WebFig admin interface on those same ports unless
     * www/www-ssl are restricted at the /ip service level. Mirrors
     * syncApiServiceRestriction() exactly, just across four service names
     * sharing one desired address list (MikroTikProvisioningService::
     * managementServiceAddressRestriction(), reused directly rather than
     * duplicated) instead of one -- a router that had its mgmt_network
     * changed, or ZeroTier added, after this was last set otherwise keeps
     * trusting a stale range forever, the same staleness problem
     * syncApiServiceRestriction() already exists to fix for the api service.
     *
     * @return array{success: bool, steps: list<array{label: string, success: bool, error: ?string}>}
     */
    public function syncManagementServiceRestriction(Router $router): array
    {
        if (! $this->isConfigured($router)) {
            return [
                'success' => false,
                'steps' => [['label' => 'Management service address restriction', 'success' => false, 'error' => 'No RouterOS API credentials generated for this router yet.']],
            ];
        }

        $settings = $this->provisioning->provisioningSettings($router, (string) (((array) $router->provisioning_settings)['profile'] ?? 'starlink_plaza'));
        $desired = $this->provisioning->managementServiceAddressRestriction($router, $settings);
        $serviceNames = ['winbox', 'www', 'www-ssl', 'ssh'];

        try {
            $rows = collect($this->client($router, 8)->query(new Query('/ip/service/print'))->read())
                ->filter(fn ($row) => is_array($row))
                ->keyBy(fn ($row) => $row['name'] ?? null);
        } catch (\Throwable $e) {
            return ['success' => false, 'steps' => [['label' => 'Management service address restriction', 'success' => false, 'error' => $e->getMessage()]]];
        }

        $steps = [];
        $alreadyCorrect = [];
        $notFound = [];

        foreach ($serviceNames as $name) {
            $row = $rows->get($name);

            if ($row === null) {
                $notFound[] = $name;

                continue;
            }

            if (self::normalizeAddressList((string) ($row['address'] ?? '')) === self::normalizeAddressList($desired)) {
                $alreadyCorrect[] = $name;

                continue;
            }

            $steps['Restrict '.$name.' service to trusted sources'] = (new Query('/ip/service/set'))
                ->equal('numbers', (string) ($row['.id'] ?? ''))
                ->equal('address', $desired);
        }

        if ($steps === []) {
            return [
                'success' => true,
                'steps' => [['label' => 'Management service address restriction', 'success' => true, 'error' => $notFound === [] ? 'Already correct on the router, skipped.' : 'Already correct; no "'.implode('", "', $notFound).'" entry found under /ip/service.']],
            ];
        }

        return $this->runSteps($router, $steps);
    }

    /**
     * A comma-separated CIDR list, order-independent and whitespace-trimmed
     * -- pure, pulled out of syncApiServiceRestriction() so "is the router
     * already correct" can be unit tested without a live connection and
     * without false "differs" results just because RouterOS or this app
     * happened to list the same two subnets in a different order.
     *
     * @return list<string>
     */
    public static function normalizeAddressList(string $addresses): array
    {
        $list = array_values(array_filter(array_map('trim', explode(',', $addresses))));
        sort($list);

        return $list;
    }

    /**
     * Makes sure this router has actually joined the ZeroTier network its
     * tunnel_mode requires -- a no-op (zero steps, no connection attempt)
     * for a router that doesn't use ZeroTier at all. Enabling the ZeroTier
     * service and joining a specific network are two separate RouterOS
     * steps (confirmed live 2026-08-19: a router can have ZeroTier enabled
     * with a real node identity yet never have run "/zerotier interface add"
     * at all, leaving it authorized on the controller but never actually
     * connected) -- this mirrors MikroTikProvisioningService::zeroTierLines()
     * (`/zerotier enable zt1` + `/zerotier interface add network=... instance=zt1`)
     * but checks the router's actual current state first via
     * existingZeroTierState(), so re-running this after the network is
     * already joined is a safe no-op rather than a second, likely-rejected
     * "add" attempt.
     *
     * @return array{success: bool, steps: list<array{label: string, success: bool, error: ?string}>}
     */
    public function syncZeroTierNetworkMembership(Router $router): array
    {
        if (! $this->isConfigured($router)) {
            return [
                'success' => false,
                'steps' => [['label' => 'ZeroTier network membership', 'success' => false, 'error' => 'No RouterOS API credentials generated for this router yet.']],
            ];
        }

        if (! in_array($router->tunnel_mode, ['wireguard_zerotier', 'zerotier'], true)) {
            return ['success' => true, 'steps' => []];
        }

        $instance = self::ZEROTIER_INSTANCE_NAME;

        try {
            $state = $this->existingZeroTierState($router, $instance);
        } catch (\Throwable $e) {
            return ['success' => false, 'steps' => [['label' => 'ZeroTier network membership', 'success' => false, 'error' => $e->getMessage()]]];
        }

        if ($state['instance_id'] === null) {
            return [
                'success' => false,
                'steps' => [['label' => 'ZeroTier network membership', 'success' => false, 'error' => 'No ZeroTier instance named "'.$instance.'" found on this router -- confirm the "zerotier" package is installed (RouterOS 7.5+, ARM/ARM64 hardware only).']],
            ];
        }

        $actions = self::zeroTierActionsNeeded($state);

        if ($actions === []) {
            return ['success' => true, 'steps' => [['label' => 'ZeroTier network membership', 'success' => true, 'error' => 'Already enabled and joined, skipped.']]];
        }

        $steps = [];

        if (in_array('enable', $actions, true)) {
            $steps['Enable ZeroTier ('.$instance.')'] = (new Query('/zerotier/enable'))->equal('numbers', $state['instance_id']);
        }

        $needsJoin = in_array('join', $actions, true);
        $needsRejoin = in_array('rejoin', $actions, true);

        // Confirmed live 2026-09-21: RouterOS caches a network's authorization state on its
        // own interface object and never re-requests it on its own just because the controller
        // authorized the node afterward -- a router that was ACCESS_DENIED the moment it first
        // joined (the normal case: it joins before its node ID has been approved in MMS Radius)
        // stays ACCESS_DENIED forever otherwise, even once nothing else is actually wrong.
        // Removing and re-adding the interface is what forces a fresh request, mirroring the
        // leave/rejoin fix this same bug needed on the Pi's own ZeroTier membership.
        if ($needsRejoin) {
            $steps['Remove stale ZeroTier network join'] = (new Query('/zerotier/interface/remove'))
                ->equal('numbers', (string) $state['interface_id']);
        }

        if ($needsJoin || $needsRejoin) {
            $steps['Join ZeroTier network'] = (new Query('/zerotier/interface/add'))
                ->equal('network', (string) config('services.zerotier.network_id'))
                ->equal('instance', $instance);
        }

        // Skip the connection entirely rather than opening one just to run zero steps --
        // the common case going forward is a router that's already enabled and joined,
        // only ever missing its address.
        $result = $steps === [] ? ['success' => true, 'steps' => []] : $this->runSteps($router, $steps);

        if (! in_array('address', $actions, true) || blank($router->zerotier_ip)) {
            return $result;
        }

        // Confirmed live 2026-09-21: "/zerotier/interface/add" returns before RouterOS has
        // actually finished registering the resulting interface -- addressing it in the same
        // breath the join step just ran in was rejected outright ("input does not match any
        // value of interface") even though the interface name itself was correct. Only needed
        // when this call is the one that just (re)joined; an already-joined router's interface
        // has had plenty of time to exist by now. A rejoin also invalidates whatever address was
        // previously bound (removing the interface removes its addresses too), which is exactly
        // why zeroTierActionsNeeded() always forces 'address' back on whenever 'rejoin' fires.
        if ($needsJoin || $needsRejoin) {
            sleep(3);
        }

        $addressResult = $this->runSteps($router, [
            'Assign ZeroTier IP' => (new Query('/ip/address/add'))
                ->equal('address', $router->zerotier_ip.'/24')
                ->equal('interface', self::ZEROTIER_INTERFACE_NAME),
        ]);

        $result['steps'] = array_merge($result['steps'], $addressResult['steps']);
        $result['success'] = $result['success'] && $addressResult['success'];

        return $result;
    }

    /**
     * Which of ['enable', 'join', 'rejoin', 'address'] this router's ZeroTier
     * instance still needs -- pure, pulled out of syncZeroTierNetworkMembership()
     * so it's unit testable without a live connection. 'address' comes last
     * deliberately: the interface it targets (ZEROTIER_INTERFACE_NAME) only
     * exists once 'join'/'rejoin' has actually run, and runSteps() executes
     * steps in this order within one connection. 'rejoin' always forces
     * 'address' back on too -- confirmed live 2026-09-21: removing the
     * interface (what 'rejoin' does) also removes any address bound to it, so
     * an already-address_assigned router still needs it re-applied afterward.
     *
     * @param  array{instance_id: ?string, instance_disabled: bool, network_joined: bool, network_authorized: bool, interface_id: ?string, address_assigned: bool}  $state
     * @return list<string>
     */
    public static function zeroTierActionsNeeded(array $state): array
    {
        if ($state['instance_id'] === null) {
            return [];
        }

        $actions = [];

        if ($state['instance_disabled']) {
            $actions[] = 'enable';
        }

        $needsRejoin = false;

        if (! $state['network_joined']) {
            $actions[] = 'join';
        } elseif (! $state['network_authorized']) {
            // Confirmed live 2026-09-21: a router that joined before its node ID was
            // approved in MMS Radius (the normal order of events) sits on RouterOS's own
            // cached ACCESS_DENIED forever, even once the controller authorizes it --
            // RouterOS never re-requests network status on its own. Removing and
            // re-adding the interface is what forces a fresh request.
            $actions[] = 'rejoin';
            $needsRejoin = true;
        }

        if (! $state['address_assigned'] || $needsRejoin) {
            $actions[] = 'address';
        }

        return $actions;
    }

    /**
     * @return array{instance_id: ?string, instance_disabled: bool, network_joined: bool, network_authorized: bool, interface_id: ?string, address_assigned: bool}
     */
    private function existingZeroTierState(Router $router, string $instance): array
    {
        $client = $this->client($router, 8);

        $instanceRow = collect($client->query(new Query('/zerotier/print'))->read())
            ->first(fn ($row) => is_array($row) && ($row['name'] ?? null) === $instance);

        $networkId = (string) config('services.zerotier.network_id');

        $interfaceRow = collect($client->query(new Query('/zerotier/interface/print'))->read())
            ->first(fn ($row) => is_array($row) && ($row['network'] ?? null) === $networkId);

        // Confirmed live 2026-09-21: joining the network alone never puts an IP address
        // on the resulting interface -- the controller's own ipAssignments value is only
        // auto-pushed when the network's v4AssignMode.zt is on, which this app deliberately
        // leaves off (IPs are assigned explicitly via $router->zerotier_ip instead). Without
        // this, the tunnel and controller authorization can both look completely fine while
        // nothing can actually reach the router's RouterOS API over it.
        $addressAssigned = blank($router->zerotier_ip) || collect($client->query(new Query('/ip/address/print'))->read())
            ->contains(fn ($row) => is_array($row) && str_starts_with((string) ($row['address'] ?? ''), $router->zerotier_ip.'/'));

        return self::mapZeroTierState($instanceRow, $interfaceRow, $addressAssigned);
    }

    /**
     * Pure row-mapping logic pulled out of existingZeroTierState() so it can
     * be unit tested without a live connection. RouterOS's API frequently
     * omits a boolean property entirely when it's at its "no"/false value
     * rather than echoing it back explicitly -- confirmed live 2026-08-19: a
     * router with a genuinely enabled instance still triggered an
     * unnecessary (if harmless) "Enable" step here, traced to defaulting a
     * missing "disabled" key to 'true' instead of 'no'.
     *
     * $interfaceRow's own "status" property (confirmed live 2026-09-21 against
     * a real RouterOS 7 router: `/zerotier interface print detail` -- the raw
     * API property is `status`, value uppercase `"OK"` when genuinely
     * authorized) drives 'network_authorized' separately from 'network_joined'
     * -- the interface can exist (joined) while still sitting on a cached
     * ACCESS_DENIED from before the controller approved it.
     *
     * @param  array<string,mixed>|null  $instanceRow  the "/zerotier print" row matching this app's instance name, or null if none matched
     * @param  array<string,mixed>|null  $interfaceRow  the "/zerotier interface print" row matching this router's configured network, or null if not joined at all
     * @return array{instance_id: ?string, instance_disabled: bool, network_joined: bool, network_authorized: bool, interface_id: ?string, address_assigned: bool}
     */
    public static function mapZeroTierState(?array $instanceRow, ?array $interfaceRow, bool $addressAssigned = false): array
    {
        return [
            'instance_id' => $instanceRow['.id'] ?? null,
            'instance_disabled' => $instanceRow !== null && ($instanceRow['disabled'] ?? 'no') === 'yes',
            'network_joined' => $interfaceRow !== null,
            'network_authorized' => $interfaceRow !== null && strtoupper((string) ($interfaceRow['status'] ?? '')) === 'OK',
            'interface_id' => $interfaceRow['.id'] ?? null,
            'address_assigned' => $addressAssigned,
        ];
    }

    /**
     * @param  array<string, Query>  $steps
     * @return array{success: bool, steps: list<array{label: string, success: bool, error: ?string}>}
     */
    private function runSteps(Router $router, array $steps): array
    {
        try {
            $client = $this->client($router, 8);
        } catch (\Throwable $e) {
            return [
                'success' => false,
                'steps' => collect($steps)->keys()->map(
                    fn (string $label): array => ['label' => $label, 'success' => false, 'error' => $e->getMessage()]
                )->all(),
            ];
        }

        $results = [];
        $allSucceeded = true;

        foreach ($steps as $label => $query) {
            try {
                $raw = $client->query($query)->read(false);

                if ($trapMessage = self::extractTrapMessage($raw)) {
                    throw new \RuntimeException($trapMessage);
                }

                $results[] = ['label' => $label, 'success' => true, 'error' => null];
            } catch (\Throwable $e) {
                $allSucceeded = false;
                $results[] = ['label' => $label, 'success' => false, 'error' => $e->getMessage()];
            }
        }

        return ['success' => $allSucceeded, 'steps' => $results];
    }

    /**
     * RouterOS's binary API signals a rejected command with a `!trap` block
     * (e.g. "no such command or not enough permissions to run the command")
     * followed by a normal `!done` that closes the reply -- the client
     * library (`evilfreelancer/routeros-api-php`) parses `!trap` and `!done`
     * identically and never throws, so a rejected write silently looks like
     * a success unless the raw response is inspected for `!trap` directly.
     * Pass the raw (unparsed, `read(false)`) response here -- not the
     * parsed one, which has already lost the `!trap`/`!done` marker.
     *
     * @param  list<string>  $rawResponse
     */
    public static function extractTrapMessage(array $rawResponse): ?string
    {
        if (! in_array('!trap', $rawResponse, true)) {
            return null;
        }

        foreach ($rawResponse as $line) {
            if (is_string($line) && str_starts_with($line, '=message=')) {
                return substr($line, strlen('=message='));
            }
        }

        return 'RouterOS rejected this command (insufficient permissions or invalid parameters).';
    }

    /**
     * Points any existing hotspot server(s) at the RADIUS-integrated profile
     * `provisionHotspot()` creates. We deliberately never CREATE a hotspot
     * server ourselves here -- its interface/address-pool are router-specific
     * and normally come from MikroTik's own `/ip hotspot setup` wizard (or a
     * router configured before this feature existed). If no hotspot server
     * exists yet, this is a no-op reported as informational rather than a
     * failure, since there's nothing broken -- just a manual step still
     * needed on the router.
     *
     * @return array{label: string, success: bool, error: ?string}
     */
    private function applyHotspotProfile(Router $router, string $profile = 'saas-prof'): array
    {
        $label = 'Point hotspot server at "'.$profile.'"';

        try {
            $client = $this->client($router, 8);
            // Excludes every MAC-auth-only hotspot server (POS on vlan-pos,
            // Staff on vlan-staff, Management on vlan-mgmt -- see
            // provisionPos()/applyPosHotspotServer() and applyMacAuthHotspotServer()
            // below) -- before the POS exclusion was added, a router with both
            // hotspot servers present would have this loop blindly reassign the
            // POS one back to $profile (the customer-facing "saas-prof"/http-pap
            // profile) every single "Provision via API" run, silently undoing
            // POS's MAC-auth enforcement. Confirmed live (2026-12-08) the exact
            // same regression also hit Staff: this exclusion originally only
            // covered vlan-pos, so every auto-provisioning cycle kept silently
            // reassigning mms-staff's profile from mms-staff-profile back to
            // saas-prof, undoing applyMacAuthHotspotServer()'s own correct
            // assignment every single run. Not yet confirmed live that RouterOS's
            // /ip/hotspot/print actually surfaces "interface" the same way this API
            // wrapper already relies on ".id" -- if it doesn't, this filter is a no-op and
            // the pre-existing "reassign everything" behavior is unchanged, not made worse.
            $hotspots = collect($client->query(new Query('/ip/hotspot/print'))->read())
                ->filter(fn ($row) => is_array($row) && filled($row['.id'] ?? null) && ! in_array($row['interface'] ?? null, ['vlan-pos', 'vlan-staff', 'vlan-mgmt'], true));

            if ($hotspots->isEmpty()) {
                return [
                    'label' => $label,
                    'success' => true,
                    'error' => 'No hotspot server found on this router yet. Run "/ip hotspot setup" (or the MikroTik hotspot wizard) on the router first, then re-run this step.',
                ];
            }

            foreach ($hotspots as $hotspot) {
                $raw = $client->query((new Query('/ip/hotspot/set'))->equal('numbers', $hotspot['.id'])->equal('profile', $profile))->read(false);

                if ($trapMessage = self::extractTrapMessage($raw)) {
                    throw new \RuntimeException($trapMessage);
                }
            }

            return ['label' => $label, 'success' => true, 'error' => null];
        } catch (\Throwable $e) {
            return ['label' => $label, 'success' => false, 'error' => $e->getMessage()];
        }
    }

    /**
     * Parses RouterOS's compact uptime string (e.g. "4w2d3h4m5s") into
     * total seconds.
     */
    public static function parseRouterOsUptime(string $uptime): int
    {
        if (! preg_match_all('/(\d+)(w|d|h|m|s)/', $uptime, $matches, PREG_SET_ORDER)) {
            return 0;
        }

        $unitSeconds = ['w' => 604800, 'd' => 86400, 'h' => 3600, 'm' => 60, 's' => 1];
        $total = 0;

        foreach ($matches as [, $value, $unit]) {
            $total += ((int) $value) * $unitSeconds[$unit];
        }

        return $total;
    }
}
