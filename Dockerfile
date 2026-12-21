FROM nginx:1.30.1-alpine3.23 AS nginx-keys
FROM php:8.5-fpm-alpine AS platform
COPY --from=nginx-keys /etc/apk/keys/nginx_signing.rsa.pub /etc/apk/keys/
RUN apk add --no-cache curl freetype gmp libpng libjpeg-turbo libwebp libzip redis supervisor \
    && apk add --no-cache -X "https://nginx.org/packages/alpine/v$(cut -d. -f1,2 /etc/alpine-release)/main" nginx=1.30.9-r1 \
    && apk add --no-cache --virtual .build-deps $PHPIZE_DEPS freetype-dev gmp-dev libjpeg-turbo-dev libwebp-dev libpng-dev libzip-dev \
    && docker-php-ext-configure gd --with-freetype --with-jpeg --with-webp \
    && docker-php-ext-install -j4 gd gmp pdo_mysql exif zip pcntl \
    && pecl install apcu-5.1.28 && docker-php-ext-enable apcu \
    && apk del .build-deps
COPY build/app/*.ini /usr/local/etc/php/conf.d/
WORKDIR /var/www/flarum

FROM platform AS dependencies
ENV COMPOSER_ALLOW_SUPERUSER=1
RUN curl -fsSL https://getcomposer.org/download/2.11.4/composer.phar -o /usr/local/bin/composer \
    && echo '564e8ef1c09f08d3e3244b652e61379ee5153a8ea014debce0490ac9f81ec8de  /usr/local/bin/composer' | sha256sum -c - \
    && chmod +x /usr/local/bin/composer && apk add --no-cache patch
COPY composer.json composer.lock ./
COPY packages/ packages/
RUN --mount=type=cache,target=/root/.cache/composer \
    composer validate --no-check-publish && composer install --no-dev --prefer-dist --no-interaction --no-plugins --no-scripts --no-progress \
    && composer check-platform-reqs --no-dev
COPY patches/ patches/
RUN sh patches/apply.sh && composer audit --locked --no-dev

FROM platform
ENV START_QUEUE=false START_SCHEDULER=false
COPY --from=dependencies /var/www/flarum/vendor vendor/
COPY composer.json composer.lock flarum build/app/site.php ./
COPY build/app/render-config.php build/app/render-config.php
COPY extend.php ./
COPY src/ src/
COPY migrations/ migrations/
COPY resources/ resources/
COPY public/index.php public/
COPY public/jump/ public/jump/
COPY build/app/zzz-forum.conf /usr/local/etc/php-fpm.d/
COPY build/nginx/nginx.conf /etc/nginx/
COPY build/nginx/snippets /etc/nginx/snippets
COPY build/nginx/sites /etc/nginx/sites
COPY build/supervisor/supervisor.conf /etc/supervisor.conf
COPY build/redis/redis.conf /etc/redis/redis.conf
COPY build/app/start-app.sh build/nginx/start-nginx.sh build/redis/start-redis.sh /
RUN mkdir -p /data/redis && chown redis:redis /data/redis \
    && mkdir -p /data/log/nginx /data/flarum/assets/avatars /data/flarum/storage/sitemaps /run/flarum \
    && chown nginx:nginx /data/log/nginx \
    && chown -R www-data:www-data /data/flarum/assets /data/flarum/storage /run/flarum \
    && chmod 0750 /run/flarum \
    && ln -s /data/flarum/config.php config.php \
    && ln -s /data/flarum/assets public/assets \
    && ln -s /data/flarum/storage/sitemaps public/sitemaps
VOLUME ["/data"]
ENTRYPOINT []
CMD ["supervisord", "-c", "/etc/supervisor.conf"]
