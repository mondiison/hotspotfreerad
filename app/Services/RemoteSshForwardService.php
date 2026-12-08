<?php

namespace App\Services;

use App\Models\Router;
use Illuminate\Support\Facades\Process;

/**
 * Direct live report (2026-12): a phone off the WireGuard/ZeroTier tunnel
 * genuinely cannot reach a router's internal management IP for the
 * mobile "read-only login" feature -- the suggested fix was reusing the
 * VPS's own public IP (it already terminates the WireGuard tunnel as the
 * hub) with a per-router DNAT port-forward into that router's :22.
 *
 * Scoped to SSH only, deliberately, not Winbox/WebFig too -- both of
 * those have had real historical RouterOS CVEs, where SSH is a mature,
 * widely-audited protocol routinely run on non-standard public ports in
 * real deployments as accepted practice. "Random port" alone is not a
 * real security boundary against a determined scanner -- this narrows
 * what's actually exposed, it doesn't hide it.
 *
 * Mirrors WireGuardPeerSyncService/WireGuardRouteSyncService's own shape
 * exactly: off by default (WIREGUARD_MANAGE_SSH_FORWARDS=false), every
 * call goes through `sudo -n` so a missing sudoers grant fails fast
 * instead of hanging, and the actual rule-mutating command goes through
 * a stdin-driven wrapper script (no CLI arguments at all) so its sudoers
 * entry needs no wildcards -- see docs/remote-ssh-forwarding-setup.md.
 * Deliberately never removes a forward automatically (same "never
 * removes a peer" precedent WireGuardPeerSyncService documents) -- a
 * decommissioned router's rule is left for an admin to clean up by hand.
 */
class RemoteSshForwardService
{
    /**
     * @return array{enabled: bool, desired: array<int,array{port:int,target_ip:string}>, added: array<int,int>, errors: array<int,string>}
     */
    public function reconcile(bool $dryRun = false): array
    {
        $enabled = (bool) config('services.wireguard.manage_ssh_forwards', false);

        $result = [
            'enabled' => $enabled,
            'desired' => $this->desiredForwards(),
            'added' => [],
            'errors' => [],
        ];

        if (! $enabled) {
            return $result;
        }

        foreach ($result['desired'] as $forward) {
            if ($dryRun) {
                $result['added'][] = $forward['port'];

                continue;
            }

            try {
                $set = Process::input("add {$forward['port']} {$forward['target_ip']}\n")
                    ->run(['sudo', '-n', (string) config('services.wireguard.set_ssh_forward_script')]);
            } catch (\Throwable $e) {
                $result['errors'][] = "Failed to forward port {$forward['port']}: ".$e->getMessage();

                continue;
            }

            if (! $set->successful()) {
                $result['errors'][] = "Failed to forward port {$forward['port']}: ".trim($set->errorOutput() ?: $set->output());

                continue;
            }

            $result['added'][] = $forward['port'];
        }

        return $result;
    }

    /**
     * One desired forward per router with both a tunnel IP and an
     * allocated port. `wireguard_internal_ip` is actually a required,
     * NOT NULL column for every router regardless of tunnel_mode (a
     * ZeroTier-only router still has one on record -- tunnel_mode only
     * governs which IP is used operationally), so the whereNotNull() here
     * is cheap defensive coverage rather than a condition reachable in
     * practice today -- same precedent WireGuardPeerSyncService::
     * desiredPeers() already sets with its own whereNotNull() check.
     *
     * @return array<int,array{port:int,target_ip:string}>
     */
    public function desiredForwards(): array
    {
        return Router::query()
            ->whereNotNull('wireguard_internal_ip')
            ->whereNotNull('remote_ssh_port')
            ->get(['wireguard_internal_ip', 'remote_ssh_port'])
            ->map(fn (Router $router): array => [
                'port' => (int) $router->remote_ssh_port,
                'target_ip' => $router->wireguard_internal_ip,
            ])
            ->all();
    }

    /**
     * The address a Client/tenant_admin should actually point their own
     * SSH client at -- null when the feature is disabled or this router
     * has no WireGuard tunnel IP to forward from (ZeroTier-only), so the
     * API/mobile layer can omit the field cleanly rather than show a
     * forward that was never actually applied.
     */
    public function publicAddressFor(Router $router): ?array
    {
        if (! (bool) config('services.wireguard.manage_ssh_forwards', false)) {
            return null;
        }

        if (blank($router->wireguard_internal_ip) || blank($router->remote_ssh_port)) {
            return null;
        }

        return [
            'host' => (string) config('services.wireguard.endpoint_host'),
            'port' => (int) $router->remote_ssh_port,
        ];
    }
}
