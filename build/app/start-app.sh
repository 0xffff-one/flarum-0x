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
    queue) exec php flarum queue:work --verbose --tries=3 --timeout=90 ;;
    scheduler)
        while true; do
            php flarum schedule:run --verbose --no-interaction
            sleep 60
        done ;;
    *) exit 1 ;;
esac
