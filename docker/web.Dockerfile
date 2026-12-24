# Tests and development tools.
FROM php:8.5-cli-alpine AS base
RUN apk add --no-cache libpq icu-libs icu-data-full \
 && apk add --no-cache --virtual .build postgresql-dev icu-dev $PHPIZE_DEPS \
 && docker-php-ext-install -j"$(nproc)" pdo_pgsql intl pcntl \
 && apk del .build
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
WORKDIR /src/web

# The service itself.
FROM dunglas/frankenphp:1-php8.5-alpine AS web
# The binary may bind low ports by default: not needed here, and refused without capabilities.
RUN apk add --no-cache icu-data-full && install-php-extensions pdo_pgsql intl opcache && setcap -r /usr/local/bin/frankenphp
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
WORKDIR /app/web
COPY web/composer.json web/composer.lock ./
RUN COMPOSER_ALLOW_SUPERUSER=1 composer install --no-dev --no-scripts --no-autoloader --no-interaction --no-progress --prefer-dist
COPY web ./
COPY database /app/database
COPY scripts /app/scripts
COPY docker/Caddyfile /etc/caddy/Caddyfile
RUN COMPOSER_ALLOW_SUPERUSER=1 composer dump-autoload --no-dev --optimize --no-interaction \
 && rm -rf tests && mkdir -p storage/framework/views storage/framework/cache storage/framework/sessions storage/logs bootstrap/cache \
 && chown -R 65534:65534 storage bootstrap/cache && mkdir -p /data/caddy /config/caddy && chown -R 65534:65534 /data /config
USER 65534:65534
EXPOSE 8000
HEALTHCHECK --interval=15s --timeout=5s --start-period=20s CMD wget -q -O /dev/null http://127.0.0.1:8000/up || exit 1
CMD ["sh", "-c", "php artisan config:cache -q && php artisan view:cache -q && exec frankenphp run --config /etc/caddy/Caddyfile"]
