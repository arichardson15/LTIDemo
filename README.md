# LTIDemo

LTIDemo is a language proficiency assessment platform. The development stack runs Laravel behind Nginx with MySQL and an Angular frontend.

## Development setup

Requirements: Docker with the Compose plugin, and Node.js 22/npm 10 for local frontend tests. The Angular container also uses Node.js 22.

1. Copy `.env.example` to `.env` and set non-empty local values for `MYSQL_PASSWORD` and `MYSQL_ROOT_PASSWORD`.
2. Copy `backend/.env.example` to `backend/.env`. Configure `DB_CONNECTION=mysql`, `DB_HOST=mysql`, `DB_PORT=3306`, `DB_DATABASE=ltidemo`, `DB_USERNAME=ltidemo`, and set `DB_PASSWORD` to the same value as `MYSQL_PASSWORD`. After the services start, generate an application key as your host user with `docker compose exec --user "$(id -u):$(id -g)" php php artisan key:generate`.
3. Export your host IDs so files written by the Angular container remain owned by your host user:

   ```sh
   export HOST_UID="$(id -u)"
   export HOST_GID="$(id -g)"
   docker compose up --build
   ```

The app is available at [http://localhost:4200](http://localhost:4200), Laravel at [http://localhost:8000](http://localhost:8000), and the backend health endpoint at [http://localhost:8000/api/health](http://localhost:8000/api/health). The Angular development server proxies relative `/api` requests through the internal `nginx` Compose service.

After startup, apply the additive schema migrations and seed the local demonstration data:

```sh
docker compose exec --user "$(id -u):$(id -g)" php php artisan migrate --no-interaction
docker compose exec --user "$(id -u):$(id -g)" php php artisan db:seed --class=AssessmentDemoSeeder --no-interaction
```

The Angular source is bind-mounted for live reload. Its `node_modules` directory uses a separate named volume; the service runs `npm ci` on startup so changes to `package-lock.json` are reflected in the persistent volume. To stop the services, run `docker compose down`.

## Tests

CI/CD, integration-test selection, coverage policy, security scanning, and optional local SonarQube instructions are documented in [docs/ci-cd.md](docs/ci-cd.md). The measured LTI-016 validation baseline is in [docs/ci-validation.md](docs/ci-validation.md).

```sh
# Frontend
cd frontend
npm ci
npm test -- --watch=false
npm run build
cd ..

# Backend (from the repository root)
docker compose exec -T --user "$(id -u):$(id -g)" php php artisan test
```

## Laravel filesystem permissions

Laravel must be able to write to `backend/storage` and `backend/bootstrap/cache`. The PHP-FPM process runs as UID/GID `33` (`www-data`). The current development directories use the host user as owner, group `33`, group-write permissions, and the set-group-ID bit so newly created files inherit the writable group. On a fresh checkout, reproduce that setup on Linux with:

```sh
mkdir -p backend/storage backend/bootstrap/cache
sudo chgrp -R 33 backend/storage backend/bootstrap/cache
sudo chmod -R u+rwX,g+rwX backend/storage backend/bootstrap/cache
sudo find backend/storage backend/bootstrap/cache -type d -exec chmod g+s {} +
```

Run Artisan commands as your host UID/GID to avoid root-owned files in the bind mount:

```sh
docker compose exec --user "$(id -u):$(id -g)" php php artisan <command>
```

Local `.env` files and common private-key file formats are ignored by Git. Keep credentials in local environment files; only `.env.example` templates should be shared.

## Assessment database foundation

The backend schema models `users`, `assessments`, versioned `assessment_versions`, `questions`, `question_options`, `submissions`, `answers`, append-only `question_grading_outcomes`, and append-only-by-convention `results`. Users have one role (`administrator`, `evaluator`, or `student`). Assessment versions store a BCP 47 `language_code` such as `en`, `es`, or `fr`; result rows record a CEFR label, rubric version, algorithm version, and captured rubric definition. CEFR labels below are illustrative only and are not a validated language proficiency measurement.

Versions preserve historical content by giving each assessment edit a new version; submissions and their answers refer to the exact version attempted. The database enforces cross-version answer and option relationships, unique attempt/revision numbers, one answer per question per submission, valid enum-like values, answer field shape/type consistency, and score ranges. Answers store the question type and composite-reference the matching version, question, and type so a selected option cannot be used for a free-text question. MySQL 8.4 CHECK constraints are conditional in the migrations because SQLite schema migration behavior differs; MySQL 8.4 is authoritative for CHECK verification. `language_code` length is limited in the database, and assessment management requests validate BCP 47 syntax.

Published-version immutability is **not enforced by the database**; the administrator assessment service rejects edits/deletions and creates a new draft for revisions. Result history is represented by unique revisions, but append-only behavior remains a future grading-service responsibility. Student Resources explicitly select student-safe fields; question grading guides and option correctness flags are hidden from Eloquent serialization as defense in depth, not a substitute for API response shaping.

The assessment management service allocates `version_number` under a pessimistic lock on the parent assessment and relies on the unique key as a final collision guard. Student attempt allocation is serialized by the assessment lock and protected by a unique attempt number and active-attempt key. Submission lifecycle transitions are implemented in the student assessment service; result revision allocation and grading lifecycle remain future service responsibilities.

## Administrator assessment management

The authenticated administrator API manages assessment drafts and immutable published versions. All paths are under `/api/admin/assessments` and require a Sanctum-authenticated administrator; guests receive `401`, and other roles receive `403`. Responses use Laravel JSON Resources. Single resources are wrapped in `data`; list endpoints return the normal Laravel `data`, `links`, and `meta` pagination structure.

| Method and path | Purpose |
| --- | --- |
| `GET /api/admin/assessments?search=&status=&page=&per_page=` | Search by slug or version title, filter by `draft`, `published`, or `archived`, and paginate (`per_page` 1–100). |
| `POST /api/admin/assessments` | Create an assessment and its initial draft version. |
| `GET /api/admin/assessments/{assessment}` | Retrieve assessment metadata and its active/latest version summaries. |
| `GET /api/admin/assessments/{assessment}/versions?page=&per_page=` | Paginate version history. |
| `GET /api/admin/assessments/{assessment}/versions/{version}` | Retrieve an in-scope version and its question/option content. |
| `POST /api/admin/assessments/{assessment}/versions` | Create a revision draft by deep-copying the latest published content. |
| `PUT /api/admin/assessments/{assessment}/versions/{version}` | Replace draft content; requires `lock_version`. |
| `POST /api/admin/assessments/{assessment}/versions/{version}/publish` | Validate and publish a draft; requires `lock_version`. |
| `POST /api/admin/assessments/{assessment}/versions/{version}/discard` | Discard an unpublished draft without reusing its version number; requires `lock_version`. |
| `POST /api/admin/assessments/{assessment}/archive` | Archive an assessment; this is terminal. |

Create and update content use `title`, nullable `description` and `instructions`, BCP 47 `language_code`, and `questions`. Each question has a `type` (`multiple_choice` or `free_text`), `prompt`, nullable `grading_guide`, positive `points`, `position`, `is_required`, and `options`. Options have `option_text`, `position`, and `is_correct`. Drafts may be incomplete, but publish requires at least one question, a positive total score, and for each multiple-choice question at least two nonempty options with exactly one correct option. Free-text questions cannot have options. Publication and update responses contain `lock_version`; send the version just read when updating or publishing, e.g. `{ "lock_version": 2 }` for lifecycle operations. Protected fields such as IDs, ownership, status, version number, and timestamps are rejected from client payloads.

Validation errors return `422`, stale versions and invalid lifecycle transitions return `409`, missing or cross-assessment resources return `404`, unauthenticated requests return `401`, and unauthorized roles return `403`. A stale-version `409` has `code: "stale_version"`; the Angular editor retains its unsaved values and requires an explicit confirmation before reloading server content. Discarding an initial draft archives its unpublished assessment; discarding a revision leaves its existing published version available. Archived assessments cannot be revised or republished. Published versions and any submissions remain in history.

Lifecycle operations use short database transactions and acquire locks in assessment-then-version order. Pessimistic row locks serialize lifecycle transitions and version allocation; the assessment's unique `(assessment_id, version_number)` key remains the final collision guard. Optimistic concurrency is separate: clients submit `lock_version`, the service compares it under the transaction, then increments it after a successful draft mutation. Pessimistic locks coordinate simultaneous writers; `lock_version` detects a client editing stale data between requests. Published content immutability is enforced by these application service paths, not a database trigger; all future mutation paths must continue to go through the service. Version allocation uses the greatest retained version number, including discarded drafts, so deleting/discarding a draft never permits number reuse. Contention/deadlocks are retried a bounded number of times.

The administrator Resources intentionally expose correctness flags and grading guides for this workflow. Do not reuse these resources for student-facing endpoints; define a separate response contract that omits answers and grading guidance.

The feature suite defaults to in-memory SQLite. It is suitable for relationships and standard foreign/unique-key behavior, but SQLite test results do not verify MySQL-only CHECK constraints. Verify those tests against a disposable MySQL 8.4 instance on an isolated Docker network, with no bind mount or named volume connected to the development MySQL service. Run the tests with `DB_CONNECTION=mysql`, `DB_HOST` set to the disposable service, and disposable test credentials. Never use `migrate:fresh`, `db:wipe`, rollbacks, or seed commands against the development database without explicit approval.

## Student assessment and submission workflow

Student routes require a Sanctum-authenticated user with the `student` role. Student Resources use explicit allowlists and never include correct-answer flags, grading guidance, or internal grading fields. Assessment discovery includes only published assessments; existing in-progress submissions remain resumable after archiving.

| Method and path | Purpose |
| --- | --- |
| `GET /api/student/assessments?search=&language_code=&page=&per_page=` | Paginated published assessment discovery. Search covers slug, title, and description. |
| `GET /api/student/assessments/{assessment}` | Retrieve published assessment metadata and instructions. |
| `POST /api/student/assessments/{assessment}/submissions` | Start or resume using `{ "request_uuid": "<uuid>" }`; response includes `data`, `resumed`, and `replayed`. |
| `GET /api/student/submissions?page=&assessment_id=` | Paginated history for the authenticated student only. |
| `GET /api/student/submissions/{submission}` | Retrieve the student's pinned version, safe question content, saved answers, and per-question revisions. |
| `PUT /api/student/submissions/{submission}/answers/{question}` | Save or clear one answer using `{ "revision": 0, "mutation_uuid": "<uuid>", "selected_option_id": null, "response_text": "..." }`. Both answer fields are required; set the unused field to `null`. |
| `POST /api/student/submissions/{submission}/submit` | Atomically finalize; required questions must be answered. Repeated calls preserve the original `submitted_at`. |
| `POST /api/student/submissions/{submission}/cancel` | Cancel an in-progress attempt; terminal attempts are read-only. |

Assessment and submission detail responses are wrapped in `data`. Discovery returns Laravel's paginated `data`, `links`, and `meta`; assessment summaries contain `id`, `slug`, `title`, `description`, `instructions`, `language_code`, `version_id`, `version_number`, and `questions_count`. A submission's `data` contains its ID, pinned assessment/version IDs and version content, attempt/status/timestamps, safe questions/options, saved answers, and answer revisions. It never contains correctness or grading metadata. History entries contain submission and assessment IDs/title, pinned version and attempt numbers, status, and timestamps. Answer saves return `data` with `question_id`, current `revision`, the two nullable answer fields, `mutation_uuid`, and `replayed`.

Validation errors return `422`, stale/reused/superseded answer mutations return `409` with `code` and `current` (`question_id`, `revision`, `selected_option_id`, `response_text`), cross-owner or missing records return `404`, unauthenticated requests return `401`, and non-student roles return `403`. Submission details are scoped to the authenticated student; a student's attempt can only save questions belonging to its pinned version and options belonging to that question.

An in-progress attempt is unique per student and assessment, while completed attempts remain in history and a subsequent explicit start can allocate another attempt. The caller's start UUID is recorded against the original submission: retrying it returns that submission even after it becomes terminal; a different UUID resumes an active attempt or starts a new one after a terminal attempt. This gives request-level retry idempotency without preventing later attempts.

Each answer mutation UUID is bound to the exact request payload hash and expected revision. Replaying a successful, still-current mutation returns its result; reusing the UUID with different content or retrying a superseded mutation returns `409` and the current answer. A stale revision also returns `409`; the server never re-applies an older payload. Clearing an answer deletes its answer row but retains the revision state, so stale requests cannot recreate it. The Angular client serializes saves per question, coalesces later edits, saves independent questions concurrently, debounces free-text, and retries only network, timeout, rate-limit, and server failures with bounded exponential delay. Conflicts show both local and saved values for an explicit choice; local responses are held in memory only.

## Asynchronous grading

With the default `GRADING_TRANSPORT=database`, submitting an attempt commits its `submitted` status, original `submitted_at`, captured grading policy, and a `grading` queue row in one transaction on the same Laravel database connection. This mode requires the `database` queue driver with `after_commit=false`; an incompatible queue, connection, timeout, lease, or `retry_after` configuration is rejected before queueing. A queue insert error rolls back submission finalization. Optional SQS mode instead commits submission state and a stable-ID grading dispatch event to a separate transactional outbox in the same MySQL transaction; a publisher sends the event after commit. Repeated submission requests return the same submitted record and do not create another logical grading request. Laravel after-commit dispatch alone is not atomic.

`GradeSubmissionJob` reloads the pinned version and answers from the database, claims the submission using a UUID ownership token, and calculates outside database transactions. Database mode retains its queue-row ID and legacy payload behavior. SQS mode carries only stable submission, dispatch, cycle, schema, and transport-generation identifiers—never student answers. A short finalization transaction re-locks the submission and verifies the current claim token and dispatch identity before appending outcomes/results and transitioning state. All-MC assessments transition `submitted -> grading -> graded`; any assessment containing free text transitions `submitted -> grading -> awaiting_review`. Free-text outcomes have a pending-review state, a `NULL` score, and the question's maximum points; unanswered optional MC questions receive zero. The final result's maximum includes every question. Question outcomes and result revisions have unique revision keys and pinned-version foreign keys. A future evaluator must append outcomes/results, not rewrite historical rows.

The only grading lock is the individual submission row during claim, recovery, and finalization; rubric/question loading and arithmetic happen outside the lock. Separate submissions can be graded concurrently, while retries for the same submission serialize on its row. The database queue itself remains a shared polling/storage resource and may become a throughput bottleneck; moving transport to SQS requires an outbox publisher but does not require changing the grading service or job's ID-only payload.

The default `demo-cefr-v1` threshold policy is A1 >= 0%, A2 >= 25%, B1 >= 45%, B2 >= 65%, C1 >= 80%, and C2 >= 90%. Boundaries are inclusive and compared against the exact score/max ratio before display rounding; point totals are decimal-safe to two places. These labels are illustrative demonstration labels, not validated language proficiency measurements. Submission records capture algorithm/rubric versions and the complete rubric definition when grading work is first scheduled; retries retain that snapshot. Keep old algorithm implementations available until work using those versions is drained.

Database mode uses a 45-second worker timeout, 60-second claim lease, and 90-second `retry_after` (`worker timeout < lease < retry_after`). Recovery checks the database queue row ID under the submission lock and does not enqueue a duplicate while it is pending, delayed, or reserved. In SQS mode, the worker timeout is 45 seconds, claim lease 60 seconds, SQS visibility timeout 90 seconds, long polling 20 seconds, SDK read timeout 25 seconds, connect timeout 2 seconds, and SDK retries zero. The ordering is `worker timeout < claim lease < SQS visibility`; visibility expiration redelivers work after worker termination. Laravel's SQS receive path relies on the queue's configured long-poll attribute. Recovery uses the exact MySQL dispatch-outbox state and never interprets approximate SQS queue depth as proof that an individual message exists or is absent. A published outbox event remains unresolved until grading commits, so the bounded recovery process does not republish messages already queued or in-flight.

Logical grading attempts remain capped at five per cycle. In database mode, Laravel worker delivery exhaustion remains bounded at 15 attempts. In SQS mode, both the job and worker use `tries=0`, which disables Laravel's max-attempt auto-failure/deletion path; SQS redrive owns transport delivery exhaustion at its configured receive threshold of 15. Explicit permanent grading failures still create Laravel `failed_jobs` evidence and delete the message; these records are distinct from transport-exhaustion messages in the SQS DLQ. Circuit-breaker deferrals, duplicate deliveries, stale cycles, and stale transport generations do not consume logical attempts, though SQS receive counts continue to advance and may eventually require DLQ redrive. Outbox publication has its own bounded eight-send retry policy, capped exponential backoff/jitter, and three operator retries; AWS network calls occur outside MySQL transactions. SQS delivery and outbox publication are at-least-once, so stable event IDs, claim-token fencing, cycle/transport-generation checks, and unique result revisions prevent duplicate logical results. Explicit `grading:retry <submission-id>` starts a new grading cycle using the originally captured policy; `queue:retry` does not reset application state. Failed queue records remain operational evidence and can be inspected with `php artisan queue:failed`.

The Compose `queue-worker` uses the same PHP image, backend mount, MySQL connection, and database queue as the application. The optional profile adds a distinct SQS worker and outbox publisher; neither mounts the Docker socket. Workers have process healthchecks, bounded graceful shutdown, and restart policies. The dedicated scheduler uses shared database cache locks. Nginx resolves the `php` service through Docker DNS at runtime, so PHP container replacement does not require restarting Nginx.

Start or stop services with `docker compose up -d --build` and `docker compose stop queue-worker scheduler`; inspect health and logs with `docker compose ps` and `docker compose logs -f queue-worker scheduler`; restart workers after code changes with `docker compose restart queue-worker`; scale workers with `docker compose up -d --scale queue-worker=3 queue-worker`. The scheduler runs recovery automatically each minute. Run one recovery pass with `docker compose exec -T php php artisan grading:recover --limit=100`. `php artisan grading:status` reports ready, reserved, delayed and failed queue counts, oldest ready-job age, submission statuses, expired claims, completion latencies, retries, failures, and recovery dispatches. Inspect failed Laravel deliveries with `php artisan queue:failed`; application-level failures with `SELECT id, grading_failure_code FROM submissions WHERE status = 'grading_failed'`; and expired claims with `SELECT id, grading_claimed_at FROM submissions WHERE status = 'grading' AND grading_claimed_at < UTC_TIMESTAMP() - INTERVAL 60 SECOND`. Grading telemetry is append-only and contains IDs, event types, attempt numbers, timings, outcomes, and sanitized failure codes only. Do not include student responses in operational logs.

### External .NET grading service

The independently deployable, stateless .NET 10 ASP.NET Core service is in `grading-service/`. Laravel remains authoritative for authentication, submission ownership and state, pinned assessment versions, rubric snapshots, result revisions, and claim-token fencing. The service has no database access and grades only the minimized multiple-choice payload sent by Laravel; free-text responses, prompts, and grading guides are not sent. Laravel's `GradingProvider` selects the local calculator (`GRADING_PROVIDER=local`) or the HTTP adapter (`GRADING_PROVIDER=http`); Docker Compose selects HTTP and does not silently fall back to local grading. Both providers use the same grading contract.

The versioned endpoint is `POST /api/v1/grades`. Send `Content-Type: application/json` (or `application/xml`) and `Accept: application/json` (or `application/xml`). The `gradingRequestId` is stable for the pinned submission/version/operation; `X-Correlation-ID` is a separate per-call tracing ID and is echoed in responses/errors. Points are decimal strings, avoiding binary floating-point serialization. For example:

```json
{
  "gradingRequestId": "submission-version-operation",
  "algorithmVersion": "multiple-choice-v1",
  "questions": [
    {
      "questionId": 2101,
      "type": "multiple_choice",
      "maxPoints": "1.25",
      "correctOptionId": 7,
      "selectedOptionId": 7
    },
    {
      "questionId": 2102,
      "type": "free_text",
      "maxPoints": "1.75",
      "correctOptionId": null,
      "selectedOptionId": null
    }
  ]
}
```

The result includes one outcome per question, `earnedPoints` (points automatically awarded only), `availablePoints` (including free-text points), and `requiresManualReview`. Free-text outcomes have `status: "pending_review"` and `score: null`; Laravel preserves `awaiting_review` and does not create a final `Result` until review is complete. Shared JSON/XML examples are in `grading-service/contracts/v1/`. Invalid input uses sanitized Problem Details responses; request and response size are capped at 128 KiB and question count at 100. `/health/live`, `/health/ready`, and `/openapi/v1.json` expose health and API documentation. The service uses a configurable bearer token (`GRADING_SERVICE_BEARER_TOKEN` in Laravel and `ServiceAuthentication__BearerToken` in .NET); production requires authentication and protected transport (TLS or an equivalent trusted private network). The Compose service is internal-only on port 8080, runs as non-root, and can be scaled without fixed container names.

The JSON response for the example request is:

```json
{
  "gradingRequestId": "submission-version-operation",
  "algorithmVersion": "multiple-choice-v1",
  "requiresManualReview": true,
  "earnedPoints": "1.25",
  "availablePoints": "3.00",
  "outcomes": [
    {
      "questionId": 2101,
      "questionType": "multiple_choice",
      "status": "automated",
      "score": "1.25",
      "maxScore": "1.25",
      "isCorrect": true
    },
    {
      "questionId": 2102,
      "questionType": "free_text",
      "status": "pending_review",
      "score": null,
      "maxScore": "1.75",
      "isCorrect": null
    }
  ]
}
```

For local Docker startup, put a strong random `GRADING_SERVICE_BEARER_TOKEN` in the root Compose environment (do not commit it), then run:

```sh
docker compose up -d --build
docker compose ps
docker compose logs -f grading-service queue-worker
docker compose exec -T php php artisan grading:status
```

The HTTP client uses a 2-second connect timeout and 8-second total request timeout with no nested HTTP retry loop; queue/application retries remain the single bounded retry mechanism. The 45-second worker timeout is below the 60-second claim lease, which is below the 90-second queue `retry_after`. The shared database-cache circuit breaker opens after the configured availability-failure threshold, allows one half-open probe after cooldown, fences stale probe responses by generation/token, and short-circuits deliveries without consuming logical grading attempts. Service/network failures, HTTP 408/429, and 5xx count toward the breaker; validation and other client errors do not. Open-circuit releases still count as queue deliveries, but the existing missing-job recovery and bounded recovery budget ensure that exhausted delivery rows do not strand submissions. `grading:status` includes breaker state and short-circuit counts. Recovery of a failed submission remains an explicit `grading:retry <id>` operation.

Run the .NET tests and actual HTTP/MySQL integration in the isolated test Compose project (never point these commands at the development database):

```sh
export GRADING_TEST_MYSQL_PASSWORD='disposable-test-password'
export GRADING_TEST_MYSQL_ROOT_PASSWORD='disposable-root-password'
export GRADING_TEST_SERVICE_BEARER_TOKEN='disposable-test-token'
docker compose --project-name ltidemo-grading-tests -f compose.grading-tests.yaml up -d --build --wait mysql grading-service
docker compose --project-name ltidemo-grading-tests -f compose.grading-tests.yaml run --rm php php artisan migrate --force
docker compose --project-name ltidemo-grading-tests -f compose.grading-tests.yaml run --rm -e GRADING_PROVIDER=http -e GRADING_REAL_SERVICE=1 php php artisan test --filter=ExternalGradingHttpIntegrationTest
docker run --rm -v "$PWD/grading-service:/src" -w /src mcr.microsoft.com/dotnet/sdk:10.0 dotnet test LTIDemo.Grading.sln
sh scripts/test-grading-service-recovery.sh
```

The recovery script creates synthetic state only in the project-scoped MySQL test volume, confirms a real worker cannot call a stopped service, then restores the service and verifies exactly one result and question outcome. Service logs are sanitized; neither Laravel nor .NET logs request/response bodies, authorization headers, student response data, or correct-answer payloads. Horizontally scale the API and workers independently with `docker compose up -d --scale grading-service=2 --scale queue-worker=3 grading-service queue-worker`; all service instances are stateless and the breaker state is shared through Laravel's database cache.

Separating the pure grading calculation allows independent deployment and scaling and makes the JSON/XML contract explicit, but adds network availability, authentication, deployment, and compatibility/versioning concerns. A modular monolith avoids the network hop and distributed failure modes and is preferable until independent scaling, ownership, or deployment cadence justifies this operational cost. Laravel retains policy and persistence so the service remains replaceable and cannot mutate application state.

### Queue reliability checks and failure simulation

The Nginx recreation check uses a separate Compose project and temporary MySQL storage; it does not touch the development database. Set `GRADING_TEST_MYSQL_PASSWORD` and `GRADING_TEST_MYSQL_ROOT_PASSWORD` to disposable values, then run:

```sh
sh scripts/test-nginx-php-recreation.sh
```

The script verifies the PHP container ID changes, the Nginx container ID does not, and `/api/health` remains reachable after the DNS cache expires. It removes only its isolated containers on exit; the project-scoped MySQL test volume remains until explicitly removed with `docker compose --project-name ltidemo-nginx-dns-test -f compose.grading-tests.yaml down --volumes --remove-orphans`.

Fault injection is disabled by default and the service rejects it outside `local` and `testing`. It has no HTTP endpoint. In the isolated test Compose project, run the real worker integration cases with:

```sh
docker compose --project-name ltidemo-grading-tests -f compose.grading-tests.yaml run --build --rm php php artisan migrate --force
docker compose --project-name ltidemo-grading-tests -f compose.grading-tests.yaml run --rm -e GRADING_WORKER_INTEGRATION=1 php php artisan test --filter=GradingWorkerIntegrationTest
```

The integration test injects worker termination after claim and after result commit/before queue acknowledgement; it then checks claim recovery, real queue redelivery, idempotent finalization, and concurrent recovery. Unit/feature tests cover duplicate delivery, transient/permanent failures, retry budgets, and production-environment rejection. Do not enable process-termination fault points in a development Compose worker: those points are guarded to the specifically named disposable MySQL grading database.

To exercise process termination after acquiring a half-open breaker probe, run the focused integration test after starting the isolated MySQL service:

```sh
docker compose --project-name ltidemo-grading-tests -f compose.grading-tests.yaml run --rm -e GRADING_CIRCUIT_PROBE_INTEGRATION=1 php php artisan test --filter=GradingCircuitBreakerWorkerIntegrationTest
```

To simulate a temporary MySQL outage safely, first migrate the isolated test database and then run:

```sh
docker compose --project-name ltidemo-grading-tests -f compose.grading-tests.yaml run --rm php php artisan migrate --force
sh scripts/test-grading-db-outage.sh
```

The script creates one synthetic queued assessment in the isolated MySQL service, stops only that service, confirms a worker cannot run while it is unavailable, restarts it, and confirms the persisted job completes exactly once. A trap restarts MySQL if the script exits early.

### Isolated MySQL test and worker benchmark

Use the isolated Compose project above for all MySQL checks. It has a separate `mysql:8.4` service with a project-scoped test volume, and never mounts the development MySQL volume. The volume is needed to preserve the test schema while simulating a database stop/start. To completely remove only the disposable grading-test stack and its data after testing, run `docker compose --project-name ltidemo-grading-tests -f compose.grading-tests.yaml down --volumes --remove-orphans`. To run the complete backend suite against it:

```sh
docker compose --project-name ltidemo-grading-tests -f compose.grading-tests.yaml run --rm -e GRADING_WORKER_INTEGRATION=1 php php artisan test
```

The guarded benchmark creates two equivalent cohorts of 30 synthetic, multiple-choice submissions, runs one worker and then three independent workers, verifies all results and an empty backlog, and prints elapsed time, throughput, processing/end-to-end latency percentiles, and remaining backlog:

```sh
docker compose --project-name ltidemo-grading-tests -f compose.grading-tests.yaml run --rm -e GRADING_BENCHMARK=1 php php artisan test --filter=GradingWorkerBenchmarkTest
```

It refuses to run unless `APP_ENV=testing`, MySQL is selected, and the database is exactly `ltidemo_grading_test`; it cleans only IDs created by each benchmark cohort. Results depend on local CPU, Docker resource limits, MySQL configuration, and sample size. They are comparisons for this environment, not production throughput or capacity guarantees.

### Troubleshooting and retention recommendations

- **Jobs remain pending:** check `docker compose ps`, `docker compose logs queue-worker`, `php artisan grading:status`, MySQL health, queue name, and the worker's database configuration. Restart workers after deploying code changes.
- **A submission remains `grading`:** compare `grading_claimed_at` with the 60-second lease; inspect scheduler health/logs and run `grading:recover --limit=100`. Repeated recovery exhaustion is visible as `grading_failed` with the sanitized `grading_recovery_exhausted` code.
- **A submission is `grading_failed`:** inspect its safe failure code and the corresponding `failed_jobs` record; use `grading:retry <id>` only after resolving the cause. Laravel `queue:retry` alone does not reset application lifecycle state.
- **Scheduler appears idle:** check the `scheduler` container health/logs and that `CACHE_STORE=database` is shared by scheduler instances; `onOneServer` and `withoutOverlapping` depend on shared cache locks.
- **Nginx returns 502 after PHP recreation:** verify Nginx is using `docker/nginx/default.conf`, that both services share the Compose network, and allow the 5-second DNS cache to expire before investigating FPM readiness.

Proposed retention (not implemented): retain `failed_jobs` for at least 30 days or until incident review; retain grading failure and recovery event history for at least 90 days; retain UUID/idempotency records for longer than the maximum client retry and support window, with a documented upper bound before any eventual purge. Any future cleanup must be separately approved, batched, auditable, and preserve result/outcome history.

The student detail and history Resources expose status and, only after `graded`, an allowlisted score, maximum score, CEFR demonstration label, grade timestamp, and the rubric disclaimer. Correct answers, grading guides, outcomes, claim tokens, failure codes, and algorithm details are not student fields. The completion page polls only `submitted`/`grading` states without overlapping requests, stops on awaiting review or terminal states, and allows manual refresh. Transient errors use bounded retries/backoff; authentication/authorization failures do not retry.

Attempt starts acquire locks in assessment, published-version, then submission order to coordinate availability with administrator publication and terminal archiving. Answer mutations lock the owned submission followed by its per-question revision row. Submission finalization and cancellation lock only the submission and revalidate state, so students on separate attempts do not serialize on assessment or version rows. Database uniqueness and MySQL CHECK constraints backstop active-attempt keys and their consistency with status and ownership. Transactions cover each answer mutation, attempt allocation, finalization, and cancellation; deadlocks receive bounded transaction retries. The active-attempt unique key is released when submission becomes submitted or cancelled.

The additive student migrations add active-attempt integrity keys, per-question answer revision state, UUID/payload-hash mutation history, start-request idempotency records, and a published-assessment discovery index. MySQL 8.4 is authoritative for CHECK constraints and independent-connection concurrency behavior. SQLite feature tests do not establish those guarantees. Use only a disposable MySQL instance on a separate Docker network for MySQL-specific migration and multi-process checks; do not point test commands at the development database.

## Local authentication demo

The local/testing seeder creates `admin@example.com`, `evaluator@example.com`, and `test@example.com` with administrator, evaluator, and student roles. Their password is configured by `DEMO_ACCOUNT_PASSWORD` in `backend/.env`; the example value in `backend/.env.example` is local-only. The seeder exits outside `local` and `testing`, and there is no production fallback credential. Change the example password before using it outside a disposable local environment.

The Angular app uses relative `/api` and `/sanctum` requests through its development proxy. Sanctum’s stateful domain list includes the local Angular origins. Session cookies remain host-only, HttpOnly, SameSite=Lax, and non-Secure for local HTTP; set `SESSION_SECURE_COOKIE=true` when serving over HTTPS.

## SQL Server reporting foundation (LTI-010)

MySQL 8.4 remains the sole authoritative OLTP database for identity, authorization, assessment definitions and versions, submissions, grading results/revisions, queues, and recovery state. SQL Server 2022 Developer Edition is a separate, rebuildable analytical projection; it is not used to accept submissions or finalize grades. Reporting reads and the reporting consumer use distinct SQL Server read-only and writer logins. A separate administrator login is limited to provisioning and explicit reporting migrations. Application and consumer connections must never use `sa` or the provisioning login.

### Local startup, credentials, and migrations

Install Docker Compose and provide strong, unique local-only values through the shell or an untracked repository-root `.env` file (Compose interpolation does not read `backend/.env`). Laravel's own settings may also be placed in the untracked `backend/.env` file. Do not put credentials in source control. The SQL Server service is internal to the Compose network by default; `compose.reporting-admin.yaml` is an optional host-only administration port override. SQL Server is memory-limited to 2 GB by default and needs additional host memory for MySQL, PHP, Angular, and the .NET grading service to run together.

```sh
export MYSQL_PASSWORD='replace-with-local-mysql-password'
export MYSQL_ROOT_PASSWORD='replace-with-local-mysql-root-password'
export GRADING_SERVICE_BEARER_TOKEN='replace-with-local-grading-service-token'
export MSSQL_SA_PASSWORD='use-a-unique-local-secret'
export REPORTING_ADMIN_DB_USERNAME='reporting_admin'
export REPORTING_ADMIN_DB_PASSWORD='replace-with-unique-admin-secret-2026'
export REPORTING_WRITER_DB_USERNAME='reporting_writer'
export REPORTING_WRITER_DB_PASSWORD='replace-with-unique-writer-secret-2026'
export REPORTING_DB_USERNAME='reporting_reader'
export REPORTING_DB_PASSWORD='replace-with-unique-reader-secret-2026'
docker compose up -d sqlserver sqlserver-provisioner php
docker compose exec php php artisan migrate --force
docker compose exec php php artisan migrate --database=reporting_admin --path=database/migrations/reporting --force
docker compose up -d reporting-worker
```

The SQL Server named volume persists independently of the MySQL volume. Reporting login passwords accepted by the provisioning helper are 24–128 ASCII letters/digits/dot/underscore/hyphen characters; provide different values for each login. MySQL migrations create the per-assessment/per-submission sequence counters and transactional outbox; reporting migrations explicitly select `reporting_admin` and create the SQL Server assessment, assessment-version, submission, result-revision, latest-result, processed-event inbox, and schema metadata tables. Never run either migration command against a development database without first reviewing the selected connection and environment. The PHP 8.4 image installs Microsoft ODBC Driver 18 and pins the compatible `sqlsrv`/`pdo_sqlsrv` PECL extensions to 5.13.1. PHP SQL Server connections have bounded login/query timeouts. ODBC Driver 18 encrypts connections by default; the local Compose setup trusts its development certificate, which is not an acceptable production certificate policy.

For optional PhpStorm administration, start the `reporting-admin` Compose override and connect to `localhost:1433` using the provisioned read-only login and the reporting database. Do not expose SQL Server's port publicly or use administrative credentials in the IDE. Production must use supported SQL Server licensing, dedicated least-privilege accounts, managed credentials, TLS with certificate validation (or equivalent protected infrastructure), network access controls, and an explicit backup/retention policy. The Developer Edition container is for development/testing, not production.

### Ownership, projection, and event contract

The source transaction inserts each `reporting_outbox` record atomically with the authoritative change. An event has a stable UUID, optional idempotent backfill/reconciliation source key, event type, schema version, aggregate type and ID, aggregate-local sequence, UTC occurrence/creation timestamps, and a minimal snapshot payload. Assessment and assessment-version changes share the assessment aggregate sequence; submission lifecycle, grading state, and result revisions share the submission aggregate sequence. The source aggregate row is locked and its counter incremented inside the same MySQL transaction, so concurrent writers cannot issue the same sequence. Events carry enough assessment/version/submission state to resolve projection dependencies when a result arrives first. Payloads exclude student identifiers, response text, and correct answers.

The asynchronous consumer claims a bounded MySQL batch under a short transaction with an expiring lease and unique claim token, then commits SQL Server projection changes and the unique processed-event inbox record together. It acknowledges MySQL only after that commit and only while its claim token still matches. Thus retries, duplicate deliveries, stale workers, and a crash between SQL Server commit and MySQL acknowledgement are idempotent. Sequence fencing prevents an older event/backfill snapshot from replacing newer mutable projection state; immutable result revisions remain queryable and the latest-result pointer advances only to a higher revision. Unsupported schemas and permanent payload errors are quarantined as failed; dependency and transient failures receive bounded backoff and eventually fail rather than retry forever. Failed events can be explicitly retried within a finite manual retry budget. There are no synchronous dual writes or distributed transactions.

This is eventual consistency, not a read-after-write guarantee. A committed submission/result remains available from MySQL even if SQL Server, the network, or the reporting consumer is unavailable. SQL Server outages can delay or ultimately quarantine projection events; operators must monitor and recover the outbox before reporting is current. The consumer is a separate service and its failures do not consume grading-worker capacity.

### Reporting metric and freshness semantics

Counts describe **attempts**, not unique students. Started attempts are persisted submissions; submitted attempts have reached submitted or a later state; cancelled attempts are counted separately and excluded from submitted-attempt denominators. Completion rate is successfully graded attempts divided by submitted attempts; awaiting-review, failed-grading, and still-pending submissions are not completions. Awaiting-review attempts have no automatically final result until a result revision exists. A result revision's `score` is automatically awarded points, including any earned points while manual review remains pending; the current completion metric still requires a successfully graded submission. Current average normalized score and proficiency distribution use only each submission's latest effective result revision. Historical revisions are retained separately and are not double-counted in current metrics. Normalized percentages use decimal arithmetic and round half-up to four decimal places. Empty averages and zero-denominator rates are `null`; unavailable score/proficiency data is not imputed. Grading turnaround is elapsed time from submission to successful grading, measured from persisted UTC timestamps; missing endpoints are excluded.

Freshness reports the last inbox-committed processing time, pending/claimed count, failed count, oldest unprocessed event age, expired claims, synchronization lag (the age of the oldest pending, claimed, or failed source event), and initial-backfill completion. These are queue/projection-health indicators, not proof that no source changes are missing: last success alone cannot establish completeness, and status is sampled across two independent databases. `current` means there is no visible pending/claimed/failed work and all initial backfill checkpoints are complete; `delayed` means work/backfill remains within the warning threshold; `degraded` means failed/expired work or overdue backlog exists; `unavailable` means the reporting read store could not be reached. These indicators do not replace reconciliation.

### Operations, backfill, and reconciliation

The bounded commands below inspect and repair reporting data without deleting unexpected projections or resetting either database:

```sh
docker compose exec php php artisan reporting:status
docker compose exec php php artisan reporting:consume --once --batch=50
docker compose exec php php artisan reporting:retry <event-uuid>
docker compose exec php php artisan reporting:backfill --type=assessments --batch=100
docker compose exec php php artisan reporting:backfill --type=submissions --batch=100
docker compose exec php php artisan reporting:backfill --type=results --batch=100
docker compose exec php php artisan reporting:reconcile --type=assessments --after-id=0 --limit=100
docker compose exec php php artisan reporting:reconcile --type=submissions --after-id=0 --limit=100
```

Backfill checkpoints advance by source primary key and are resumable; stable source keys make repeated enqueueing idempotent. A snapshot has the source aggregate's locked sequence, so a concurrent live event with a higher sequence wins regardless of delivery order. Reconciliation is bounded/keyset-paginated, reports missing, inconsistent, and unexpected projection rows, and is read-only by default. Add `--repair --run-id=<uuid>` to enqueue repairs; repeated pages with that run ID are idempotent. Repairs use the same outbox rather than writing directly to SQL Server; unexpected projection rows are reported, never automatically deleted. Check `reporting:status` and inspect the failed-event reason before using the bounded manual retry command. Backfill is not a substitute for provisioning the schema and cannot restore historical result revisions that no longer exist in MySQL.

### OLTP versus reporting and operational tradeoffs

MySQL keeps short transactional writes and grading lifecycle constraints optimized for authoritative OLTP; SQL Server serves denormalized/versioned reporting reads and analytical aggregation. Their SQL dialects, transaction semantics, collations, decimal behavior, and index choices differ: use explicit reporting migrations and SQL Server indexes aligned with assessment/version/status/time filters rather than copying MySQL DDL or assuming MySQL syntax. Maintaining two engines adds memory/CPU/storage cost, credentials, driver and patch compatibility work, backups, monitoring, migration coordination, and an eventual-consistency/reconciliation burden. SQL Server availability is intentionally not on the critical submission/grading path, but missing consumer capacity increases reporting lag and may exhaust the bounded event retry budget. Plan SQL Server capacity and memory separately from MySQL and monitor both the consumer and outbox freshness indicators.

### Isolated cross-database integration tests

The reporting test Compose project uses isolated named MySQL 8.4 and SQL Server 2022 volumes, a provisioner with separate test-only admin/writer/reader logins, authenticated Redis, and the actual .NET grading service. It does not publish database ports or mount the development database. Set unique disposable values for `REPORTING_TEST_MYSQL_PASSWORD`, `REPORTING_TEST_MYSQL_ROOT_PASSWORD`, `REPORTING_TEST_MSSQL_SA_PASSWORD`, `REPORTING_TEST_ADMIN_PASSWORD`, `REPORTING_TEST_WRITER_PASSWORD`, `REPORTING_TEST_READER_PASSWORD`, `REPORTING_TEST_REDIS_PASSWORD`, and `REPORTING_TEST_GRADING_TOKEN`, then run:

```sh
docker compose --env-file "$REPORTING_TEST_ENV" --project-name lti011-reporting -f compose.reporting-tests.yaml up -d mysql sqlserver redis grading-service reporting-provisioner
docker compose --env-file "$REPORTING_TEST_ENV" --project-name lti011-reporting -f compose.reporting-tests.yaml run --rm test-runner
docker compose --env-file "$REPORTING_TEST_ENV" --project-name lti011-reporting -f compose.reporting-tests.yaml stop
```

The one-shot runner applies MySQL migrations only to `ltidemo_grading_test`, applies reporting migrations through the test-only administrator connection, then runs the Laravel suite and guarded cross-database tests. The named test volumes are intentionally retained by `stop`; do not add `down --volumes` unless explicitly discarding that isolated test data. `php artisan test` with SQLite is useful for fast application tests but does not establish MySQL locking, SQL Server DDL/permissions, or cross-database recovery guarantees. Run `vendor/bin/pint --test` in the same PHP image to verify formatting.

## Reporting dashboard, Redis cache, and performance (LTI-011)

The administrator reporting page is available at `/administrator/reports` after administrator authentication. It filters by assessment, version, and UTC date range; displays attempt/completion metrics, grading failures, pending manual review, normalized scores, proficiency counts, turnaround, paginated result revisions, and synchronization freshness. CEFR labels are illustrative, not validated proficiency measurements. Date-only summary ranges are inclusive and use submission `started_at`; revision history ranges use `graded_at`. Freshness (outbox/backfill) and cache freshness are separate indicators. An incomplete initial backfill is shown separately from outstanding event backlog, and no lag is reported when there is no unprocessed event to age.

Redis is a dedicated authenticated, internal-only cache service using the digest-pinned Redis 8.12.0 Alpine image. Its local default is 128 MiB with `allkeys-lru` eviction and persistence disabled; set `REDIS_MAXMEMORY` to fit the host and the desired cache footprint. Redis connection and read timeouts are bounded, Redis retries default to zero, and Redis credentials are not passed to grading workers or the reporting consumer. Generate `REDIS_PASSWORD` with `openssl rand -hex 32` (64 lowercase hexadecimal characters); it must be non-empty and contain no newline. Do not reuse the SQL Server SA or reporting database credentials. Redis listens only on the Compose network. Production deployments should protect Redis traffic with a private network and TLS where it crosses trust boundaries.

The root `.env` supplies Compose interpolation values: `REDIS_PASSWORD`, `REDIS_MAXMEMORY`, `REPORTING_CACHE_ENABLED`, `REPORTING_CACHE_TTL_SECONDS`, `REPORTING_CACHE_TTL_JITTER_SECONDS`, `REPORTING_CACHE_CONNECT_TIMEOUT_SECONDS`, `REPORTING_CACHE_READ_TIMEOUT_SECONDS`, `REPORTING_CACHE_LOCK_SECONDS`, `REPORTING_CACHE_WAIT_MILLISECONDS`, `REPORTING_CACHE_FALLBACK_LOCK_SECONDS`, `REPORTING_CACHE_NAMESPACE`, and `REPORTING_DATE_RANGE_LIMIT_DAYS`. Laravel's `backend/.env` separately supports `REPORTING_CACHE_REDIS_HOST`, `REPORTING_CACHE_REDIS_PORT`, `REPORTING_CACHE_REDIS_DB`, `REPORTING_CACHE_REDIS_USERNAME`, `REPORTING_CACHE_REDIS_PASSWORD`, and `REPORTING_CACHE_MAX_RETRIES`, plus the timeout, TTL, jitter, lock, namespace, date-range, and slow-query settings in `backend/.env.example`. `CACHE_STORE=database` remains the application default; queues, sessions, scheduler locks, and grading circuit-breaker state stay database-backed. Compose injects the Redis password only into the PHP API container.

After setting the root and backend environment files and building the PHP image, the local startup and migration sequence is:

```sh
docker compose up -d redis sqlserver php
docker compose --profile reporting-tools run --rm sqlserver-provisioner
docker compose exec php php artisan migrate --force --no-interaction
docker compose --profile reporting-tools run --rm reporting-migrator
docker compose up -d reporting-worker angular
```

The provisioner and reporting migrator are one-shot services. Do not start the reporting worker before both database schemas are ready. These are instructions only; validation in this task used isolated test Compose databases, not the development databases.

Reporting responses use cache-aside with normalized bounded filters, deterministic hashed keys, a schema namespace, TTL jitter, and bounded population locks. Global, assessment, and version generation counters are advanced atomically in the SQL Server transaction that commits the changed projection; duplicate/no-op projection events do not advance them. Unfiltered reads use global scope; assessment and version filters use their corresponding narrower scopes. Obsolete keys expire naturally; invalidation does not use `KEYS` or `FLUSHALL`. Cache population rechecks under an ownership-safe lease, waits a bounded time on contention, then permits only a single short controlled SQL Server fallback; Redis is never authoritative. Generation lookup and freshness reads remain uncached, so they are included in database query counts. A report already being populated can race a projection commit; that in-flight response is not strictly linearizable, but later reads observe the new generation and cannot reuse the old key. Cache TTL bounds stale orphaned entries, not outbox lag.

If Redis is unavailable, requests bypass caching and use SQL Server under its connection/query timeouts; the API, authentication, grading, and student submissions do not depend on Redis. If SQL Server is unavailable, the reporting route returns its sanitized `reporting_unavailable` response, even if an old Redis value exists: generation verification must succeed before a cached result can be served as current. Redis failure never causes a stale-cache fallback. The per-user reporting API rate limit and bounded filter/page/date-range validation protect the direct SQL Server fallback.

### Query findings and reproducible benchmark

The main query optimization removes three extra MySQL outbox round trips from each freshness sample by computing pending, failed, expired-claim, and oldest-unprocessed values in one conditional aggregate restricted to the indexed pending/claimed/failed status range. The existing additive MySQL indexes already support this status range, so no index was added. MySQL 8.4 `EXPLAIN ANALYZE` on the isolated empty-outbox fixture used `idx_reporting_outbox_ready` with an index range scan and completed the aggregate in about 0.012 ms; this is evidence for an empty queue, not a loaded-backlog estimate. The representative 20,000-submission SQL Server actual plan contained `Hash Match`, `Clustered Index Scan`, `Index Scan`, and `Merge Join`. The unfiltered analytics query scans are expected for an all-assessment aggregate at this dataset size. No SQL Server index or query rewrite was added without a representative production distribution and repeatable evidence that it would outweigh storage and write costs. The SQL Server plan is for the representative grouped report query, not every filtered dashboard query.

Run the workload only against the isolated reporting test Compose project; the script refuses databases whose names do not end in `_test` or `_benchmark`. It inserts synthetic projection rows with a repeatable 75% graded / 10% awaiting-review / 5% each in-progress, cancelled, and grading-failed distribution, measures the same unfiltered report and freshness path, and removes only its run-specific rows in `finally`. It samples cold Redis keys, warmed Redis keys, independent concurrent cold/warm application processes, Redis outage fallback, generation invalidation, and concurrent generation updates. “Cold” refers to unique empty Redis keys; SQL Server's buffer pool has already been warmed by the uncached baseline. Query counts and SQL execution times include generation lookups and independently refreshed MySQL/SQL Server freshness. Latencies are service-level measurements (not browser/HTTP latency); database execution time is aggregated from Laravel query events. CPU and memory resource use are not captured.

```sh
docker compose --env-file "$REPORTING_TEST_ENV" --project-name lti011-reporting -f compose.reporting-tests.yaml run --rm --entrypoint bash test-runner -lc 'php bin/reporting-benchmark.php --assessments=20 --submissions=20000 --requests=30 --concurrency=4 --warmup=5'
```

In the recorded isolated Docker run (20 assessments/versions, 20,000 submissions, 15,000 result revisions; 30 sequential samples; four concurrent processes; five warmup calls; 90-day start-time distribution), the pre-freshness-aggregation uncached baseline was p50/p95/p99 **79.15/88.12/187.63 ms**, 330 total database queries, and 2,439.30 ms summed database execution time. After freshness aggregation, the same uncached path measured **77.98/88.68/185.44 ms**, 240 total queries, and 2,409.26 ms summed DB time. The small latency movement is within this shared-container run's noise; the measured improvement is 90 fewer queries (27%) and a 47% reduction in MySQL query execution time, while SQL Server remained the dominant cost. These before/after runs use the same report SQL; there was no separate query-rewrite or index optimization, so an “optimized uncached query” is the same SQL path with the reduced freshness round trips.

For the same post-change dataset, 30 sequential cold-cache requests measured p50/p95/p99 **78.71/82.78/84.47 ms**; warm-cache requests measured **2.70/3.18/3.27 ms** and 362 requests/second at the service layer. Four-process cold-cache requests measured **2.94/126.61/132.33 ms** (29 hits, one miss; 119.61 requests/second); warm requests measured **3.02/25.61/25.90 ms** (all hits; 192.80 requests/second). The SQL Server generation update for one scope took 8.11 ms; four concurrent processes performed 100 generation updates in 0.797 seconds (125.44 updates/second). Redis-outage fallback completed in 78.03 ms with two MySQL and six SQL Server queries. The observed cold/warm difference is caching, not a query-plan improvement. This run does not provide a pre-generation consumer-throughput comparison; no safe historical consumer baseline was available. Treat all figures as local synthetic measurements, not production capacity or SLOs.

The cache metric log events use `reporting.cache.*`, `reporting.generation.update`, and `reporting.cache.invalidation`; slow SQL Server report queries log as `reporting.query.slow`, and freshness emits `reporting.synchronization.lag`. Generation contention increases with concurrent projection consumers on the shared global scope; use the benchmark and these metrics to assess this before scaling consumer concurrency. Troubleshoot delayed/degraded reporting by checking `php artisan reporting:status`, initial-backfill checkpoints, expired claims, failed events, SQL Server writer availability, and Redis health independently. Redis degradation affects latency; SQL Server or outbox/backfill degradation affects report availability or freshness.

## AWS-compatible messaging and Lambda demonstration (LTI-012)

MySQL remains authoritative for submissions, grading state, claim tokens, attempts, results, and outbox events. The optional SQS transport is asynchronous delivery only; Redis remains unrelated, and neither SQS nor Lambda writes authoritative grading results. Grading, reporting, and completion events use three independent outboxes so their retry policies and payloads remain decoupled. Existing database queue mode stays the default.

### Local emulators and startup

The default optional `sqs` Compose profile uses digest-pinned ElasticMQ `softwaremill/elasticmq-native:1.7.1` with configured grading, grading DLQ, completion, and completion DLQ queues. Visibility timeouts, long-poll durations, and receive-count thresholds are environment-driven. Local queue names default to `grading`, `grading-dlq`, `assessment-completed`, and `assessment-completed-dlq`; if you override a queue name, update `docker/elasticmq/elasticmq.conf` to provision the matching queue and redrive target. It implements the SQS-compatible API used by these tests; it does not emulate Lambda, IAM, KMS, CloudWatch, or all AWS edge behavior. Credentials are fixed fake `test` values and are accepted only with an explicit `http://` local emulator endpoint in `local`/`testing`. Local AWS traffic is internal to the Compose network.

LocalStack `2026.11.1` is available only through the separate `localstack` profile. The image digest is pinned. LocalStack currently requires a `LOCALSTACK_AUTH_TOKEN`; this task does not assume one, create paid resources, or purchase a subscription. If you already have eligible access, get a token from [LocalStack Auth Tokens](https://app.localstack.cloud/workspace/auth-tokens), keep it only in the ignored root `.env`, and follow the [token documentation](https://docs.localstack.cloud/aws/getting-started/auth-token/). If a token/license is unavailable, use ElasticMQ for SQS and run the Node Lambda handler tests directly; do not claim that Lambda-to-SQS emulator integration was validated. LocalStack Lambda execution requires Docker socket access. The socket is mounted only into the explicit LocalStack container; access to it is effectively host-root access, so use this profile only on a trusted local machine. Ordinary PHP, worker, publisher, and grading-service containers never mount it.

Root `.env` values used by Compose are `GRADING_TRANSPORT`, `GRADING_SQS_ACCESS_KEY`, `GRADING_SQS_SECRET_KEY`, `GRADING_SQS_URL_PREFIX`, `GRADING_SQS_ENDPOINT`, `GRADING_SQS_QUEUE`, `GRADING_SQS_DLQ`, `GRADING_SQS_REGION`, `GRADING_SQS_MAX_RECEIVE_COUNT`, `GRADING_SQS_VISIBILITY_TIMEOUT`, `GRADING_SQS_LONG_POLL_SECONDS`, `GRADING_SQS_HTTP_TIMEOUT_SECONDS`, `GRADING_SQS_CONNECT_TIMEOUT_SECONDS`, `GRADING_SQS_SDK_RETRIES`, `GRADING_OUTBOX_BATCH_SIZE`, `GRADING_OUTBOX_MAX_ATTEMPTS`, `GRADING_OUTBOX_MAX_MANUAL_RETRIES`, `GRADING_OUTBOX_LEASE_SECONDS`, `GRADING_OUTBOX_RETRY_BASE_SECONDS`, `GRADING_OUTBOX_RETRY_CAP_SECONDS`, `GRADING_OUTBOX_PUBLISHER_SLEEP_SECONDS`, `ASSESSMENT_COMPLETION_EVENTS_ENABLED`, `ASSESSMENT_COMPLETION_SQS_QUEUE`, `ASSESSMENT_COMPLETION_SQS_DLQ`, `ASSESSMENT_COMPLETION_SQS_VISIBILITY_TIMEOUT`, `ASSESSMENT_COMPLETION_SQS_LONG_POLL_SECONDS`, `ASSESSMENT_COMPLETION_SQS_MAX_RECEIVE_COUNT`, `ASSESSMENT_OUTBOX_BATCH_SIZE`, `ASSESSMENT_OUTBOX_MAX_ATTEMPTS`, `ASSESSMENT_OUTBOX_MAX_MANUAL_RETRIES`, `ASSESSMENT_OUTBOX_LEASE_SECONDS`, `ASSESSMENT_OUTBOX_RETRY_BASE_SECONDS`, `ASSESSMENT_OUTBOX_RETRY_CAP_SECONDS`, and optional `LOCALSTACK_AUTH_TOKEN`. The root example selects database mode and fake local credentials. No actual AWS credentials belong in source control.

For Laravel CLI processes run directly on the host, `backend/.env` separately supports the same transport/outbox settings plus `GRADING_SQS_ACCESS_KEY`, `GRADING_SQS_SECRET_KEY`, `GRADING_SQS_URL_PREFIX`, `GRADING_SQS_ENDPOINT`, and `GRADING_SQS_REGION`; the example endpoint is loopback, not the Compose service hostname. Compose injects the `elasticmq` hostname only into the SQS publisher and SQS worker. The ordinary PHP API receives the transport name and completion-event enable flag, not SQS credentials. In production, leave the dedicated static key/secret and endpoint override unset and use the AWS SDK's temporary workload credential provider (task/pod/instance role); do not reuse emulator keys.

Initial local setup and migration:

```sh
docker compose up -d --build
docker compose exec php php artisan migrate --force --no-interaction
docker compose --profile sqs up -d elasticmq
```

For SQS testing or transport use, configure root `.env` with:

```dotenv
GRADING_TRANSPORT=sqs
GRADING_SQS_ACCESS_KEY=test
GRADING_SQS_SECRET_KEY=test
GRADING_SQS_URL_PREFIX=http://elasticmq:9324/000000000000
GRADING_SQS_ENDPOINT=http://elasticmq:9324
ASSESSMENT_COMPLETION_EVENTS_ENABLED=true
```

Then recreate/start the optional services and explicitly switch the persisted transport after database work has drained:

```sh
docker compose up -d --force-recreate php queue-worker
docker compose --profile sqs up -d elasticmq sqs-outbox-publisher sqs-grading-worker
docker compose exec php php artisan grading:status
docker compose exec php php artisan grading:transport:switch sqs --confirm
docker compose exec php php artisan grading:status
```

The additional MySQL migration is `backend/database/migrations/2026_11_29_190000_add_sqs_grading_and_completion_outboxes.php`. It adds persisted transport/generation identity, cycle-fenced dispatch identity on submissions, the independent grading-dispatch and completion outboxes, database uniqueness constraints, and outbox claim indexes. It is additive and does not rewrite previously applied migrations. Run it only through the normal application migration path after reviewing the selected connection.

### Grading dispatch, retries, and recovery

When SQS mode is selected, submission finalization, pinned grading cycle, dispatch UUID/generation, transport generation, and the minimal `grading.requested` outbox row commit atomically in MySQL with reporting events. The payload contract is versioned and contains identifiers only:

```json
{
  "event_id": "stable-dispatch-uuid",
  "event_type": "grading.requested",
  "schema_version": 1,
  "submission_id": 42,
  "grading_cycle_id": "stable-cycle-uuid",
  "dispatch_generation": 1,
  "transport_generation": 2
}
```

The publisher claims a bounded batch with ownership tokens and a lease, commits the claim, then calls SQS outside the MySQL transaction. Successful send is acknowledged as `published`; network failures receive bounded eight-attempt exponential backoff with jitter and become `failed` for operator intervention. A send that succeeds but times out can be published again; duplicate deliveries are expected. The worker verifies submission, cycle, dispatch UUID, transport, generation, and schema before claim. Claim-token fencing and result uniqueness prevent older cycles, stale workers, duplicate messages, and DLQ redrive from creating duplicate logical results. Outbox completion is committed with grading completion/failure. Reporting projection events remain on their existing independent outbox and consumer.

Laravel's SQS job `tries=0` and the SQS worker's `--tries=0` are intentional: Laravel otherwise fails and deletes a job at its max attempts before SQS reaches its redrive threshold. SQS owns transport delivery exhaustion through `maxReceiveCount=15` and the configured grading DLQ. Laravel `failed_jobs` instead records explicit permanent application failures that call `fail()` and delete the message. Five logical grading attempts per cycle, ten bounded recovery dispatches, claim leases, circuit-breaker behavior, and application backoff remain separate. Circuit deferrals and duplicates do not increment logical grading attempts, but they do increment SQS receive counts and can eventually require DLQ redrive. Outbox publication retries are a separate eight-attempt budget plus at most three operator retries; they must not be multiplied by SDK retries (configured as zero).

Database queue recovery checks the exact queue row ID. SQS recovery does not pretend an approximate queue depth is an exact per-dispatch lookup: a committed dispatch remains unresolved in MySQL until its result/failure transaction marks it processed, so recovery skips pending, claimed, published, and failed outbox rows. Missing outbox events can be redispatched only within the existing cooldown/recovery budget. A published SQS message may be queued, delayed, in flight, or in the DLQ; operators use the outbox state and explicit SQS DLQ inspection/redrive, never queue depth alone. Metrics from `GetQueueAttributes` are approximate.

Before switching transports, configure `GRADING_TRANSPORT` to the intended destination and recreate the application/worker processes. `grading:transport:switch <database|sqs> --confirm` takes the persisted transport-state lock and refuses the transition while submitted/grading submissions, unresolved grading outbox rows, or database grading queue rows exist. This deliberately does not treat an approximately empty SQS queue as drained. Resolve or redrive DLQ work, complete/retry failed outbox events, and re-check `grading:status` before retrying the switch. The generation increments atomically on a successful switch; late duplicate messages from a completed generation are acknowledged as stale and cannot claim new work. Do not manually edit the transport-state row.

Operational commands:

```sh
docker compose exec php php artisan grading:status
docker compose exec php php artisan grading:recover --limit=100
docker compose exec php php artisan sqs:outbox:publish --type=all --once --batch=50
docker compose exec php php artisan sqs:outbox:retry grading <dispatch-uuid>
docker compose exec php php artisan sqs:outbox:retry completion <event-uuid>
```

`grading:status` reports exact MySQL submission/outbox counts and attempts, database queue counts when in database mode, and explicitly approximate SQS visible/delayed/in-flight counts, oldest age, and DLQ counts in SQS mode. A metric lookup failure is logged without exposing credentials. Lambda/CloudWatch invocation metrics are not provisioned in this ticket; CloudWatch infrastructure is deferred. Do not log event bodies, student data, answer text, tokens, or AWS credentials.

### Assessment completion Lambda

The independent completion event is written in the same MySQL transaction as the initial transition to `graded` and result revision 1. No event is written while an assessment awaits manual review. The event outbox has a unique submission key, so subsequent result revisions do not create another logical `assessment.completed` event. Completion events are opt-in (`ASSESSMENT_COMPLETION_EVENTS_ENABLED=false` by default) and are not backfilled when the flag is enabled later.

Version 1 payloads contain the event UUID, event type/version, completion type, submission/assessment/pinned-version IDs, result revision, and UTC completion timestamp. The Node.js 22 handler validates the exact schema and supported version, logs sanitized structured identifiers only, performs no external notification or authoritative database write, and returns `batchItemFailures` for malformed/unsupported SQS records. Duplicate successful records can produce duplicate structured log entries under SQS at-least-once delivery; no persistent idempotency store is used because logging has no authoritative side effect.

For an AWS SQS event source mapping, use a small 128 MiB function with a 3-second timeout, batch size 10, batching window 0, `ReportBatchItemFailures`, and a separate completion DLQ with a bounded redrive count (5 in the local queue config). The completion queue visibility timeout is 60 seconds, exceeding the AWS-recommended six-times-function-timeout margin (18 seconds). LocalStack documents SQS event-source mappings and partial-batch failures, but no LocalStack Lambda invocation/event-source mapping was run here; direct handler tests are the validated local alternative. ElasticMQ does not run Lambda.

Run the handler tests directly:

```sh
cd lambda/assessment-completion
npm test
cd ../..
```

### IAM, encryption, and production security

The following are least-privilege policy examples only; this project does not create IAM roles, queues, keys, or AWS resources. Replace the account, region, and queue names. Use TLS endpoints and temporary credentials from execution roles. Restrict key policies separately if using customer-managed KMS keys.

Grading outbox publisher (send only):

```json
{"Version":"2012-10-17","Statement":[{"Effect":"Allow","Action":["sqs:SendMessage"],"Resource":"arn:aws:sqs:us-east-1:123456789012:grading"}]}
```

Grading worker:

```json
{"Version":"2012-10-17","Statement":[{"Effect":"Allow","Action":["sqs:ReceiveMessage","sqs:DeleteMessage","sqs:ChangeMessageVisibility","sqs:GetQueueAttributes"],"Resource":"arn:aws:sqs:us-east-1:123456789012:grading"}]}
```

Completion-event publisher:

```json
{"Version":"2012-10-17","Statement":[{"Effect":"Allow","Action":["sqs:SendMessage"],"Resource":"arn:aws:sqs:us-east-1:123456789012:assessment-completed"}]}
```

Lambda execution role (in addition to scoped CloudWatch Logs write access):

```json
{"Version":"2012-10-17","Statement":[{"Effect":"Allow","Action":["sqs:ReceiveMessage","sqs:DeleteMessage","sqs:GetQueueAttributes"],"Resource":"arn:aws:sqs:us-east-1:123456789012:assessment-completed"}]}
```

Operational monitoring:

```json
{"Version":"2012-10-17","Statement":[{"Effect":"Allow","Action":["sqs:GetQueueAttributes"],"Resource":["arn:aws:sqs:us-east-1:123456789012:grading","arn:aws:sqs:us-east-1:123456789012:grading-dlq","arn:aws:sqs:us-east-1:123456789012:assessment-completed","arn:aws:sqs:us-east-1:123456789012:assessment-completed-dlq"]}]}
```

Administrative DLQ redrive (restricted to the grading DLQ and its target queue; completion redrive should use a separate equivalent policy):

```json
{"Version":"2012-10-17","Statement":[{"Effect":"Allow","Action":["sqs:StartMessageMoveTask","sqs:CancelMessageMoveTask","sqs:ListMessageMoveTasks","sqs:ReceiveMessage","sqs:DeleteMessage","sqs:GetQueueAttributes"],"Resource":"arn:aws:sqs:us-east-1:123456789012:grading-dlq"},{"Effect":"Allow","Action":["sqs:SendMessage"],"Resource":"arn:aws:sqs:us-east-1:123456789012:grading"}]}
```

For customer-managed SQS encryption keys, add only the necessary KMS data-key/decrypt permissions (`kms:GenerateDataKey`, `kms:Decrypt`) to the relevant producer/consumer principals and key policy; AWS-managed SQS encryption does not require customer KMS grants. Keep production traffic on AWS HTTPS endpoints, use role-based short-lived credentials, and never mount the Docker socket into application workers. ElasticMQ/LocalStack fake credentials and local HTTP endpoints are for an isolated development network only.

### Validation and known limitations

Laravel tests and the actual ElasticMQ redrive test must use the isolated `compose.grading-tests.yaml` project with disposable credentials and project-scoped MySQL storage. Example:

```sh
export GRADING_TEST_MYSQL_PASSWORD='disposable-test-password'
export GRADING_TEST_MYSQL_ROOT_PASSWORD='disposable-root-password'
docker compose --project-name lti012-sqs-tests -f compose.grading-tests.yaml --profile sqs up -d mysql elasticmq
docker compose --project-name lti012-sqs-tests -f compose.grading-tests.yaml --profile sqs run --rm php php artisan test
docker compose --project-name lti012-sqs-tests -f compose.grading-tests.yaml --profile sqs run --rm -e RUN_SQS_INTEGRATION_TESTS=1 php php artisan test --filter=SqsDeadLetterIntegrationTest
docker compose --project-name lti012-sqs-tests -f compose.grading-tests.yaml --profile sqs run --rm -e RUN_SQS_WORKER_INTEGRATION=1 php php artisan test --filter=SqsWorkerProcessIntegrationTest
```

The first test command uses MySQL only from that isolated project; its `RefreshDatabase` suite must never be pointed at the development database. The redrive test changes and deletes only unique temporary ElasticMQ queues. Direct Node handler tests are mocks/unit tests; ElasticMQ is an emulator integration test; no real AWS integration test or cloud resource provisioning is part of this work.

ElasticMQ and LocalStack do not establish AWS IAM policy enforcement, KMS behavior, CloudWatch metrics, exact production redrive timing, Lambda cold starts, cross-region/network behavior, or production throughput. SQS metrics are approximate, outbox records/results are exact MySQL state, and Lambda invocation/failure metrics need the later CloudWatch ticket. Retain processed outbox rows for audit initially; any cleanup must be a separate bounded, audited operation that preserves dispatch/event IDs, result history, and operator evidence. Alert on failed outbox rows, DLQ depth/age, unresolved submissions, and Lambda failures once production observability is provisioned.

## Production-style containers and AWS deployment (LTI-013)

LTI-013 adds production-built container artifacts without provisioning AWS resources. Development Compose remains unchanged and continues to use bind mounts, Angular `ng serve`, local databases, and emulator profiles. Production-built images are separate artifacts:

```sh
docker build -f docker/php/Dockerfile.production -t ltidemo-php:production-local .
docker build -f docker/angular/Dockerfile.production -t ltidemo-nginx:production-local .
docker build -f grading-service/Dockerfile.production -t ltidemo-grading-service:production-local grading-service
```

The Laravel image is the single immutable runtime for PHP-FPM, database/SQS grading workers, reporting workers, publishers, scheduler, and dedicated migration tasks. Composer dependencies are installed without development packages and authoritative classmaps are generated. Runtime `config:cache` runs in the container entrypoint only after runtime environment variables and secrets are present; no secret or `.env` file is copied into an image. Laravel storage and `bootstrap/cache` are writable ephemeral runtime paths, while logs go to stderr. The PHP image intentionally does not claim a read-only root filesystem because Laravel runtime configuration caching and framework storage require writable paths; this is a documented hardening tradeoff until a separate immutable-cache design is approved.

The Angular production build is a single multi-stage Node-to-Nginx image. Nginx serves hashed assets with immutable caching and `index.html` with revalidation. `/api`, `/sanctum/csrf-cookie`, and `/up` use FastCGI to PHP-FPM; arbitrary PHP execution is denied and API failures cannot fall through to the SPA index. The ECS web task runs Nginx and PHP-FPM in one task so FastCGI uses `127.0.0.1:9000`. The local production-style Compose override uses the same Nginx image with a narrowly scoped local FastCGI configuration and Docker DNS resolver so scaled PHP replicas can be recreated without rebuilding Nginx.

Production requires `APP_ENV=production`, `APP_DEBUG=false`, an HTTPS `APP_URL`, database-backed sessions, runtime secrets, `LOG_STACK=stderr`, `REPORTING_DB_TRUST_SERVER_CERTIFICATE=false`, non-local grading and SQS endpoints, real AWS credential-provider behavior, and `TRUSTED_PROXIES` containing only approved ALB/private proxy CIDRs. The application rejects local providers, emulator endpoints, fake `test` AWS credentials, fault injection, insecure session cookies, SQL Server certificate bypass, and unsafe production logging configuration. Forwarded HTTPS headers are trusted only after the configured proxy addresses are set; untrusted forwarded headers do not control secure URL or cookie behavior.

The complete production-style validation stack is isolated by project name, ports, credentials, and volumes. It has no application source bind mounts:

```sh
export PROD_VALIDATION_DB_PASSWORD='disposable-production-validation-password'
export PROD_VALIDATION_DB_ROOT_PASSWORD='disposable-production-validation-root-password'
export PROD_VALIDATION_GRADING_TOKEN='disposable-production-validation-token'
docker compose -p lti013-production -f compose.production.yaml up -d --build
docker compose -p lti013-production -f compose.production.yaml --profile migration run --rm migration
docker compose -p lti013-production -f compose.production.yaml up -d --scale php=2 php nginx queue-worker scheduler
curl --fail http://127.0.0.1:18081/
curl --fail http://127.0.0.1:18081/up
curl --fail http://127.0.0.1:18081/api/health
docker compose -p lti013-production -f compose.production.yaml ps
docker compose -p lti013-production -f compose.production.yaml down --volumes --remove-orphans
```

This local stack validates image startup, static assets, SPA deep links, API routing, health checks, shared database sessions/rate limiting, database queue worker startup, scheduler startup, container recreation, and internal .NET grading-service discovery. It does not emulate ECS, ALB, RDS, ElastiCache, ECR, IAM, or Secrets Manager. SQS and SQL Server reporting validation remain separate isolated profiles because ElasticMQ and the local SQL Server provisioning flow are not production AWS substitutes.

### ECS architecture

Fargate is the recommended initial deployment model. It avoids managing AMIs, ECS container instances, patching, instance draining, and capacity replacement while allowing independent task sizing and scaling. ECS on EC2 remains appropriate for sustained high-utilization worker fleets, specialized CPU/memory requirements, or lower steady-state compute cost when the team accepts instance-capacity operations. Fargate has higher per-unit cost and service quotas; neither model is assigned production capacity without measurements.

Illustrative task and service examples are under `deploy/ecs/`. They are placeholders, not directly deployable configurations: replace account IDs, image digests, secret ARNs, subnet IDs, security groups, target groups, and capacity settings. Separate task definitions exist for the web task, database grading worker, SQS grading worker, reporting worker, grading service, and migration task. The database and SQS grading services must not run simultaneously for the same logical workload; transport switching uses the guarded LTI-012 procedure and requires unresolved work to be drained or explicitly recovered.

The web task contains Nginx and PHP-FPM. Initial Fargate sizing assumptions are 1 vCPU/2 GiB for web and workers, and 0.5 vCPU/1 GiB for the .NET grading service and migration task. These are starting points only. Example service deployments use two web tasks, two database grading workers, two reporting workers, and zero SQS grading workers until SQS transport is explicitly selected. Deployment circuit breakers, 100% minimum healthy capacity, 200% maximum surge, ALB deregistration delay, and worker stop timeouts must be tuned together.

The illustrative resource budget is intentionally conservative: 12 PHP-FPM children per web task, two initial web tasks, a bounded grading worker count based on MySQL connections and grading-service concurrency, two reporting workers, one or two outbox publishers, and one scheduler. Keep a connection budget below the RDS MySQL and RDS SQL Server limits after accounting for deployment surge and administrative/migration connections. Scale using backlog per worker, oldest-message/event age, processing duration, and downstream saturation—not raw CPU alone. DLQ growth is an operational failure signal and must not automatically trigger more workers.

### Network and managed-service boundaries

Use a multi-AZ VPC with public subnets only for the HTTPS ALB and private subnets for ECS tasks. RDS MySQL, RDS SQL Server, ElastiCache Redis, workers, publishers, the scheduler, and the internal grading service remain private. Security groups permit only ALB-to-web, web/worker-to-database, worker-to-grading-service, and approved cache/SQS flows. Use NAT or VPC endpoints for ECR image pulls, Secrets Manager/SSM retrieval, SQS, and future CloudWatch log delivery. PHP-FPM is never a public listener.

RDS MySQL remains authoritative. RDS SQL Server remains a derived reporting store and must retain separate reader, writer, and migration/admin identities. The local SQL Server provisioning script cannot be assumed to run unchanged against RDS SQL Server; production requires an RDS-specific provisioning procedure and validation of supported administrative operations. Production database connections must use TLS and certificate validation. ElastiCache is reserved for the reporting cache and its bounded lock behavior; it is not silently repurposed for unrelated application state.

Secret values belong in Secrets Manager or SSM references. Task execution roles retrieve images and referenced secrets; application task roles receive only workload permissions. Migration credentials are injected only into one-shot migration tasks. The execution role and application task role are separate, and containers within one ECS task share the task role, so unrelated containers must not be co-located when their permissions differ.

### Expand-and-contract deployment lifecycle

The default deployment order is:

1. Build, validate, scan, and publish immutable digest-addressed images.
2. Run backward-compatible additive MySQL and reporting migrations through dedicated migration tasks.
3. Verify migration success and compatibility with existing replicas.
4. Deploy new web, worker, publisher, and service replicas.
5. Verify readiness, ALB target health, and dependency-specific operational metrics.
6. Gracefully drain old replicas, allowing worker claims, SQS visibility, publisher leases, and reporting claims to recover safely.
7. Validate queue backlog, oldest age, outbox failures, reporting freshness, DLQ growth, and grading-service capacity.
8. Remove obsolete schema elements only in a separately planned future release.

Application code must not require a schema element before the additive migration is complete. Coordinated maintenance windows are reserved for non-expandable changes such as incompatible engine upgrades, irreversible contract changes, or changes that cannot be represented by a backward-compatible dual-read/dual-write period. Migrations never run automatically from application replicas. Rollback of an image is preferred; rollback of an additive migration is not assumed safe.

ECS stop timeouts remain longer than process/network timeouts: database grading workers use a 60-second stop timeout for a 45-second worker timeout and 60-second claim lease; SQS visibility remains 90 seconds with 20-second long polling and 25-second SDK read timeout. Reporting consumers and publishers use bounded leases and recover after interruption. The singleton scheduler retains shared `onOneServer` and `withoutOverlapping` locks; do not run both persistent `schedule:work` and an external scheduler for the same commands.

### EC2 alternative

`deploy/ec2/user-data.example.sh` is a syntax-checkable ECS-on-EC2 bootstrap example. A production alternative would use an ECS-optimized AMI, encrypted EBS root volumes, a launch template, private subnets, an instance profile, an Auto Scaling Group, and capacity providers with managed draining. Instance replacement must be automatic and stateless; no permanent AWS credentials or application secrets belong in user data. The example uses instance-role configuration only and does not launch an instance.

AWS cost drivers include Fargate task-hours and ephemeral storage, EC2 instance utilization and NAT gateways, RDS instance/storage/backup/IO, SQL Server licensing, ElastiCache nodes, SQS requests/data transfer, ECR storage and transfer, ALB hours/data processing, Secrets Manager/SSM access, and future logging/metrics. No production cost estimate is claimed.

## CloudWatch observability (LTI-014)

LTI-014 adds CloudWatch-compatible observability without provisioning AWS resources. Laravel emits structured JSON to stderr and standalone CloudWatch Embedded Metric Format (EMF) records to stdout. The common log fields are UTC `timestamp`, `severity`, `service`, `environment`, `version`, `event`, `outcome`, and sanitized operational context. Correlation IDs are validated at the HTTP boundary, returned in `X-Correlation-ID`, and carried through jobs, outbox rows, SQS message attributes, reporting consumers, and Lambda. Correlation IDs are not metric dimensions and are not a substitute for event, dispatch, request, or idempotency identifiers.

Sensitive values are allowlisted out of operational context and recursively sanitized: credentials, cookies, authorization headers, tokens, request/response bodies, student responses, grading guides, SQL bindings, control characters, and arbitrary object contents are not emitted. Telemetry failures are best effort and cannot invalidate application transactions. EMF records can be lost around abrupt termination or non-blocking log delivery; CloudWatch metric delivery is not exactly once.

The metric namespace is `LTIDemo/Application`. Laravel owns request metrics, grading/reporting workers emit post-commit logical completion metrics, and one coordinated scheduler emits queue, outbox, reporting freshness, and collector-heartbeat snapshots every minute using `onOneServer` and `withoutOverlapping`. Dimensions are explicitly bounded to `Environment`, `Service`, `Transport`, `Outcome`, `Dependency`, `RouteGroup`, `StatusClass`, and `Outbox`; application version and arbitrary identifiers are log fields only. Empty backlogs emit zero; unavailable dependencies emit an availability/failure signal and never a false zero.

Configuration examples are under `deploy/cloudwatch/`:

- `metric-catalog.json` defines metric ownership, units, dimension sets, cardinality, and limitations.
- `dashboard.json` contains application, grading, reporting/cache, and infrastructure widgets. Replace resource placeholders only during approved deployment work.
- `alarms.json` contains illustrative sustained alarms and metric-math guidance. Thresholds are unvalidated initial assumptions.
- `log-groups.json` defines environment-separated groups, retention, encryption placeholders, and non-blocking delivery tradeoffs.
- `log-insights-queries.md` contains API, grading, correlation, circuit, outbox, Redis, and termination queries.
- `runbooks.md` contains safe response procedures preserving claim fencing, idempotency, transport switching, and transactional outbox guarantees.
- `sns-actions.json` and `iam-policy-examples.json` contain examples only; they do not create topics, subscriptions, permissions, or notifications.

ECS task definitions use environment-specific `awslogs` groups with `mode: non-blocking` and a bounded `4m` buffer. This protects application availability at the cost of possible log loss when CloudWatch delivery is unavailable. Log groups must be created and encrypted separately, and ECS execution-role permissions must be scoped to the intended groups; application task roles do not need log-delivery permissions for stdout/stderr.

Local validation is limited to syntax and isolated application behavior:

```sh
python3 -m json.tool deploy/cloudwatch/dashboard.json >/dev/null
for f in deploy/cloudwatch/*.json deploy/ecs/*task-definition.json; do python3 -m json.tool "$f" >/dev/null || exit 1; done
docker compose run --rm php php artisan test
docker compose run --rm php ./vendor/bin/pint --test
docker compose run --rm php php artisan observability:snapshot
```

The migration `2026_11_30_000000_add_correlation_ids_to_observability_outboxes.php` is additive and is required for correlation durability across publisher crashes and delayed recovery. Apply it only to an isolated validation database or approved production migration task; do not apply it to a development database as part of local observability checks. No local command validates CloudWatch ingestion, Logs Insights execution, alarm evaluation, SNS delivery, IAM enforcement, KMS behavior, or AWS-native metric semantics.
