#!/bin/sh
set -eu
cd /var/www/flarum
if [ "${FLARUM_CONFIG_MODE:-file}" = "env" ]; then
    php /var/www/flarum/build/app/render-config.php /run/flarum/config.php
    test -s /run/flarum/config.php || { echo 'Compiled runtime config missing' >&2; exit 1; }
else
    test -s config.php || { echo 'Install or restore config before startup' >&2; exit 1; }
fi
(umask 077; mkdir -p /data/flarum/storage/locale)
for dir in cache formatter less logs sessions sitemaps tmp views; do
    mkdir -p "/data/flarum/storage/$dir"
done
mkdir -p /data/flarum/assets/avatars
case ${1:-app} in
    site-migrate) shift; exec php flarum migrate "$@" ;;
    app|queue|scheduler|site-check) php src/Core/check.php ;;
esac
case ${1:-app} in
    site-check) exit 0 ;;
    app) exec php-fpm ;;
    # Run once after migrations, before opening the site to traffic.
    publish-assets)
        umask 022
        if php -r '
            $cfgPath = (getenv("FLARUM_CONFIG_MODE") === "env" && is_file("/run/flarum/config.php"))
                ? "/run/flarum/config.php"
                : "/var/www/flarum/config.php";
            $cfg = is_file($cfgPath) ? (require $cfgPath) : [];
            exit((($cfg["disk_driver"]["flarum-assets"] ?? null) === "disk_s3" && !empty($cfg["disk_s3_config"])) ? 0 : 1);
        '; then
            php src/Asset/sync-assets-s3.php
        else
            php flarum assets:publish
            php src/Asset/publish-site-assets.php
            test -s vendor/flarum/core/js/dist/xslt-polyfill/xslt-polyfill.min.js
            php src/Asset/recompile.php
        fi ;;
    recompile-assets) umask 022; exec php src/Asset/recompile.php ;;
    queue) exec php flarum queue:work --verbose --tries=3 --timeout=90 --memory=128 --max-time=3600 ;;
    scheduler)
        while true; do
            php flarum schedule:run --verbose --no-interaction
            sleep 60
        done ;;
    *) exit 1 ;;
esac
