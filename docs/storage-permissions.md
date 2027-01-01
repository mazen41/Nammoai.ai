# Storage permissions — preventing Blade ownership 500s

PHP-FPM runs as `nammoai-magicai`. If root runs artisan/render tests,
compiled views in `storage/framework/views` end up root-owned and the
web server cannot rewrite them → site-wide
`file_put_contents(...): Permission denied` 500s.

Prevention in place:

1. **Always run artisan as the site user**
   `scripts/artisan-as-site.sh <command>` (wraps `sudo -u nammoai-magicai`).
   `deploy.sh` already does this for every artisan/composer step.
2. **Setgid + default ACLs** on `storage/` and `bootstrap/cache`:
   new files inherit the site group and are group-writable regardless
   of creator/umask. Applied by `scripts/fix-storage-permissions.sh`
   (needs the `acl` package for `setfacl`; setgid alone still helps).
3. `deploy.sh` runs the fix script before and after cache rebuilds.

If 500s recur anyway: `bash scripts/fix-storage-permissions.sh` as root,
then check `find storage bootstrap/cache ! -user nammoai-magicai`.
