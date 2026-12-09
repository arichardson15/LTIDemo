# CI/CD and quality validation

## Checks

`CI / Required CI status` is the stable required status for fast validation. It covers frontend linting, strict Angular tests/build, Lambda tests, and locked .NET restore/build/test. Configure branch protection to require that check; do not require path-filtered jobs that may be absent.

The integration and production-container workflows are separate because they are slower and use disposable infrastructure. Require integration validation for changes to migrations, grading or workers, authentication/authorization, reporting projections, Redis, SQS, outbox publication, or production container configuration. These jobs must fail when infrastructure is unavailable; an expected exclusion must be stated in the pull request.

No workflow has AWS permissions, deployment credentials, or access to fork pull-request secrets. The workflows do not use `pull_request_target`, and checkout credentials are not persisted.

## Local commands

```sh
cd frontend && npm ci && npm run lint && npm run test:coverage && npm run build
cd lambda/assessment-completion && npm ci && npm test
cd grading-service && dotnet restore --locked-mode && dotnet build --no-restore && dotnet test --no-build
```

The .NET coverage command uses `coverage.runsettings` and emits Cobertura and
OpenCover reports. Production image scanning uses the pinned Trivy image and
fails on HIGH or CRITICAL findings, including fixable findings.

Integration suites use the existing isolated Compose files:

```sh
docker compose -f compose.grading-tests.yaml up --build --abort-on-container-exit --exit-code-from php
docker compose -f compose.reporting-tests.yaml up --build --abort-on-container-exit --exit-code-from test-runner
docker compose -f compose.grading-tests.yaml down --volumes --remove-orphans
docker compose -f compose.reporting-tests.yaml down --volumes --remove-orphans
```

These commands must never target the development Compose project or its volumes.

## Analysis and coverage policy

PHPStan/Larastan starts at level 5. The baseline file is intentionally narrow and must not become a blanket exclusion. New errors must be fixed rather than added to the baseline. Coverage is reported before thresholds are selected; fast-suite and integration-suite coverage are separate, and new or changed business logic should include focused tests for authorization, transactions, grading, recovery, idempotency, and data integrity.

Angular uses Angular ESLint with strict TypeScript and template checking. Vitest coverage is V8/LCOV-compatible. Existing stylesheet budget warnings are reported separately from lint and test failures.

## Optional local SonarQube

SonarQube is not part of ordinary development and is bound to localhost only:

```sh
export SONAR_DB_PASSWORD='use-a-local-password'
docker compose -f compose.sonar.yaml --profile sonar up -d
docker compose -f compose.sonar.yaml --profile sonar ps
docker compose -f compose.sonar.yaml --profile sonar down
```

The initial Community Build login is `admin`/`admin`; rotate it immediately and keep project tokens outside Git. The named volumes are persistent and are not removed by `down`; use `down --volumes` only when intentionally deleting local analysis data. SonarQube requires additional Docker Desktop/WSL2 memory, typically at least 4 GB available to Docker.

The application and grading-service analyses are separate projects. Local SonarQube cannot receive GitHub-hosted runner results or provide GitHub PR decoration. Record the scanner command, imported coverage paths, quality-gate result, and any blocker in the validation report; do not claim analysis was performed when the service or scanner was unavailable.

The application scanner uses the checked-in `sonar-project.properties` file. After generating frontend LCOV and starting SonarQube, run a compatible SonarScanner CLI against the repository with `-Dsonar.host.url=http://127.0.0.1:9000` and a project-scoped token supplied through the environment. For the grading service, use SonarScanner for .NET around the locked restore/build/test lifecycle with project key `ltidemo-grading-service`; keep the token out of command history and source control.

Exact local sequence:

```sh
export SONAR_DB_PASSWORD='local-only-password'
export SONAR_TOKEN='project-token-from-sonarqube'
docker compose -f compose.sonar.yaml --profile sonar up -d
cd frontend && npm ci && npm run test:coverage && cd ..
docker run --rm --network ltidemo_sonar-private \
  -v "$PWD:/usr/src" -w /usr/src \
  sonarsource/sonar-scanner-cli@sha256:8bb84373f00346f9a579adb7ccb2999f8cd050ab7167fa9ae08a16069de03c84 \
  -Dsonar.host.url=http://sonarqube:9000 \
  -Dsonar.token="$SONAR_TOKEN" \
  -Dsonar.projectKey=ltidemo-application

docker run --rm --network ltidemo_sonar-private \
  -v "$PWD:/src" -w /src/grading-service \
  mcr.microsoft.com/dotnet/sdk:10.0 sh -lc '
    dotnet tool install --global dotnet-sonarscanner --version 10.4.1 &&
    export PATH="$PATH:/root/.dotnet/tools" &&
    dotnet sonarscanner begin /k:ltidemo-grading-service /n:"LTIDemo grading-service" \
      /d:sonar.host.url=http://sonarqube:9000 /d:sonar.token="$SONAR_TOKEN" \
      /d:sonar.cs.opencover.reportsPaths=/src/grading-service/TestResults-sonar/**/coverage.opencover.xml &&
    dotnet restore --locked-mode &&
    dotnet build --no-restore --configuration Release &&
    dotnet test --no-build --configuration Release --settings coverage.runsettings \
      --collect:"XPlat Code Coverage" --results-directory TestResults-sonar &&
    dotnet sonarscanner end /d:sonar.token="$SONAR_TOKEN"
  '
open http://127.0.0.1:9000
docker compose -f compose.sonar.yaml --profile sonar down
```

Rotate the initial `admin`/`admin` login before creating project tokens. No ordinary application database migration is required for LTI-016. Rebuild ordinary application containers when using changed Composer/npm/NuGet dependencies, for example `docker compose up --build`; do not run destructive migrations against the development database.

## Deployment boundary

LTI-016 does not deploy to AWS, publish images, register runners, or modify GitHub settings. Future deployment should use GitHub OIDC with protected environments and temporary credentials, immutable image references, staged Terraform, a dedicated migration task, ECS rollout verification, transport switching safeguards, and documented rollback/recovery.
