#!/bin/bash
# Make storage/ and bootstrap/cache permanently writable by PHP-FPM
# (site user) no matter who creates files in them (root deploys,
# ad-hoc root artisan/render tests, queue worker, ...).
#
# Three layers, so any one of them is enough on its own:
#   1. setgid directories  -> new files inherit the site group
#   2. default ACLs        -> new files are group-writable regardless
#                             of the creator's umask (needs `acl` pkg)
#   3. ownership reset     -> existing root-owned files are handed back
#
# Safe to run repeatedly. Run as root for the full effect; as the site
# user it still fixes modes/ACLs on files it owns.
set -u

SITE_USER="${SITE_USER:-nammoai-magicai}"
SITE_GROUP="${SITE_GROUP:-$SITE_USER}"
cd "$(dirname "$0")/.." || exit 1

mkdir -p storage/framework/cache/data storage/framework/views \
         storage/framework/sessions storage/logs bootstrap/cache

for dir in storage bootstrap/cache; do
    if [ "$(id -u)" = "0" ] && id "$SITE_USER" >/dev/null 2>&1; then
        chown -R "$SITE_USER:$SITE_GROUP" "$dir" 2>/dev/null || true
    fi
    # Group-writable everything, setgid on every directory so files
    # created later inherit the site group instead of the creator's.
    chmod -R ug+rwX "$dir" 2>/dev/null || true
    find "$dir" -type d -exec chmod g+s {} + 2>/dev/null || true
    if command -v setfacl >/dev/null 2>&1; then
        # Access ACLs for existing files/dirs + default ACLs on dirs so
        # future files get group rwx even under umask 022.
        setfacl -R -m "u:$SITE_USER:rwx,g:$SITE_GROUP:rwx,m::rwx" "$dir" 2>/dev/null || true
        find "$dir" -type d -exec setfacl -m \
            "d:u:$SITE_USER:rwx,d:g:$SITE_GROUP:rwx,d:m::rwx" {} + 2>/dev/null || true
    fi
done

echo "storage/bootstrap-cache permissions fixed for $SITE_USER"
