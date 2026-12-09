# LTIDemo

LTIDemo is a language-proficiency assessment platform demonstrating versioned
assessments, student submissions, asynchronous grading, reporting projections,
and production-oriented operations.

## Stack

- Laravel 13 / PHP 8.4 API
- Angular 21 / TypeScript frontend
- MySQL 8.4 authoritative database
- SQL Server reporting projection
- Optional .NET grading service, SQS, Redis, and AWS-compatible deployment

## Quick start

Requirements: Docker Compose, Node.js 22, and npm 10.

```sh
cp .env.example .env
cp backend/.env.example backend/.env
docker compose up -d --build
docker compose exec --user "$(id -u):$(id -g)" php php artisan key:generate
docker compose exec --user "$(id -u):$(id -g)" php php artisan migrate --no-interaction
docker compose exec --user "$(id -u):$(id -g)" php php artisan db:seed \
  --class=AssessmentDemoSeeder --no-interaction
```

The Angular application is available at <http://localhost:4200>. The API is
available at <http://localhost:8000>, with health checks at
<http://localhost:8000/api/health>.

Set `HOST_UID` and `HOST_GID` before starting Compose if bind-mounted files
must remain owned by the host user:

```sh
export HOST_UID="$(id -u)"
export HOST_GID="$(id -g)"
docker compose up -d --build
```

## Demo accounts

Local and test seeders create:

| Role | Email |
| --- | --- |
| Administrator | `admin@example.com` |
| Evaluator | `evaluator@example.com` |
| Student | `test@example.com` |

Set `DEMO_ACCOUNT_PASSWORD` in `backend/.env`. These accounts and credentials
are for disposable local environments only.

## Main workflows

Administrators can create, edit, publish, discard, and archive versioned
assessments at `/administrator/assessments`. Published content is immutable;
revisions create a new draft version.

Students can discover published assessments, start or resume attempts, save
answers with revision and idempotency protection, submit, cancel, and view
results at `/student`.

Grading uses the database queue by default. SQS transport, external grading,
recovery, circuit-breaker, and completion-event demonstrations are available
through the Compose profiles and commands documented in
[`docs/ci-cd.md`](docs/ci-cd.md).

Administrator reporting is available at `/administrator/reports`. It reads
from the SQL Server reporting projection and exposes attempt counts, grading
status, result revisions, freshness, and cache status.

Evaluator/manual review is intentionally not implemented yet. Free-text
submissions stop at `awaiting_review` until that workflow is added.

## Tests and checks

```sh
cd frontend
npm ci
npm run lint
npm test -- --watch=false
npm run build

cd ../backend
php artisan test
vendor/bin/phpstan analyse --configuration=phpstan.neon.dist --no-progress

cd ../grading-service
dotnet restore --locked-mode
dotnet test --no-restore

cd ../lambda/assessment-completion
npm ci
npm test
```

CI runs the frontend, Lambda, PHPStan, .NET, integration, Docker, and security
checks. See [`docs/ci-cd.md`](docs/ci-cd.md) and
[`docs/ci-validation.md`](docs/ci-validation.md) for the supported validation
profiles.

## Security

Do not commit `.env` files, credentials, private keys, real AWS credentials,
or production secrets. Use the example files as templates only. Production
configuration requires HTTPS, secure session cookies, trusted proxy settings,
validated SQL Server certificates, non-local service endpoints, and workload
credentials.

The security workflow audits Composer, npm, NuGet, containers, infrastructure,
and repository contents. Keep lockfiles current and run the relevant audit
before changing deployment images or dependencies.

## Repository layout

```text
backend/       Laravel API, migrations, queues, grading, reporting
frontend/      Angular SPA
grading-service/  Optional .NET grading HTTP service
lambda/        Assessment-completion Lambda
docker/        Development and production container definitions
compose*.yaml  Local, integration, reporting, and production-style stacks
deploy/        AWS/ECS/CloudWatch examples
infra/         Terraform modules and environments
docs/          CI/CD and validation documentation
```

Production deployment files are examples and contain placeholders. Replace
image digests, account identifiers, network identifiers, certificates, and
secret references during an approved deployment.
