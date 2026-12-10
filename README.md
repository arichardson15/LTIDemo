# LTIDemo — Language Assessment Platform

A full-stack language assessment platform built to demonstrate scalable
architecture, asynchronous processing, data integrity, and fault tolerance.

Administrators create and publish versioned assessments, students complete
assessments, and background workers process submissions through an independent
grading service.

## Technology Stack

- **Frontend:** Angular 21, TypeScript
- **Backend:** PHP 8.4, Laravel 13, .NET
- **Databases:** MySQL 8.4, SQL Server, Redis
- **Infrastructure:** Docker, AWS (ECS, EC2, SQS, Lambda, RDS, CloudWatch), Terraform
- **Quality & CI/CD:** GitHub Actions, SonarQube, PHPStan, ESLint, Trivy

## Architecture

```mermaid
flowchart LR
    User --> ALB
    ALB --> AngularNginx[Angular/Nginx]
    AngularNginx --> Laravel
    Laravel --> MySQL
    MySQL --> Outbox
    Outbox --> SQS
    SQS --> Workers
    Workers --> GradingService[.NET Grading Service]
    Workers --> MySQL
    Outbox --> ReportingWorker
    ReportingWorker --> SQLServer
    Laravel --> Redis
    Laravel --> SQLServer
```

## Key Engineering Decisions

| Decision | Reason |
|---|---|
| Modular monolith | Minimize complexity while maintaining clear business boundaries. |
| Independent grading service | Scale grading separately and isolate external service failures. |
| Asynchronous processing | Allow students to submit assessments without waiting for grading. |
| Transactional outbox | Prevent lost events and inconsistent database writes. |
| MySQL and SQL Server | Separate transactional workloads from expensive reporting queries. |
| Redis caching | Reduce database load with expiration, invalidation, and database fallback. |
| Assessment versioning | Preserve historical submissions and grading accuracy. |
| Optimistic and pessimistic locking | Prevent conflicting updates and concurrency-related data corruption. |
| Idempotent processing | Prevent duplicate results when messages are retried. |
| Dependency injection | Maintain loosely coupled, testable components. |

## Scalability & Reliability

- Horizontal scaling of stateless application containers and background workers.
- Circuit breakers, exponential backoff, and dead-letter queues.
- Database indexing, query optimization, and caching.
- Automatic recovery of interrupted background processing.
- Structured logging, correlation IDs, health checks, and monitoring.
- Graceful degradation when external dependencies become unavailable.

## Security & Quality

- Role-based authorization, Sanctum authentication, CSRF protection, and rate limiting.
- SOLID principles, service-layer architecture, and explicit API contracts.
- Unit, integration, concurrency, and failure-recovery testing.
- Automated CI validation, static analysis, and security scanning.
- Immutable container images and infrastructure as code.

## Performance

Local benchmark results:

| Metric | Before | After |
|---|---:|---:|
| Grading throughput | 13.60/sec | 25.53/sec |
| Reporting response time (median) | 79.15 ms | 2.70 ms |
| Reporting database queries | 330 | 240 |

## Quick Start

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

## Demo Accounts

Local and test seeders create:

| Role | Email |
|---|---|
| Administrator | `admin@example.com` |
| Evaluator | `evaluator@example.com` |
| Student | `test@example.com` |

Set `DEMO_ACCOUNT_PASSWORD` in `backend/.env`. These accounts and credentials
are for disposable local environments only.

## Main Workflows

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

## Tests and Checks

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
[`docs/ci-validation.md`](docs/ci-validation.md) for supported validation
profiles.

## Deployment

The application runs locally using Docker Compose. AWS infrastructure is
defined through Terraform and locally validated but has not been deployed to
AWS.

Detailed setup, testing, deployment, and operational instructions are
available in [`docs/`](docs/).

## Security

Do not commit `.env` files, credentials, private keys, real AWS credentials,
or production secrets. Use the example files as templates only. Production
configuration requires HTTPS, secure session cookies, trusted proxy settings,
validated SQL Server certificates, non-local service endpoints, and workload
credentials.

The security workflow audits Composer, npm, NuGet, containers, infrastructure,
and repository contents. Keep lockfiles current and run the relevant audit
before changing deployment images or dependencies.

## Repository Layout

```text
backend/          Laravel API, migrations, queues, grading, reporting
frontend/         Angular SPA
grading-service/  Optional .NET grading HTTP service
lambda/           Assessment-completion Lambda
docker/            Development and production container definitions
compose*.yaml     Local, integration, reporting, and production-style stacks
deploy/            AWS/ECS/CloudWatch examples
infra/             Terraform modules and environments
docs/              CI/CD and validation documentation
```

Production deployment files are examples and contain placeholders. Replace
image digests, account identifiers, network identifiers, certificates, and
secret references during an approved deployment.

## Engineering Philosophy

Keep architecture simple, measure before optimizing, protect data integrity,
design for failure, and introduce complexity only when it solves a meaningful
problem.
