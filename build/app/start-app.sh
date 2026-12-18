#!/bin/sh
set -eu
cd /var/www/flarum
test -s config.php || { echo 'Install or restore config before startup' >&2; exit 1; }
for dir in cache formatter less locale logs sessions tmp views; do
    mkdir -p "/data/flarum/storage/$dir"
done
mkdir -p /data/flarum/assets/avatars
case ${1:-app} in
    app) exec php-fpm ;;
    # Run once after migrations, before opening the site to traffic.
    publish-assets)
        php flarum cache:clear
        php flarum assets:publish
        test -s public/assets/xslt-polyfill/xslt-polyfill.min.js
        # Flysystem may create 0700 directories. Only expose generated bundles.
        for dir in public/assets/js public/assets/xslt-polyfill; do
            test -d "$dir" || continue
            find "$dir" -type d -exec chmod 755 {} +
        done ;;
    queue) exec php flarum queue:work --verbose --tries=3 --timeout=90 ;;
    scheduler)
        while true; do
            php flarum schedule:run --verbose --no-interaction
            sleep 60
        done ;;
    *) exit 1 ;;
esac
