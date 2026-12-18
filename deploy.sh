#!/usr/bin/env bash
# One-command production deploy for the VPS.
#
#   cd /var/www/hotspotfreerad && ./deploy.sh
#   (or from anywhere: bash /var/www/hotspotfreerad/deploy.sh)
#
# Run it as your normal sudo user, not root. It stops at the first failing
# step. Composer and npm installs only run when their lock files changed in
# this pull; everything else runs every time, so it is safe to re-run.

set -euo pipefail

APP_DIR="/var/www/hotspotfreerad"
APP_USER="www-data"

step() { printf '\n\033[1;34m==> %s\033[0m\n' "$1"; }
artisan() { sudo -u "$APP_USER" php artisan "$@"; }

cd "$APP_DIR"

if [ "$(id -u)" -eq 0 ]; then
    echo "Run this as your normal sudo user, not root." >&2
    exit 1
fi

DEPLOY_USER="$(id -un)"

# Anything left owned by root (an earlier `sudo git pull` / `sudo npm ...`)
# makes git, npm or vite fail with EACCES. Hand the code back to the deploy
# user, group www-data. storage/ and bootstrap/cache stay www-data-owned (set
# below), and .env is left alone so its permissions never change by accident.
step "Fixing code ownership"
sudo find . \
    \( -path ./storage -o -path ./bootstrap/cache -o -path ./.env \) -prune \
    -o ! -user "$DEPLOY_USER" -exec chown "$DEPLOY_USER":"$APP_USER" {} +

step "Pulling latest code"
OLD_HEAD="$(git rev-parse HEAD)"
git pull --ff-only
NEW_HEAD="$(git rev-parse HEAD)"

changed() { git diff --name-only "$OLD_HEAD" "$NEW_HEAD" -- "$1" | grep -q .; }

if [ "$OLD_HEAD" = "$NEW_HEAD" ]; then
    echo "Already up to date ($NEW_HEAD); re-running the remaining steps anyway."
else
    git log --oneline "$OLD_HEAD..$NEW_HEAD"
fi

step "Maintenance mode on"
artisan down --retry=15 || true
# Bring the site back up even if a later step fails.
trap 'echo; echo "Deploy failed -- bringing the site back up."; sudo -u "$APP_USER" php artisan up || true' ERR

if changed composer.lock; then
    step "Installing PHP dependencies (composer.lock changed)"
    composer install --no-dev --optimize-autoloader --no-interaction
fi

if changed package-lock.json || [ ! -d node_modules ]; then
    step "Installing JS dependencies"
    npm ci
fi

step "Building assets"
npm run build

step "Fixing permissions"
sudo chown -R "$APP_USER":"$APP_USER" storage bootstrap/cache
sudo chmod -R ug+rwX storage bootstrap/cache

step "Running migrations"
artisan migrate --force

step "Public storage link"
[ -L public/storage ] || sudo php artisan storage:link

step "Clearing and rebuilding caches"
artisan optimize:clear
artisan optimize

step "Reloading PHP-FPM"
FPM_SERVICE="$(systemctl list-units --type=service --state=running --no-legend 'php*-fpm.service' | awk '{print $1}' | head -n1)"
if [ -n "$FPM_SERVICE" ]; then
    sudo systemctl reload "$FPM_SERVICE"
    echo "Reloaded $FPM_SERVICE"
else
    echo "No running php-fpm service found -- skipped." >&2
fi

step "Restarting queue worker"
sudo systemctl restart hotspotfreerad-worker
artisan queue:restart

step "Maintenance mode off"
trap - ERR
artisan up

step "Health check"
systemctl is-active --quiet hotspotfreerad-worker && echo "Queue worker: running" || echo "Queue worker: NOT running" >&2
systemctl is-active --quiet freeradius && echo "FreeRADIUS: running" || echo "FreeRADIUS: NOT running" >&2
artisan about --only=environment | grep -E "Environment|Debug Mode" || true

printf '\n\033[1;32mDeploy finished: %s\033[0m\n' "$(git log --oneline -1)"
