#!/bin/sh
set -eu

project=ltidemo-grading-tests
compose="docker compose --project-name $project --file compose.grading-tests.yaml"

restart_database() {
    $compose up -d --wait mysql >/dev/null
}
trap restart_database EXIT INT TERM

$compose up -d --wait mysql
submission_id=$($compose run --rm --no-deps php php bin/prepare-grading-outage.php)
case "$submission_id" in
    ''|*[!0-9]*)
        printf 'The isolated database did not return a valid submission ID.\n' >&2
        exit 1
        ;;
esac

$compose stop mysql
if ! $compose run --rm --no-deps php php artisan queue:work database --queue=grading --once --timeout=45 --tries=15 --no-interaction; then
    printf 'Worker could not process jobs while MySQL was unavailable; restoring MySQL.\n'
fi

$compose up -d --wait mysql
$compose run --rm --no-deps php php artisan queue:work database --queue=grading --once --timeout=45 --tries=15 --no-interaction
$compose run --rm --no-deps php php bin/assert-grading-outage-recovered.php "$submission_id"
trap - EXIT INT TERM
