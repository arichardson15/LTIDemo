#!/bin/sh
set -eu

: "${GRADING_TEST_MYSQL_PASSWORD:?Set a disposable GRADING_TEST_MYSQL_PASSWORD}"
: "${GRADING_TEST_MYSQL_ROOT_PASSWORD:?Set a disposable GRADING_TEST_MYSQL_ROOT_PASSWORD}"
: "${GRADING_TEST_SERVICE_BEARER_TOKEN:?Set a disposable GRADING_TEST_SERVICE_BEARER_TOKEN}"

project=ltidemo-lti009-tests
compose() {
    docker compose --project-name "$project" --file compose.grading-tests.yaml "$@"
}

cleanup() {
    compose down --volumes --remove-orphans
}
trap cleanup EXIT INT TERM

compose up -d --build --wait mysql grading-service
compose run --rm php php artisan migrate --force --no-interaction
submission_id=$(compose run --rm -e GRADING_PROVIDER=http php php bin/prepare-grading-outage.php)

compose stop grading-service
if compose run --rm -e GRADING_PROVIDER=http php php artisan queue:work database \
    --queue=grading --once --timeout=45 --tries=15 --no-interaction; then
    printf 'Worker returned normally while the unavailable-service delivery was released for retry.\n'
else
    printf 'Worker reported the expected external-service failure.\n'
fi
compose run --rm -e GRADING_PROVIDER=http php php bin/assert-grading-outage-pending.php "$submission_id"
compose run --rm -e GRADING_PROVIDER=http -e GRADING_RECOVERY_AFTER_SECONDS=1 php \
    php artisan grading:recover --limit=100

compose up -d --wait grading-service
sleep 12
compose run --rm -e GRADING_PROVIDER=http php php artisan queue:work database \
    --queue=grading --once --timeout=45 --tries=15 --no-interaction
compose run --rm php php bin/assert-grading-outage-recovered.php "$submission_id"
