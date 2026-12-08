# Remote SSH Port-Forwarding Setup (Manual, Per-Router, On The VPS)

Closes a real gap in the mobile app's "read-only login" feature: the IPs it shows (`wireguard_internal_ip`/`zerotier_ip`) only work from a device already on that tunnel — a phone on plain mobile data or home Wi-Fi genuinely cannot reach them. This doc sets up the one thing that *can* be reached from anywhere: the VPS's own public IP, which already terminates both the WireGuard tunnel (as its server/hub, see `docs/wireguard-server-setup.md`) and the self-hosted ZeroTier network this app also joins (see `docs/zerotier-fallback-setup.md`).

**Which tunnel IP to forward to depends on the router's own `tunnel_mode`** — `App\Services\RemoteSshForwardService` already picks this correctly (reusing the exact same per-tunnel-mode selection `RouterOsConnectionService::candidateHosts()` makes for live API connections): `wireguard_internal_ip` for `wireguard`/`wireguard_zerotier`, `zerotier_ip` for `zerotier`-only. Confirmed live (2026-12-08): every real router on this production VPS is currently `tunnel_mode=zerotier` (CGNAT sites with no WireGuard tunnel at all), so in practice the target is almost always the `10.9.0.x` ZeroTier address, not the `10.8.0.x` WireGuard one — `hotspot:list-ssh-forwards` (step 2 below) always prints the correct one per router, so you never have to work this out by hand.

## This is a manual, by-hand step — not automated

An earlier version of this doc had the app itself push firewall rules via a `sudo`-gated wrapper script, mirroring how `WireGuardPeerSyncService`/`WireGuardRouteSyncService` already manage other privileged network state. That design assumed a bare-`iptables` host.

**Confirmed live (2026-12-08): this VPS actually runs `ufw`**, not bare iptables. `ufw`'s own reload/boot process flushes and rebuilds its NAT/filter tables purely from `/etc/ufw/before.rules` — a rule added by a separate script outside that file would silently vanish on the next `ufw reload` or reboot unless that script also owned and rewrote ufw's own config, a much bigger blast radius than the original design assumed. This was found out the hard way mid-setup: installing `iptables-persistent` (step 2 of the original doc) **removed `ufw` outright as a conflicting package, taking the live firewall down with it** — restored via `apt install -y ufw && ufw enable`, confirmed back to its original rule set.

Given that mismatch, the decision made was: **the app only ever computes what should be forwarded (`App\Services\RemoteSshForwardService::desiredForwards()`); applying it is a manual, admin-reviewed edit to `/etc/ufw/before.rules` per router.** Nothing in this codebase edits that file unattended.

## Why SSH only, not Winbox/WebFig too

All three (Winbox, SSH, WebFig) were considered. SSH is the one actually built here, deliberately:

- SSH is a mature, heavily-audited protocol routinely run on non-standard public ports in real-world deployments — that's an accepted practice, not a shortcut.
- Winbox and WebFig have both had real, historical RouterOS CVEs. Exposing either to the open internet — even on an unusual port — is a meaningfully different risk than SSH.
- "Random port" is not a real security boundary on its own against a determined scanner. It narrows what's exposed; it doesn't hide it. Treat the forwarded port as public.

Winbox/WebFig still only work over the existing tunnel IPs (the "Read-only login" card in the app) — this doc doesn't change that.

## 1. One-time VPS prerequisites

Enable IP forwarding (needed regardless of firewall front-end):

```bash
sudo sysctl -w net.ipv4.ip_forward=1
echo "net.ipv4.ip_forward=1" | sudo tee -a /etc/sysctl.d/99-hotspotfreerad-forwarding.conf
```

Confirm `ufw` is actually the active firewall before touching anything:

```bash
sudo ufw status verbose
```

Should show `Status: active`. If it doesn't, stop and figure out why before continuing — don't install a competing firewall package to "fix" this (see the incident above).

If any router you're about to forward is `tunnel_mode=zerotier`, also confirm this VPS is itself joined to the right ZeroTier network and on the subnet you expect:

```bash
sudo zerotier-cli listnetworks
```

Confirmed live: on this VPS the ZeroTier interface is named `ztwhmhr6je` (an auto-assigned name), **not** `zerotier1` — the assumption `App\Services\MikroTikProvisioningService` makes about the *router's own* interface name, which is unrelated to whatever name this VPS's own ZeroTier client happens to pick for itself. You don't need to reference an interface name anywhere in this doc's rules — the kernel's routing table picks the right egress interface automatically from the destination IP's subnet — but it's worth knowing in case you ever need to inspect it directly (`ip addr show ztwhmhr6je`).

## 2. See what needs forwarding

```bash
cd /var/www/hotspotfreerad
php artisan hotspot:list-ssh-forwards
```

This is purely a report — it never touches the firewall. It prints one line per router that has a live tunnel IP and an allocated port, e.g.:

```
port 22001 -> 10.9.0.11:22
```

That's a ZeroTier IP in this example (a `10.9.0.x` address) — correct for a `tunnel_mode=zerotier` router. A WireGuard-only router would print a `10.8.0.x` address instead. Either way, use exactly the IP this command prints — don't substitute `wireguard_internal_ip` by hand assuming it's always the right one.

## 3. Back up before.rules first

A mistake in this file can break `ufw reload` or your SSH session to the VPS itself. Back it up every time before editing:

```bash
sudo cp /etc/ufw/before.rules /etc/ufw/before.rules.bak.$(date +%Y%m%d%H%M%S)
```

## 4. Add the NAT rules (first router creates the block; later routers just add a line)

Open the file:

```bash
sudo nano /etc/ufw/before.rules
```

A default `/etc/ufw/before.rules` starts straight with a `*filter` table and has no `*nat` section at all. **For the first router**, add a whole new `*nat` block at the very top of the file, above the existing `*filter` line — using the real values `hotspot:list-ssh-forwards` printed (here, port `22001` → `10.9.0.11`):

```
*nat
:PREROUTING ACCEPT [0:0]
:POSTROUTING ACCEPT [0:0]

-A PREROUTING -p tcp --dport 22001 -j DNAT --to-destination 10.9.0.11:22
-A POSTROUTING -p tcp -d 10.9.0.11 --dport 22 -j MASQUERADE

COMMIT

*filter
:ufw-before-input - [0:0]
... (the rest of the file, unchanged)
```

The `POSTROUTING`/`MASQUERADE` line matters, not just the `DNAT` one — without it, the router sees the connection as coming from the original public client IP and tries to reply straight to it instead of back through the tunnel, which it has no route for. `MASQUERADE` rewrites the source to the VPS's own tunnel IP so the router's reply comes back through the VPS, which un-NATs it back to the real client.

**For every router after the first**, the `*nat`/`COMMIT` block above already exists — just add one more `PREROUTING`/`POSTROUTING` pair inside it, right before the `COMMIT` line, with that router's own port/IP.

## 5. Allow the forwarded connection through ufw's own routing chain

This is separate from step 4 — step 4 rewrites the packet's destination, this permits it to actually be routed/forwarded at all. Do this once per router:

```bash
sudo ufw route allow proto tcp from any to 10.9.0.11 port 22
```

## 6. Reload and verify

```bash
sudo ufw reload
sudo ufw status verbose
```

Confirm it still says `Status: active` with no errors. **Keep your current SSH session to the VPS open** while you test a second connection — if something's wrong, you still have a way back in to restore the backup from step 3.

From any network NOT on the tunnel:

```bash
ssh mmsradius-viewer@<VPS public IP> -p 22001
```

(The viewer account's own password is shown in the app's "Read-only login" card, same as the tunnel-only path — this only changes *where* you connect to, not *who* you log in as.)

If it fails or breaks something else, restore immediately:

```bash
sudo cp /etc/ufw/before.rules.bak.<timestamp> /etc/ufw/before.rules
sudo ufw reload
```

## 7. Set `.env` on the VPS

```env
WIREGUARD_MANAGE_SSH_FORWARDS=true
```

This flag only controls whether the mobile app's "Read-only login" card **shows** a public SSH address for a router that has one allocated — it never applies anything itself. Reuses `WIREGUARD_ENDPOINT_HOST`/`WIREGUARD_ENDPOINT_PORT` already set per `docs/wireguard-server-setup.md` — no second public-IP value to configure. Leave this `false` (the default everywhere, including local dev) until the manual setup above has actually been done for at least one router.

## Removing a forward (decommissioned router)

Not automatic. Remove that router's two lines from the `*nat` block in `/etc/ufw/before.rules`, then:

```bash
sudo ufw route delete allow proto tcp from any to <that router's forwarded tunnel IP> port 22
sudo ufw reload
```

## Honest status

This exact DNAT+MASQUERADE-over-tunnel shape is the standard pattern for port-forwarding through a VPN hub, but **has not yet been confirmed end-to-end against a real router through this specific VPS** — test with one router first (steps 4–6) before rolling it out to others.
