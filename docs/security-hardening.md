# Security Hardening (2026-12-12 Audit)

A security review of this codebase and its production VPS turned up two kinds of gaps: things fixable in the app itself (done in the same commit this doc first shipped with), and things that need a direct, manual action on the production server -- those were worked through live, together, with the admin running every command on the actual VPS (Claude Code has no standing SSH access of its own, and these are deliberately not the kind of change to make unattended anyway). This doc records both halves so the server-side checklist survives past any one conversation.

## What's already fixed in code

- **Rate limiting.** Neither the web login (`POST /login`), the operator mobile login (`POST /api/login`), nor the two-factor challenge (`POST /two-factor-challenge`) had any throttling at all -- unlimited password/2FA-code guessing against every admin/tenant account. `AppServiceProvider::registerRateLimiters()` adds two named limiters (`login`: email+IP keyed, 5/min; `two-factor`: challenge-session keyed, 10/min). The customer app's own OTP endpoints (`routes/api_customer.php`) already had a plain IP-based throttle before this pass.
- **Sanctum tokens now expire.** `config/sanctum.php`'s `expiration` was `null` -- every mobile bearer token (operator and customer) lived forever. Now defaults to 90 days, overridable via `SANCTUM_TOKEN_EXPIRATION_MINUTES`.
- **"Active devices, revoke this one."** There was no way to see or kill a lost/stolen phone's mobile API token short of deleting its row in the database by hand. `Api\DeviceController` (+ its `/api/client/...` mirror for the Client role) backs a new "Devices" tile in the mobile app's Account screen, and a new "Mobile App Devices" section on the web admin's own Profile page -- the latter matters specifically because a lost phone can't be used to revoke itself.
- **Trusted proxies were wide open.** `bootstrap/app.php` had `trustProxies(at: '*')` -- trusting `X-Forwarded-For` from literally any connection, not just a real reverse proxy, which lets anyone spoof the IP this app records in `SecurityActivity` logs and uses for IP-based rate limiting. The documented deployment always puts Nginx in front of PHP-FPM on the same host over a unix socket, so the safe default is now loopback only (`127.0.0.1,::1`, via the new `TRUSTED_PROXIES` env var).
- **`SESSION_SECURE_COOKIE` had no fallback** -- an unset value in production silently shipped session cookies without the `Secure` flag. Now defaults to `true` whenever `APP_ENV=production`.
- **`APP_DEBUG` production safety net.** `.env.example` ships `APP_DEBUG=true` with nothing stopping a production `.env` from silently inheriting it (leaking stack traces and config secrets to every visitor who triggers an error). This can't fix a misconfigured `.env` by itself, but `AppServiceProvider::warnIfDebugModeIsOnInProduction()` now logs a loud, rate-limited `CRITICAL` line if that combination is ever detected in production -- check `storage/logs/laravel.log` for it after deploying, and **confirm directly on the VPS that the real production `.env` has `APP_DEBUG=false`** regardless.

## VPS checklist status

**Update (2026-12-12): worked through this entire checklist live, directly on the production VPS.** Real hostnames/IPs/usernames are deliberately not repeated here (see `.local-notes/infra-settings.md`, which is git-ignored, for the actual values and exact commands used) — this section just records what's done and what, if anything, is still open, so a future reader doesn't have to re-derive it from scratch or wonder whether this checklist was ever actually acted on.

### 1. Stop using root for everyday SSH access — ✅ done

A real non-root sudo user now exists, with SSH key-only login (confirmed: a fresh key pair generated on the admin's own machine, installed as that user's `authorized_keys`, login tested and working, `sudo` tested and working) — root SSH login and password authentication are both now fully disabled (`PermitRootLogin no`, `PasswordAuthentication no`), confirmed via `sshd -T`'s authoritative merged-config output *before* restarting sshd, and confirmed again live afterward (a root login attempt is now rejected outright with `Permission denied (publickey)`, no password prompt offered at all).

One real gotcha hit along the way, worth remembering for any future sshd config change: this VPS's `/etc/ssh/sshd_config.d/` already had two files with **directly contradictory** values for the same setting (`PasswordAuthentication yes` in one, `no` in the other). OpenSSH uses the *first* value it encounters per directive and silently ignores later duplicates — so the fix file had to be named to sort *before* the conflicting ones alphabetically, not after (the intuitive "add a new file, it'll override the old ones" assumption is backwards for sshd_config). Always verify with `sudo sshd -T | grep -i <setting>` (the authoritative, fully-merged config) rather than reasoning about file load order by hand.

### 2. Install fail2ban — ✅ done

Installed, enabled, and confirmed watching `sshd` (`sudo fail2ban-client status sshd`).

### 3. Audit the live `ufw` rule set against what this app actually needs — ✅ confirmed clean

Checked live: the RADIUS ports (UDP 1812/1813) were already correctly scoped to the tunnel subnets only (not "Anywhere") — the earlier incident documented in `CLAUDE.md`'s "FreeRADIUS down entirely" entry had already been fixed. Standard ports (22/80/443, WireGuard's UDP port) present and accounted for. Re-run this check after any future VPS migration or major package change regardless — that's exactly how the RADIUS gap and the `iptables-persistent` incident both happened the first time.

### 4. Restrict every per-router SSH-forwarded port by source IP — ✅ closed differently, and better

Found one such forward live and open to the entire internet with no source restriction at all. Rather than just narrowing it to one IP (the admin connects from several different, regularly-changing networks — office, home, mobile broadband — so a static IP allowlist would have broken routinely), the admin's own device was instead added as an authorized member of this project's existing self-hosted ZeroTier network (the same tunnel the affected router already uses) — confirmed working end-to-end with a real interactive login to the router over that tunnel. The public port-forward (and its NAT rule) was then removed entirely, closing the exposure completely rather than narrowing it.

One thing that didn't behave as the setup doc assumed: removing the forward from `/etc/ufw/before.rules` and running `ufw reload` did **not** fully clear the equivalent rule from the live kernel NAT table — it stayed present as a duplicate, with no cron job, systemd unit, or script found that would explain it reappearing. Had to be removed directly from the live table (`iptables -t nat -D ...`) as a one-off. Worth treating `ufw reload` as "reapplies what's declared, doesn't guarantee removal of a stray rule already live outside that config" rather than a guaranteed full flush, the next time a NAT rule needs to come out.

Two *other* routers currently have a desired-but-never-applied forward (per `php artisan hotspot:list-ssh-forwards`) — confirmed these were never actually added to the firewall at all, so there's no live exposure there; nothing to act on unless/until that feature is actually wanted for those two.

The longer-term, code-level fix suggested below (a reconciling scheduled command) is still not attempted — the ZeroTier-membership approach solves the one case that came up directly, but a future router that genuinely needs a public-facing forward (no ZeroTier/WireGuard reachability at all) would still hit this same manual, audit-by-hand process. A `routers.ssh_forward_allowed_ip` column plus a scheduled command that reconciles `ufw` rules the same way `hotspot:sync-wireguard-peers` already reconciles WireGuard peers would close that gap properly — worth a dedicated follow-up if this list of forwarded ports grows past what's comfortable to audit by hand.

### 5. Check `/etc/sudoers.d/` for anything wildcarded — ✅ confirmed clean

Reviewed live: every existing entry (the app's own passwordless FreeRADIUS-restart/ZeroTier-permission-fix commands) names one exact binary, no wildcards. The only other entry found was a stock cloud-init `root ALL=(ALL) NOPASSWD:ALL` line — harmless on its own (root already has that power inherently; this grants nothing beyond what root already is), though it's a sign of the root-only-access era this VPS has now moved past. The new sudo user's own access is the normal password-gated `%sudo` group grant, not a NOPASSWD entry.

### 6. Confirm the real production `.env` — ✅ done, and a real live finding fixed

Checked directly on the VPS and found a genuine, live misconfiguration: **`APP_DEBUG=true` with `APP_ENV=production`** — exactly the dangerous combination `AppServiceProvider::warnIfDebugModeIsOnInProduction()` exists to catch, confirmed actually present rather than theoretical. Fixed directly (`APP_DEBUG=false`), confirmed via `php artisan about` showing `Debug Mode: OFF`, and the persistent queue worker (`hotspotfreerad-worker.service`) restarted so it picks up the change too — that service caches config in memory at its own startup and does **not** re-read `.env` just because the file changed, the same gotcha this project has hit before for other long-running processes. `SESSION_SECURE_COOKIE` was already correctly set to `true`.

### Not yet done

- `TRUSTED_PROXIES` wasn't set in the production `.env` at all yet — harmless once this repo's own hardening commit (which gives it a safe loopback-only default even when unset) is actually deployed to this VPS, but worth confirming that deploy has happened rather than assuming.
- Pending OS package updates (4+, flagged on every login) and a required system restart — deferred deliberately, since a reboot deserves its own planned window, not a tail-end addition to a live security session.
