# Remote SSH Port-Forwarding Setup (One-Time, On The VPS)

Closes a real gap in the mobile app's "read-only login" feature: the IPs it shows (`wireguard_internal_ip`/`zerotier_ip`) only work from a device already on that tunnel — a phone on plain mobile data or home Wi-Fi genuinely cannot reach them. This doc sets up the one thing that *can* be reached from anywhere: the VPS's own public IP, which already terminates the WireGuard tunnel as its server/hub (see `docs/wireguard-server-setup.md`).

Do this once per VPS, not once per router.

## Why SSH only, not Winbox/WebFig too

All three (Winbox, SSH, WebFig) were considered. SSH is the one actually built here, deliberately:

- SSH is a mature, heavily-audited protocol routinely run on non-standard public ports in real-world deployments — that's an accepted practice, not a shortcut.
- Winbox and WebFig have both had real, historical RouterOS CVEs. Exposing either to the open internet — even on an unusual port — is a meaningfully different risk than SSH.
- "Random port" is not a real security boundary on its own against a determined scanner. It narrows what's exposed; it doesn't hide it. Treat the forwarded port as public.

Winbox/WebFig still only work over the existing tunnel IPs (the "Read-only login" card in the app) — this doc doesn't change that.

## Why this needs more than widening a firewall rule

`App\Services\RemoteSshForwardService` (the app-side half of this) only ever computes *what should be forwarded* — one external port per router, pointing at that router's own `wireguard_internal_ip:22`. Actually making a connection to `<VPS public IP>:<port>` land on the right router's SSH service is a kernel-level DNAT (destination NAT) rule, which has to live on the VPS itself. The app can't push this from inside PHP without a real, carefully-scoped way to run a privileged network command — which is exactly what this setup grants, narrowly, the same way `docs/wireguard-server-setup.md`/`docs/zerotier-fallback-setup.md` already do for their own privileged operations.

## 1. Enable IP forwarding

The VPS needs to actually forward packets between its public interface and the WireGuard interface, not just route its own traffic.

```bash
sudo sysctl -w net.ipv4.ip_forward=1
echo "net.ipv4.ip_forward=1" | sudo tee -a /etc/sysctl.d/99-hotspotfreerad-forwarding.conf
```

## 2. Install persistence for the iptables rules this will create

Plain `iptables` commands don't survive a reboot on most distros without this.

```bash
sudo apt update
sudo apt install -y iptables-persistent
```

(It'll ask to save your current rules — fine either way, this doc's script re-adds what it needs idempotently.)

## 3. Create the forward wrapper script

Takes no CLI arguments at all (reads `"<action> <port> <target_ip>"` from stdin) so its sudoers rule needs no wildcards — same reasoning `hotspotfreerad-wg-set-peer` already uses in `docs/wireguard-server-setup.md`. Idempotent: re-running `add` for an already-forwarded port is a safe no-op, not a duplicate rule.

```bash
sudo tee /usr/local/sbin/hotspotfreerad-ssh-forward > /dev/null <<'EOF'
#!/bin/sh
set -e
read -r ACTION PORT TARGET_IP

case "$ACTION" in
  add)
    iptables -t nat -C PREROUTING -p tcp --dport "$PORT" -j DNAT --to-destination "$TARGET_IP:22" 2>/dev/null \
      || iptables -t nat -A PREROUTING -p tcp --dport "$PORT" -j DNAT --to-destination "$TARGET_IP:22"
    iptables -C FORWARD -p tcp -d "$TARGET_IP" --dport 22 -j ACCEPT 2>/dev/null \
      || iptables -A FORWARD -p tcp -d "$TARGET_IP" --dport 22 -j ACCEPT
    netfilter-persistent save 2>/dev/null || true
    ;;
  remove)
    iptables -t nat -D PREROUTING -p tcp --dport "$PORT" -j DNAT --to-destination "$TARGET_IP:22" 2>/dev/null || true
    iptables -D FORWARD -p tcp -d "$TARGET_IP" --dport 22 -j ACCEPT 2>/dev/null || true
    netfilter-persistent save 2>/dev/null || true
    ;;
  *)
    echo "unknown action: $ACTION" >&2
    exit 1
    ;;
esac
EOF

sudo chmod 755 /usr/local/sbin/hotspotfreerad-ssh-forward
```

`App\Services\RemoteSshForwardService` only ever sends `add` — it deliberately never removes a forward automatically (the same "never removes a peer" precedent `WireGuardPeerSyncService` already documents), so a decommissioned router's rule is left for you to remove by hand with `remove` once you're sure it's no longer needed.

## 4. Grant the sudoers rule

```bash
sudo tee /etc/sudoers.d/hotspotfreerad-ssh-forward > /dev/null <<'EOF'
www-data ALL=(root) NOPASSWD: /usr/local/sbin/hotspotfreerad-ssh-forward
EOF

sudo chmod 440 /etc/sudoers.d/hotspotfreerad-ssh-forward
sudo visudo -c
```

Confirm `www-data` is actually the user the queue/scheduler runs as on this VPS (see `docs/deployment-architecture.md`) — adjust if different. Keep this file scoped to exactly this one script; do not widen it.

## 5. Open the forwarded port range on the VPS's own firewall

Every router gets a port starting at `Router::REMOTE_SSH_PORT_BASE` (`22000`) and counting up. If you're running `ufw` or a cloud provider firewall in front of the VPS, allow that range inbound (adjust the upper bound to comfortably cover however many routers you expect):

```bash
sudo ufw allow 22000:22200/tcp
```

## 6. Set `.env` on the VPS

```env
WIREGUARD_MANAGE_SSH_FORWARDS=true
```

Reuses `WIREGUARD_ENDPOINT_HOST`/`WIREGUARD_ENDPOINT_PORT` already set per `docs/wireguard-server-setup.md` — no second public-IP value to configure. `WIREGUARD_MANAGE_SSH_FORWARDS` is `false` by default everywhere (including local dev), so this is a safe no-op until explicitly turned on here.

## 7. Verify

```bash
cd /var/www/hotspotfreerad
sudo -u www-data php artisan hotspot:sync-ssh-forwards --dry-run
```

Should report `SSH forward sync: would forward N router(s), 0 error(s)` for however many routers already have a WireGuard tunnel IP. Drop `--dry-run` to apply immediately instead of waiting for the next scheduled run. Then from any network NOT on the tunnel:

```bash
ssh mmsradius-viewer@<VPS public IP> -p <that router's remote_ssh_port>
```

(The viewer account's own password is shown in the app's "Read-only login" card, same as the tunnel-only path — this only changes *where* you connect to, not *who* you log in as.)
