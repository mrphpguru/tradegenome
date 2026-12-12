#!/usr/bin/env bash
# Install / update the lab-only public site on the server (doc 111 §10). Run as root on the server:
#   bash install.sh /root/tradegenome-<sha>.tar.gz
# The tarball (on the T40): git archive --format=tar.gz -o tradegenome-<sha>.tar.gz HEAD -- . ':!storage' ':!docs' ':!tests' ':!mockups' ':!sidecar' ':!sidecar-fyers'
# (design/ and bots/ are needed: the Vite build reads design/tokens.json and Sentinel's viewer/static/*.js).
# MySQL needs, once, as admin: SET PERSIST log_bin_trust_function_creators = 1 (Sentinel's append-only triggers).
# First run deletes the previous full app (owner 12 Dec 2026), keeping only its database login for the new .env.
set -euo pipefail
TAR=${1:?tarball}
APP=/var/www/tradegenome
NEW=$APP.new
rm -rf "$NEW"; mkdir -p "$NEW"; tar -xzf "$TAR" -C "$NEW"
if [ -f "$APP/.env" ] && ! grep -q '^PUBLIC_SITE_ONLY=true' "$APP/.env"; then   # first run: the old full app
  cp "$(dirname "$0")/env.template" "$NEW/.env"
  grep -E '^DB_(HOST|PORT|DATABASE|USERNAME|PASSWORD)=' "$APP/.env" >> "$NEW/.env"   # never printed
  rm -rf "$APP"   # the old full app (owner 12 Dec 2026: delete it; its broker keys go with it)
  echo "APP_KEY=" >> "$NEW/.env"
  KEYGEN=1
else
  cp "$APP/.env" "$NEW/.env"; cp -a "$APP/storage/." "$NEW/storage/" 2>/dev/null || true
  rm -rf "$APP.prev"; mv "$APP" "$APP.prev"; KEYGEN=0
fi
mv "$NEW" "$APP"; cd "$APP"
mkdir -p storage/app/public storage/framework/{cache,sessions,views} storage/logs bootstrap/cache
COMPOSER_ALLOW_SUPERUSER=1 composer install --no-dev --optimize-autoloader --no-interaction -q
[ "$KEYGEN" = 1 ] && php artisan key:generate --force -q
npm ci --no-audit --no-fund --silent
npm run build --silent   # separate lines: a failure in an && chain would not stop set -e
rm -rf node_modules
chown -R www-data:www-data storage bootstrap/cache; chmod 640 .env; chown root:www-data .env
php artisan migrate --force
php artisan config:cache -q && php artisan route:cache -q && php artisan view:cache -q
php artisan storage:link -q 2>/dev/null || true
systemctl reload php8.3-fpm
echo "installed $(cat REVISION 2>/dev/null || true)"
