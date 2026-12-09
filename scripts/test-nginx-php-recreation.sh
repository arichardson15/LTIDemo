#!/bin/sh
set -eu

project=ltidemo-nginx-dns-test
port="${LTIDEMO_TEST_HTTP_PORT:-18080}"
compose="docker compose --project-name $project --file compose.grading-tests.yaml"

cleanup() {
    $compose down --remove-orphans
}
trap cleanup EXIT INT TERM

$compose up -d --build mysql php nginx
nginx_before=$($compose ps --quiet nginx)
php_before=$($compose ps --quiet php)

curl --fail --silent --show-error --retry 30 --retry-connrefused --retry-delay 1 \
    "http://127.0.0.1:$port/api/health" >/dev/null

$compose up -d --force-recreate php
nginx_after=$($compose ps --quiet nginx)
php_after=$($compose ps --quiet php)

test "$nginx_before" = "$nginx_after"
test "$php_before" != "$php_after"

sleep 6
curl --fail --silent --show-error --retry 30 --retry-connrefused --retry-delay 1 \
    "http://127.0.0.1:$port/api/health" >/dev/null

printf 'Nginx container %s served PHP %s after PHP recreation without an Nginx restart.\n' \
    "$nginx_after" "$php_after"
