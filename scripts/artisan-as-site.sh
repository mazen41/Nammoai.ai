#!/bin/bash
# Run artisan as the site user (the same user PHP-FPM runs as), so
# compiled views/caches/logs it creates are always rewritable by the
# web server. Use this instead of bare `php artisan` in root shells:
#
#   scripts/artisan-as-site.sh view:cache
#   scripts/artisan-as-site.sh tinker --execute="..."
#
# Override with SITE_USER=... / PHP_BIN=... if the host differs.
set -u

SITE_USER="${SITE_USER:-nammoai-magicai}"
PHP_BIN="${PHP_BIN:-php}"
cd "$(dirname "$0")/.." || exit 1

if [ "$(id -un)" = "$SITE_USER" ]; then
    exec "$PHP_BIN" artisan "$@"
elif [ "$(id -u)" = "0" ] && id "$SITE_USER" >/dev/null 2>&1; then
    exec sudo -H -u "$SITE_USER" "$PHP_BIN" artisan "$@"
else
    exec sudo -H -u "$SITE_USER" "$PHP_BIN" artisan "$@"
fi
