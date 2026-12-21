#!/bin/sh
set -eu
cd /var/www/flarum
test -s config.php || { echo 'Install or restore config before startup' >&2; exit 1; }
(umask 077; mkdir -p /data/flarum/storage/locale)
for dir in cache formatter less logs sessions tmp views; do
    mkdir -p "/data/flarum/storage/$dir"
done
mkdir -p /data/flarum/assets/avatars /data/flarum/sitemaps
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
        php flarum assets:publish
        test -s public/assets/extensions/the-turk-mathren/katex/katex.min.js
        test -s public/assets/extensions/the-turk-mathren/katex/katex.min.css
        mkdir -p public/assets/hljs-loader
        cp resources/assets/hljs-loader/loader.min.js public/assets/hljs-loader/loader.min.js
        test -s public/assets/hljs-loader/loader.min.js
        test -s public/assets/xslt-polyfill/xslt-polyfill.min.js
        test -s public/assets/xslt-polyfill/dist/xslt-wasm.js
        php src/Asset/recompile.php ;;
    recompile-assets) umask 022; exec php src/Asset/recompile.php ;;
    queue) exec php flarum queue:work --verbose --tries=3 --timeout=90 ;;
    scheduler)
        while true; do
            php flarum schedule:run --verbose --no-interaction
            sleep 60
        done ;;
    *) exit 1 ;;
esac
