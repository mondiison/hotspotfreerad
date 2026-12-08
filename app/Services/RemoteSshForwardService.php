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
     * One desired forward per router with an allocated port and a real,
     * live tunnel IP to forward to. Confirmed live (2026-12-08): a
     * production router's `tunnel_mode` genuinely can be `zerotier`
     * (CGNAT sites, no WireGuard tunnel at all), in which case its
     * `wireguard_internal_ip` -- though always present as a NOT NULL
     * column regardless of tunnel_mode -- may have no live WireGuard peer
     * on this VPS at all, or a stale one from before the router switched
     * modes. The right target for THIS router is `zerotier_ip`, not
     * `wireguard_internal_ip` -- exactly the same per-tunnel-mode
     * selection RouterOsConnectionService::candidateHosts() already
     * makes for live API connections, reused directly here rather than
     * duplicating that match() a second time. A dual `wireguard_zerotier`
     * router prefers its WireGuard IP first (candidateHosts()'s own
     * ordering), matching every other "WireGuard before ZeroTier" tie-
     * break precedent elsewhere in this codebase -- a static DNAT rule
     * can only point at one address, unlike RouterOS's own live failover
     * between RADIUS client entries, so there's no equivalent of trying
     * both at connection time here.
     *
     * @return array<int,array{port:int,target_ip:string}>
     */
    public function desiredForwards(): array
    {
        return Router::query()
            ->whereNotNull('remote_ssh_port')
            ->get(['wireguard_internal_ip', 'zerotier_ip', 'tunnel_mode', 'remote_ssh_port'])
            ->map(function (Router $router): ?array {
                $targetIp = $this->targetIpFor($router);

                if (blank($targetIp)) {
                    return null;
                }

                return [
                    'port' => (int) $router->remote_ssh_port,
                    'target_ip' => $targetIp,
                ];
            })
            ->filter()
            ->sortBy('port')
            ->values()
            ->all();
    }

    /**
     * The address a Client/tenant_admin should actually point their own
     * SSH client at -- null when the feature is disabled or this router
     * has no live tunnel IP to forward from at all, so the API/mobile
     * layer can omit the field cleanly rather than show a forward that
     * may never actually have been applied on the VPS.
     */
    public function publicAddressFor(Router $router): ?array
    {
        if (! (bool) config('services.wireguard.manage_ssh_forwards', false)) {
            return null;
        }

        if (blank($this->targetIpFor($router)) || blank($router->remote_ssh_port)) {
            return null;
        }

        return [
            'host' => (string) config('services.wireguard.endpoint_host'),
            'port' => (int) $router->remote_ssh_port,
        ];
    }

    private function targetIpFor(Router $router): ?string
    {
        return RouterOsConnectionService::candidateHosts($router)[0] ?? null;
    }
}
