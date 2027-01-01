#!/bin/bash

# Laravel Deployment Script
# Run this after git pull to fix permissions and cache issues

echo "🚀 Starting deployment script..."

# Navigate to project directory
cd /home/nammoai-magicai/htdocs/magicai.nammoai.com

# Fix storage permissions
echo "📁 Fixing storage permissions..."
mkdir -p storage/framework/cache/data
mkdir -p storage/framework/views
mkdir -p storage/framework/sessions
mkdir -p storage/logs
chmod -R 775 storage
chmod -R 775 bootstrap/cache

# Autoload must be regenerated when extensions are added/removed:
# MarketplaceServiceProvider registers a provider only if its class exists.
echo "🧩 Regenerating autoload..."
composer dump-autoload --no-interaction

# Run migrations before rebuilding caches
echo "🗄️ Running migrations..."
php artisan migrate --force

# Clear all caches
echo "🧹 Clearing caches..."
php artisan cache:clear
php artisan config:clear
php artisan view:clear
php artisan route:clear

# Regenerate DB-backed menu (dedupe/labels) and clear menu caches
php artisan tinker --execute="app(App\\Services\\Common\\MenuService::class)->regenerate();"

# Rebuild cache for better performance
echo "⚡ Optimizing application..."
# No config:cache: booting mutates view.paths (Theme::set) and caching bakes the
# mutated paths in, breaking theme scan/asset fallback on later requests.
php artisan config:clear
php artisan route:cache
php artisan view:cache

# Artisan/composer above may run as root; PHP-FPM runs as the site user and
# must be able to rewrite compiled views/caches/logs, otherwise pages 500
# with file_put_contents Permission denied.
if [ "0" = "0" ] && id nammoai-magicai >/dev/null 2>&1; then
    chown -R nammoai-magicai:nammoai-magicai storage bootstrap/cache
    chmod -R ug+rwX storage bootstrap/cache
fi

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
