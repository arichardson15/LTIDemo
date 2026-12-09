#!/bin/sh
set -eu

mkdir -p \
    /var/www/html/storage/framework/cache \
    /var/www/html/storage/framework/sessions \
    /var/www/html/storage/framework/views \
    /var/www/html/storage/logs \
    /var/www/html/bootstrap/cache

php artisan package:discover --ansi

if [ "${APP_RUNTIME_CONFIG_CACHE:-true}" = "true" ]; then
    php artisan config:cache --no-ansi --no-interaction
fi

exec "$@"
