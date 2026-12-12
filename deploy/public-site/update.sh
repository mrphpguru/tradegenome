#!/usr/bin/env bash
# Update the public site on the server (doc 111 §10.5). Run as root on the server:
#   bash /var/www/tradegenome/deploy/public-site/update.sh
# /var/www/tradegenome is a git checkout of main (read-only deploy key /root/.ssh/tg_github_deploy, Host github.com in
# /root/.ssh/config). The .env (PUBLIC_SITE_ONLY=true, no broker keys) is not in git and stays.
set -euo pipefail
cd /var/www/tradegenome
php artisan down --retry=30 -q || true
git -c safe.directory=/var/www/tradegenome pull --ff-only -q
COMPOSER_ALLOW_SUPERUSER=1 composer install --no-dev --optimize-autoloader --no-interaction -q
npm ci --no-audit --no-fund --silent
npm run build --silent
rm -rf node_modules
php artisan migrate --force
php artisan config:cache -q
php artisan route:cache -q
php artisan view:cache -q
chown -R www-data:www-data storage bootstrap/cache
systemctl reload php8.3-fpm
php artisan up -q
echo "updated to $(git -c safe.directory=/var/www/tradegenome log -1 --format='%h %s' | cut -c1-80)"
