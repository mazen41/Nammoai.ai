#!/bin/bash

# Laravel Deployment Script
# Run this after git pull to fix permissions and cache issues

echo "🚀 Starting deployment script..."

# Navigate to project directory
cd /home/nammoai-magicai/htdocs/magicai.nammoai.com

# Fix storage permissions: setgid + default ACLs so files created by
# root deploys/tests stay rewritable by PHP-FPM (site user).
echo "📁 Fixing storage permissions..."
bash scripts/fix-storage-permissions.sh

# Autoload must be regenerated when extensions are added/removed:
# MarketplaceServiceProvider registers a provider only if its class exists.
echo "🧩 Regenerating autoload..."
if [ "$(id -u)" = "0" ] && id nammoai-magicai >/dev/null 2>&1; then
    sudo -H -u nammoai-magicai composer dump-autoload --no-interaction
else
    composer dump-autoload --no-interaction
fi

# Run migrations before rebuilding caches
echo "🗄️ Running migrations..."
bash scripts/artisan-as-site.sh migrate --force

# Clear all caches
echo "🧹 Clearing caches..."
bash scripts/artisan-as-site.sh cache:clear
bash scripts/artisan-as-site.sh config:clear
bash scripts/artisan-as-site.sh view:clear
bash scripts/artisan-as-site.sh route:clear

# Regenerate DB-backed menu (dedupe/labels) and clear menu caches
bash scripts/artisan-as-site.sh tinker --execute="app(App\\Services\\Common\\MenuService::class)->regenerate();"

# Rebuild cache for better performance
echo "⚡ Optimizing application..."
# No config:cache: booting mutates view.paths (Theme::set) and caching bakes the
# mutated paths in, breaking theme scan/asset fallback on later requests.
bash scripts/artisan-as-site.sh config:clear
bash scripts/artisan-as-site.sh route:cache
bash scripts/artisan-as-site.sh view:cache

# Final ownership/ACL pass: PHP-FPM (site user) must be able to rewrite
# compiled views/caches/logs, otherwise pages 500 with
# file_put_contents Permission denied. Artisan above already ran as the
# site user; this also repairs anything created as root outside deploy.
bash scripts/fix-storage-permissions.sh

# Restart queue worker if the unit is installed (see docs/queue-worker.md)
if systemctl list-unit-files ai-nammoai-queue.service >/dev/null 2>&1; then
    systemctl restart ai-nammoai-queue || true
fi

# Clear opcode cache if opcache is enabled
echo "🔄 Clearing opcode cache..."
if [ -f /etc/php/*/fpm/php.ini ]; then
    systemctl reload php-fpm
fi

echo "✅ Deployment completed successfully!"
