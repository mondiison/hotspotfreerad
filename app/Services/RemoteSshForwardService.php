<?php

namespace App\Services;

use App\Models\Router;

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
 * The apply step is deliberately NOT automated. An earlier version of
 * this had `reconcile()` shell out via `sudo -n` to a wrapper script that
 * edited the firewall directly -- mirroring WireGuardPeerSyncService's
 * established shape, which assumes a bare-iptables host. Confirmed live
 * (2026-12-08) that this VPS actually runs `ufw`, not bare iptables --
 * `ufw`'s own reload/boot process flushes and rebuilds its NAT/filter
 * tables purely from /etc/ufw/before.rules, so a rule added by a separate
 * script would silently vanish on the next `ufw reload`/reboot unless
 * that script also owned and rewrote ufw's own rule file -- a much
 * larger, riskier blast radius than a plain iptables wrapper ever had
 * (confirmed the hard way: installing iptables-persistent on this box
 * removed ufw outright, taking the live firewall down with it). Given
 * that mismatch, the user explicitly chose "manual, admin-applied" over
 * teaching this app to rewrite ufw's own config file unattended -- this
 * class only ever computes WHAT should be forwarded; applying it is a
 * one-time, by-hand `ufw`/`/etc/ufw/before.rules` edit per router, done
 * and reviewed by an admin (see docs/remote-ssh-forwarding-setup.md).
 *
 * `publicAddressFor()` is what actually gates the mobile app's "Read-only
 * login" card: it only shows a public SSH address once an admin has
 * both finished that manual setup (WIREGUARD_MANAGE_SSH_FORWARDS=true)
 * and this specific router has a port allocated -- there's no live
 * check that the admin's manual edit was actually applied correctly,
 * since nothing here is allowed to inspect or touch the live firewall.
 */
class RemoteSshForwardService
{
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
            ->orderBy('remote_ssh_port')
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
     * forward that may never actually have been applied on the VPS.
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
