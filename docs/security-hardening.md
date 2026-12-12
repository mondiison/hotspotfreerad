# Security Hardening (2026-12-12 Audit)

A security review of this codebase and its production VPS turned up two kinds of gaps: things fixable in the app itself (done, in the same commit this doc ships with), and things that need a direct, manual action on the production server (not done -- this session has no SSH access to the VPS, and these are deliberately not the kind of change to make unattended anyway). This doc records both halves so the server-side checklist survives past this one conversation.

## What's already fixed in code

- **Rate limiting.** Neither the web login (`POST /login`), the operator mobile login (`POST /api/login`), nor the two-factor challenge (`POST /two-factor-challenge`) had any throttling at all -- unlimited password/2FA-code guessing against every admin/tenant account. `AppServiceProvider::registerRateLimiters()` adds two named limiters (`login`: email+IP keyed, 5/min; `two-factor`: challenge-session keyed, 10/min). The customer app's own OTP endpoints (`routes/api_customer.php`) already had a plain IP-based throttle before this pass.
- **Sanctum tokens now expire.** `config/sanctum.php`'s `expiration` was `null` -- every mobile bearer token (operator and customer) lived forever. Now defaults to 90 days, overridable via `SANCTUM_TOKEN_EXPIRATION_MINUTES`.
- **"Active devices, revoke this one."** There was no way to see or kill a lost/stolen phone's mobile API token short of deleting its row in the database by hand. `Api\DeviceController` (+ its `/api/client/...` mirror for the Client role) backs a new "Devices" tile in the mobile app's Account screen, and a new "Mobile App Devices" section on the web admin's own Profile page -- the latter matters specifically because a lost phone can't be used to revoke itself.
- **Trusted proxies were wide open.** `bootstrap/app.php` had `trustProxies(at: '*')` -- trusting `X-Forwarded-For` from literally any connection, not just a real reverse proxy, which lets anyone spoof the IP this app records in `SecurityActivity` logs and uses for IP-based rate limiting. The documented deployment always puts Nginx in front of PHP-FPM on the same host over a unix socket, so the safe default is now loopback only (`127.0.0.1,::1`, via the new `TRUSTED_PROXIES` env var).
- **`SESSION_SECURE_COOKIE` had no fallback** -- an unset value in production silently shipped session cookies without the `Secure` flag. Now defaults to `true` whenever `APP_ENV=production`.
- **`APP_DEBUG` production safety net.** `.env.example` ships `APP_DEBUG=true` with nothing stopping a production `.env` from silently inheriting it (leaking stack traces and config secrets to every visitor who triggers an error). This can't fix a misconfigured `.env` by itself, but `AppServiceProvider::warnIfDebugModeIsOnInProduction()` now logs a loud, rate-limited `CRITICAL` line if that combination is ever detected in production -- check `storage/logs/laravel.log` for it after deploying, and **confirm directly on the VPS that the real production `.env` has `APP_DEBUG=false`** regardless.

## What still needs manual action on the VPS

None of this can be done from this repository or this session -- it needs someone with SSH access to the production box (`root@189.105.54.16` per `.local-notes/infra-settings.md`) to run these directly. Treat this as a checklist, not a one-time afterthought -- re-check it after any VPS migration or major package change (the `ufw` drift below has already happened once for exactly that reason).

### 1. Stop using root for everyday SSH access

The VPS currently has root-only SSH, no separate sudo user. If root's key or password is ever compromised, there is no account to notice or contain the breach from.

```bash
# As root, create a real admin user and give it sudo:
adduser deploy
usermod -aG sudo deploy

# Copy your SSH public key to it, then test logging in as `deploy`
# BEFORE touching root's own access at all:
rsync --archive --chown=deploy:deploy ~/.ssh /home/deploy

# Once `ssh deploy@<vps-ip>` + `sudo` both work, disable root SSH login
# and password auth entirely:
sudo nano /etc/ssh/sshd_config
#   PermitRootLogin no
#   PasswordAuthentication no
sudo systemctl restart sshd
```

### 2. Install fail2ban

Nothing currently locks out an IP after repeated failed SSH login attempts.

```bash
sudo apt install -y fail2ban
sudo systemctl enable --now fail2ban
# sane defaults ship out of the box for sshd; confirm it's watching:
sudo fail2ban-client status sshd
```

### 3. Audit the live `ufw` rule set against what this app actually needs

`ufw` has a real, confirmed history of drifting on this box -- RADIUS ports (UDP 1812/1813) were silently missing for a stretch (a real production outage, documented in `CLAUDE.md`'s own "FreeRADIUS down entirely" entry), and installing `iptables-persistent` once removed `ufw` outright and took the firewall down with it entirely. Nothing automatically catches this; it's only ever found after something breaks.

Run `sudo ufw status verbose` and confirm it has, at minimum:

```
22/tcp     (SSH -- or your new deploy user's own port, if changed)
80/tcp     (HTTP -- Nginx)
443/tcp    (HTTPS -- Nginx, if TLS terminates here)
13231/udp  (WireGuard, see .local-notes/infra-settings.md for the real port)
1812/udp   from 10.8.0.0/24, 10.9.0.0/24 (RADIUS auth -- tunnel subnets only, never "Anywhere")
1813/udp   from 10.8.0.0/24, 10.9.0.0/24 (RADIUS accounting -- same scoping)
```

Plus one rule per router that's opted into the "remote access" SSH port-forwarding feature (see item 4 below). If any of these is missing, re-add it (`sudo ufw allow <port>/<proto>` or the scoped `from <subnet> to any port <port> proto <proto>` form for the RADIUS ports) and re-verify. Make this check part of any future "something stopped working" investigation on this box, not just a one-time fix.

### 4. Restrict every per-router SSH-forwarded port by source IP

The opt-in remote-access feature (`docs/remote-ssh-forwarding-setup.md`) opens a real public port on the VPS per router. Today, whether each one is source-IP-restricted is a manual, by-hand `ufw` edit with no code-level enforcement or audit trail -- easy for one to end up world-open without anyone noticing, since nothing in this app currently tracks or checks it.

For each forwarded port currently open, confirm it's scoped to a known source (your own office/home IP, a VPN range, etc.), not "Anywhere":

```bash
sudo ufw status numbered
# For any rule like "2201 ALLOW Anywhere", replace it:
sudo ufw delete <rule-number>
sudo ufw allow from <your-known-ip> to any port 2201 proto tcp
```

A longer-term, code-level fix (not attempted in this pass) would be a `routers.ssh_forward_allowed_ip` column plus a scheduled command that reconciles `ufw` rules the same way `hotspot:sync-wireguard-peers` already reconciles WireGuard peers -- worth a dedicated follow-up if this list of forwarded ports grows past what's comfortable to audit by hand.

### 5. Check `/etc/sudoers.d/` for anything wildcarded

This app's own OS user has a few passwordless `sudo` entries by design (restarting FreeRADIUS, fixing ZeroTier's `authtoken.secret` permissions -- both documented in `docs/zerotier-fallback-setup.md`/`CLAUDE.md`), scoped to fixed, specific commands. That scoping is only as good as the actual file on disk -- a mis-scoped wildcard entry (e.g. `www-data ALL=(ALL) NOPASSWD: ALL` or a command with an unescaped glob) is a straight privilege-escalation path from any future application-level RCE.

```bash
sudo cat /etc/sudoers.d/*
```

Every line should name one exact binary with no wildcards in its arguments (e.g. `www-data ALL=(ALL) NOPASSWD: /usr/bin/systemctl restart freeradius`, never `/usr/bin/systemctl *` or a bare `ALL`). Fix any that aren't.

### 6. Confirm the real production `.env`

Directly on the VPS, not from this repo's `.env.example`:

```bash
grep -E '^(APP_DEBUG|APP_ENV|SESSION_SECURE_COOKIE)=' /var/www/hotspotfreerad/.env
```

Expected: `APP_ENV=production`, `APP_DEBUG=false`. `SESSION_SECURE_COOKIE` can be left unset now that it defaults correctly in production (see above), but it's fine to set it explicitly too.
