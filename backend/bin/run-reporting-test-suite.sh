#!/usr/bin/env bash
set -euo pipefail

php artisan migrate --force --no-interaction
php artisan migrate \
    --database=reporting_admin \
    --path=database/migrations/reporting \
    --force \
    --no-interaction
php artisan test
