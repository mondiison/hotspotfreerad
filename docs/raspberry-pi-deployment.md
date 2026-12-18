# Raspberry Pi Deployment Guide

This guide moves HotspotFreeRAD from local Windows/XAMPP development to the Raspberry Pi that already runs MySQL/MariaDB and FreeRADIUS.

## Target Shape

```text
Raspberry Pi
    +-- Nginx or Apache
    +-- PHP-FPM
    +-- Laravel HotspotFreeRAD
    +-- MySQL/MariaDB radius database
    +-- FreeRADIUS
    +-- WireGuard
```

Laravel and FreeRADIUS should read/write the same `radius` database locally:

```env
DB_HOST=127.0.0.1
DB_DATABASE=radius
```

## 1. Install Runtime Packages

On the Raspberry Pi:

```bash
sudo apt update
sudo apt install -y nginx git unzip curl php-fpm php-cli php-mysql php-curl php-xml php-mbstring php-zip php-bcmath php-intl php-gd
```

Install Composer if missing:

```bash
php -r "copy('https://getcomposer.org/installer', 'composer-setup.php');"
php composer-setup.php
sudo mv composer.phar /usr/local/bin/composer
rm composer-setup.php
```

## 2. Clone The Repository

```bash
cd /var/www
sudo git clone https://github.com/mondiison/hotspotfreerad.git hotspotfreerad
sudo chown -R $USER:www-data /var/www/hotspotfreerad
cd /var/www/hotspotfreerad
```

## 3. Install Laravel Dependencies

```bash
composer install --no-dev --optimize-autoloader
cp .env.example .env
php artisan key:generate
```

If Node is installed on the Pi, build assets there:

```bash
npm install
npm run build
```

If Node is not installed, build assets on your development machine and deploy the generated `public/build` folder separately.

## 4. Configure `.env`

Edit:

```bash
nano .env
```

Use values like:

```env
APP_NAME=HotspotFreeRAD
APP_ENV=production
APP_DEBUG=false
APP_URL=https://your-public-portal-domain
PASSKEYS_RELYING_PARTY_ID=your-public-portal-domain
PASSKEYS_ALLOWED_ORIGINS=https://your-public-portal-domain

DB_CONNECTION=mysql
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=radius
DB_USERNAME=radius
DB_PASSWORD=your_radius_mysql_password

RADIUS_SERVER_IP=10.8.0.1
RADIUS_AUTH_PORT=1812
RADIUS_ACCT_PORT=1813

WIREGUARD_ENDPOINT_HOST=your_public_ip_or_ddns_name
WIREGUARD_ENDPOINT_PORT=13231
WIREGUARD_PUBLIC_KEY=your_pi_wireguard_public_key
WIREGUARD_INTERFACE=wg-saas
WIREGUARD_MANAGE_PEERS=true

HOTSPOT_DNS_NAME=hotspot.local
HOTSPOT_PORTAL_URL=https://mmsradius.com/hotspot/portal
SECURITY_ACTIVITY_RETENTION_DAYS=180
```

`WIREGUARD_MANAGE_PEERS=true` only belongs on the Pi, and only after completing the one-time bootstrap in [WireGuard server setup](wireguard-server-setup.md). Leave it `false` (the default) everywhere else, including local dev.

Passkeys need a secure browser origin. They work on `localhost` for development, but most browsers will not register passkeys on a plain LAN URL like `http://192.168.190.244`. For production, use your HTTPS domain in `APP_URL`, set `PASSKEYS_RELYING_PARTY_ID` to only the hostname, and set `PASSKEYS_ALLOWED_ORIGINS` to the full HTTPS origin.

For example:

```env
APP_URL=https://mondiison.16mb.com
PASSKEYS_RELYING_PARTY_ID=mondiison.16mb.com
PASSKEYS_ALLOWED_ORIGINS=https://mondiison.16mb.com
```

## 5. Run Migrations Carefully

Use normal migrate:

```bash
php artisan migrate --force
```

Do not run `migrate:fresh` on the Pi. It drops tables and can destroy FreeRADIUS data.

Create the first platform owner account:

```bash
php artisan hotspot:create-super-admin admin@example.com 'change-this-password' --name='Platform Admin'
```

Use that account to sign in at:

```text
http://your-pi-ip/login
```

## 6. Set Permissions

```bash
sudo chown -R www-data:www-data storage bootstrap/cache
sudo chmod -R ug+rwx storage bootstrap/cache
```

## 7. Link And Copy Public Storage (uploaded images)

**This is the step most likely to be missed on a fresh box or a migration, because nothing fails loudly when it is -- images just silently 404.** Every uploaded image this app serves (tenant brand logo/hero/flyer/slides via `TenantBrandService`, a shop's portal banner via `ShopBrandingService`, a user's avatar via `ProfileService`) is written to `storage/app/public/{avatars,tenant-brand,shop-brand}/...` on the `public` filesystem disk, and the web server only ever serves it through a symlink Laravel does **not** create automatically: `public/storage -> storage/app/public`.

```bash
php artisan storage:link
```

Run this on every new box, first deploy or redeploy alike -- it's a no-op if the symlink already exists, so there's no harm running it again on `13. Updating Later` below either.

**If you're moving to a new box from an existing one (e.g. migrating off the Pi to a VPS), the symlink alone is not enough.** `storage/app/public` is deliberately never git-tracked (these are runtime uploads, not code -- only `storage/app/public/.gitignore` itself is tracked), so a `git clone`/`git pull`-based deploy on the new box starts with an empty `storage/app/public` regardless of what already exists on the old one. The actual image files have to be copied across separately:

```bash
# From your own machine, or old-host-to-new-host directly
rsync -avz old-host:/var/www/hotspotfreerad/storage/app/public/ new-host:/var/www/hotspotfreerad/storage/app/public/
```

Then re-run `storage:link` and the permissions step above on the new box if you haven't already. Skipping this is exactly what produces "the app works, logins/payments work, but every tenant logo/shop banner/avatar shows a broken image" -- the database rows pointing at those paths migrate fine (they're just text columns), only the actual files under `storage/app/public` don't.

## 8. Configure Nginx

Create:

```bash
sudo nano /etc/nginx/sites-available/hotspotfreerad
```

Example:

```nginx
server {
    listen 80;
    server_name your-public-portal-domain;
    root /var/www/hotspotfreerad/public;

    index index.php index.html;

    location / {
        try_files $uri $uri/ /index.php?$query_string;
    }

    location ~ \.php$ {
        include snippets/fastcgi-php.conf;
        fastcgi_pass unix:/run/php/php-fpm.sock;
    }

    location ~ /\.(?!well-known).* {
        deny all;
    }
}
```

The exact `fastcgi_pass` path can vary by PHP version. Check available sockets:

```bash
ls /run/php/
```

Enable the site:

```bash
sudo ln -s /etc/nginx/sites-available/hotspotfreerad /etc/nginx/sites-enabled/hotspotfreerad
sudo nginx -t
sudo systemctl reload nginx
```

## 9. Optimize Laravel

```bash
php artisan config:cache
php artisan route:cache
php artisan view:cache
```

## 10. Run The Queue Worker

The app uses queued jobs for heavier production work such as payment webhooks, tenant admin email notifications, and future report exports. Keep `QUEUE_CONNECTION=database` in `.env`, then create a worker service:

```bash
sudo nano /etc/systemd/system/hotspotfreerad-worker.service
```

Use:

```ini
[Unit]
Description=HotspotFreeRAD Laravel queue worker
After=network.target mysql.service

[Service]
User=www-data
Group=www-data
Restart=always
WorkingDirectory=/var/www/hotspotfreerad
ExecStart=/usr/bin/php artisan queue:work database --queue=payments,default --sleep=3 --tries=5 --timeout=120

[Install]
WantedBy=multi-user.target
```

Enable it:

```bash
sudo systemctl daemon-reload
sudo systemctl enable --now hotspotfreerad-worker
sudo systemctl status hotspotfreerad-worker
```

After every deployment, restart the worker so it loads the newest code:

```bash
sudo systemctl restart hotspotfreerad-worker
```

If jobs pile up, check:

```bash
php artisan queue:failed
sudo journalctl -u hotspotfreerad-worker -n 100 --no-pager
```

## 11. Run Scheduled Maintenance

Laravel's scheduler keeps housekeeping jobs running, including pruning old security activity logs according to `SECURITY_ACTIVITY_RETENTION_DAYS`.

Open the `www-data` crontab:

```bash
sudo crontab -u www-data -e
```

Add:

```cron
* * * * * cd /var/www/hotspotfreerad && /usr/bin/php artisan schedule:run >> /dev/null 2>&1
```

Before deleting old audit records, you can preview the cleanup:

```bash
php artisan hotspot:prune-security-activity --days=180 --dry-run
```

Run it manually only when needed:

```bash
php artisan hotspot:prune-security-activity --days=180
```

## 12. Verify

```bash
php artisan test
php artisan migrate:status
curl -I http://127.0.0.1
```

Then open:

```text
http://your-public-portal-domain/hotspot/portal?mac=AA:BB:CC:DD:EE:FF&nasid=YOUR_ROUTER_NAS_ID
```

## 13. Updating Later

After new code is pushed to GitHub:

```bash
cd /var/www/hotspotfreerad
git pull
composer install --no-dev --optimize-autoloader
php artisan migrate --force
php artisan config:cache
php artisan route:cache
php artisan view:cache
sudo systemctl reload nginx
sudo systemctl restart hotspotfreerad-worker
```
