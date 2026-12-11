# FreeRADIUS + MySQL Setup (From Scratch)

This is the one piece the existing deployment docs never wrote down. `docs/raspberry-pi-deployment.md` deploys the **Laravel app** onto a box that "already runs MySQL and FreeRADIUS" -- it was written after that part was already done by hand on the Pi, and nothing in this repo documents how. This guide fills that gap: installing MySQL and FreeRADIUS 3 themselves, creating the `radius` database and schema, and wiring FreeRADIUS to read/write that same database -- so a brand-new box (a fresh VPS, or a replacement Pi after hardware failure) can be bootstrapped from nothing, in writing, instead of from memory.

## Where this fits

Three documents now cover the full stack, in the order you actually run them on a brand-new box:

1. **This guide** -- MySQL + FreeRADIUS + the `radius` database schema. Nothing above this layer works without it.
2. `docs/wireguard-server-setup.md` -- the WireGuard tunnel server, so routers can reach the box at all.
3. `docs/raspberry-pi-deployment.md` -- the Laravel app itself, which reads/writes the same `radius` database this guide creates.

## If you're migrating from an existing Pi (read this first)

**Prefer copying the Pi's real, already-working FreeRADIUS config over reconstructing it from this guide.** This guide is written for a genuinely fresh box with nothing on it, and a few of its steps (the SQL module's exact field names, whether dynamic NAS clients are already enabled) are standard, well-documented FreeRADIUS behavior but haven't been directly confirmed against *your* Pi's actual running config, since nothing in this codebase has ever read it. The safer, more accurate path for an existing-system migration:

```bash
# On the Pi, package up the real config
sudo tar czf freeradius-config.tar.gz -C /etc freeradius

# Copy it to the VPS (from your own machine, or Pi-to-VPS directly)
scp pi-host:freeradius-config.tar.gz vps-host:/tmp/

# On the VPS, after installing the freeradius/freeradius-mysql packages (step 1 below)
# so the right package version/directory layout already exists:
sudo systemctl stop freeradius
sudo tar xzf /tmp/freeradius-config.tar.gz -C /etc
sudo chown -R freerad:freerad /etc/freeradius
```

Then still do the MySQL steps below (2-3) with a fresh `mysqldump`/restore of the Pi's real `radius` database instead of importing the blank schema -- that's how Part A of the VPS migration plan already has you moving the data anyway. Steps 4-6 below become "confirm this matches what you just copied," not "configure it from scratch." If you ever *do* need the from-scratch version (e.g. the Pi is gone with no backup), the rest of this guide stands on its own.

**This `/etc/freeradius` copy does not bring the Laravel app's own uploaded images across** (tenant brand logo/hero/flyer/slides, shop portal banners, user avatars) -- those live under the app's own `storage/app/public/`, a completely separate directory this guide never touches, and (confirmed live 2026-12-11, exactly this symptom: images worked on the Pi, then silently 404'd once the app was moved to the VPS) a plain `git clone`/`git pull`-based app deploy never copies them either, since that directory is deliberately not git-tracked. See `docs/raspberry-pi-deployment.md`'s own "Link And Copy Public Storage" step for the `rsync` + `php artisan storage:link` fix -- do that as part of the same migration, not as an afterthought once someone notices a broken image.

## 1. Install packages

```bash
sudo apt update
sudo apt install -y mysql-server freeradius freeradius-mysql
```

Debian/Ubuntu's `freeradius` package is FreeRADIUS 3.x, matching what this app expects. `freeradius-mysql` is the separate package providing the `rlm_sql_mysql` driver module -- without it, the `sql` module below can't load.

Secure the MySQL install (sets a root password, removes the test database/anonymous users):

```bash
sudo mysql_secure_installation
```

## 2. Create the `radius` database and MySQL user

```bash
sudo mysql -u root -p
```

```sql
CREATE DATABASE radius;
CREATE USER 'radius'@'localhost' IDENTIFIED BY 'your_radius_mysql_password';
GRANT ALL PRIVILEGES ON radius.* TO 'radius'@'localhost';
FLUSH PRIVILEGES;
EXIT;
```

Use a real, unique password -- this is the same `DB_USERNAME=radius`/`DB_PASSWORD=...` pair `docs/raspberry-pi-deployment.md`'s own `.env` example already expects, since Laravel and FreeRADIUS connect to this exact same database as the same user.

## 3. Import FreeRADIUS's own SQL schema

FreeRADIUS ships the standard `radcheck`/`radreply`/`radacct`/`nas`/etc. table definitions as a `.sql` file inside its own package -- don't hand-write these tables. Locate the exact file first, since the precise path can shift slightly between package versions:

```bash
find /etc/freeradius -iname "schema.sql" -path "*mysql*"
```

This is almost always `/etc/freeradius/3.0/mods-config/sql/main/mysql/schema.sql` on Debian/Ubuntu -- use whatever the `find` command above actually returns. Import it:

```bash
mysql -u radius -p radius < /etc/freeradius/3.0/mods-config/sql/main/mysql/schema.sql
```

Confirm the tables landed:

```bash
mysql -u radius -p radius -e "SHOW TABLES;"
```

You should see `radcheck`, `radreply`, `radgroupcheck`, `radgroupreply`, `radusergroup`, `radacct`, `radpostauth`, and `nas` -- these are the exact tables `App\Services\RadiusProvisioningService` reads and writes directly from the Laravel app.

## 4. Configure the SQL module

```bash
sudo nano /etc/freeradius/3.0/mods-available/sql
```

Set (the file's own comments explain each option, these are the ones that must change from their defaults):

```
driver = "rlm_sql_mysql"
dialect = "mysql"

server = "localhost"
port = 3306
login = "radius"
password = "your_radius_mysql_password"
radius_db = "radius"
```

Enable the module:

```bash
sudo ln -s /etc/freeradius/3.0/mods-available/sql /etc/freeradius/3.0/mods-enabled/sql
```

## 5. Enable SQL in the virtual server

```bash
sudo nano /etc/freeradius/3.0/sites-enabled/default
```

FreeRADIUS's stock `default` site already has an `sql` line, commented out, in each of these four sections -- uncomment all four (don't add new ones, just remove the leading `#`):

- `authorize { ... }`
- `accounting { ... }`
- `session { ... }`
- `post-auth { ... }`

This is what makes a MAC-auth/PAP check actually query the `radcheck`/`radusergroup`/`radgroupreply` tables, and what makes every accounting interim-update/start/stop packet get written into `radacct` -- both of which this app's whole hotspot/PPPoE/POS flow depends on.

## 6. Dynamic NAS clients (reading routers from the `nas` table)

This app writes every router's entry into the `nas` SQL table directly (`RadiusProvisioningService::syncRouter()`) rather than ever touching `clients.conf` on the box -- per `CLAUDE.md`, adding a router through the admin panel is never followed by a manual Pi-side config edit anywhere in this codebase's documented flow. For that to work, FreeRADIUS has to be told to read its allowed-client list from SQL instead of (or alongside) the static file. In the same `sql` module file from step 4:

```
read_clients = yes
client_table = "nas"
```

**Not independently confirmed from this guide alone**: whether your specific FreeRADIUS version re-reads a newly-inserted `nas` row without a restart, or only loads dynamic clients once at startup. If a freshly-added router's RADIUS requests aren't recognized immediately in testing, `sudo systemctl restart freeradius` (not just the live RouterOS side) is the safe fallback -- worth confirming once against a real test router on whichever box you're setting this up on, the same honesty this codebase already applies to every other unconfirmed RouterOS/FreeRADIUS behavior.

`clients.conf` itself needs no changes beyond what ships by default (a `client localhost { ... }` stanza for local testing) -- every real router's client definition comes from the `nas` table instead.

## 7. Point Laravel's `.env` at this same database

This is already documented in `docs/raspberry-pi-deployment.md` step 4 -- just confirming the values line up with what you created above:

```env
DB_CONNECTION=mysql
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=radius
DB_USERNAME=radius
DB_PASSWORD=your_radius_mysql_password

RADIUS_SERVER_IP=10.8.0.1
RADIUS_AUTH_PORT=1812
RADIUS_ACCT_PORT=1813
```

`RADIUS_SERVER_IP` is the WireGuard tunnel-internal address (see `docs/wireguard-server-setup.md`), not this box's public IP -- every router's own `/radius add address=...` line points at this value.

## 8. Start and verify

```bash
sudo systemctl enable --now freeradius
sudo systemctl status freeradius
```

Run FreeRADIUS in foreground debug mode to watch a real auth attempt (stop the background service first, `Ctrl+C` to exit back to the normal service afterward):

```bash
sudo systemctl stop freeradius
sudo freeradius -X
```

A local test using the default `testing123` secret FreeRADIUS ships for `127.0.0.1` (confirm this hasn't been changed in your `clients.conf`):

```bash
radtest testuser testpass 127.0.0.1 0 testing123
```

This won't actually authenticate (there's no `testuser` row in `radcheck` yet), but a response of any kind -- even a clean reject -- confirms the service is listening and the SQL module loaded without error. Once a real router is pointed at this box, `php artisan tinker` querying `radacct`/`radpostauth` for real rows, or the admin panel's own Live/Insight tabs, are the real end-to-end check.

## 9. Open the RADIUS ports on the firewall

**Confirmed live 2026-12-08, the hard way**: FreeRADIUS listening on 1812/1813 is not the same as those ports actually being reachable. On a `ufw`-managed box (the KVM VPS this doc already targets), `ufw`'s own default policy is `deny (incoming)` -- SSH, HTTP/HTTPS, and the WireGuard port itself all need their own explicit allow rules (see `docs/wireguard-server-setup.md`), and RADIUS is no different, but it's easy to miss since nothing fails loudly: a router's login attempts just time out ("RADIUS server is not responding" in the router's own log) rather than being rejected, which looks identical to a router-side problem until you actually check the request/timeout counters with `/radius monitor 0` or run `freeradius -X` and watch nothing arrive at all. This exact gap caused a real, extended production outage once already -- see CLAUDE.md's "The real root cause of a long-standing captive-portal... loop" entry for the full story.

```bash
sudo ufw allow from 10.8.0.0/24 to any port 1812 proto udp
sudo ufw allow from 10.8.0.0/24 to any port 1813 proto udp
sudo ufw allow from 10.9.0.0/24 to any port 1812 proto udp
sudo ufw allow from 10.9.0.0/24 to any port 1813 proto udp
sudo ufw status verbose
```

Scoped to the WireGuard (`10.8.0.0/24`) and ZeroTier (`10.9.0.0/24`) tunnel subnets specifically, not "Anywhere" -- RADIUS is only ever meant to be reachable from a router already on one of these tunnels, never the raw public internet, and FreeRADIUS's own per-NAS shared secret is a separate, independent layer of protection on top of this network-level restriction. If this VPS's firewall is ever rebuilt from scratch, re-add these four rules before assuming RADIUS "isn't working" -- a plain `apt install -y ufw` only restores `ufw`'s own stock defaults, not these.
