# LTI-016 validation baseline

This report records local validation performed during LTI-016 implementation. GitHub-hosted workflow results are not represented here because the workflows have not executed on GitHub.

## Passed locally

| Area | Result |
| --- | --- |
| Frontend | 14 test files, 37 tests passed; Angular production build passed |
| Frontend coverage | 60.38% statements, 56.51% branches, 50.15% functions, 61.38% lines; LCOV generated under `frontend/coverage/frontend` |
| Frontend lint | Angular ESLint TypeScript and template lint passed |
| Lambda | 4 tests passed; `npm ci` passed with committed lockfile |
| Lambda coverage/package | 100% lines/functions, 87.50% branches; `npm pack --dry-run` passed |
| .NET | Locked restore, Release build, analyzers, and 10 tests passed |
| .NET coverage | 67.35% lines, 49.12% branches; Cobertura and OpenCover under `grading-service/tests/.../TestResults/` |
| PHPStan/Larastan | Level 5 completed with 347 existing findings captured in the narrow baseline |
| Pint | Passed all 210 files after fixing two straightforward style findings |
| Laravel fast suite | 105 passed, 635 assertions, 36 expected infrastructure-gated skips; no unexpected skips or failures |
| Laravel Clover | 63.97% statements, 58.57% methods, 63.63% elements; `backend/storage/framework/coverage.xml` |
| Composer audit | No production dependency advisories |
| npm audit | No production dependency vulnerabilities in frontend or Lambda |
| Gitleaks | No leaks found; redacted scan output did not expose secret values |
| Trivy | No HIGH/CRITICAL repository dependency findings; vulnerability DB was refreshed before scanning |
| Production images | PHP, Angular/Nginx, and grading-service images built successfully |
| Grading image | Started with disposable authentication and returned HTTP 200 from `/health/ready` |
| Compose configuration | Development, grading, reporting, production, and optional SonarQube configurations parse with required disposable variables |
| SonarQube | Both analyses completed with imported coverage and quality gates `OK` |

The .NET analyzer run reported five warnings (CA1861, CA1848, and CA5369) and no errors. Whitespace formatting passed; full `dotnet format --verify-no-changes` is clean at severity `error` and returns nonzero only because warning-level CA1848 is reported by the analyzer pass. Existing Angular stylesheet budget warnings remain separate from lint/test failures: `assessment-editor.scss` and `assessment-history.scss` exceed the current 4 kB warning budget.

PHPStan’s 347 baseline occurrences group as: `property.notFound` 152, `argument.type` 13, `method.notFound` 7, `method.nonObject` 6, `return.type` 5, `match.unhandled` 3, `nullsafe.neverNull` 2, `class.notFound` 2, and one each of `catch.neverThrown`, `booleanOr.alwaysFalse`, and `identical.alwaysFalse`. The baseline is checked in, is not regenerated in CI, and any growth requires explicit review; new errors fail PHPStan.

SonarQube results:

| Project | Source scope | Coverage | Bugs | Vulnerabilities | Hotspots | Code smells | Duplication | Gate |
| --- | --- | ---: | ---: | ---: | ---: | ---: | ---: | --- |
| `ltidemo-application` | 371 files, PHP/TS/JS/Terraform/configuration | 62.4% | 0 | 0 | 4 | 104 | 1.3% | OK |
| `ltidemo-grading-service` | 22 files, .NET/contracts/Docker | 81.7% | 0 | 0 | 1 | 14 | 0.0% | OK |

## Image report

The local builds were not pushed:

| Image | Local size |
| --- | ---: |
| `ltidemo-php:lti016` | 1,112,696,434 bytes |
| `ltidemo-angular:lti016` | 92,872,286 bytes |
| `ltidemo-grading:lti016` | 361,069,220 bytes |

The PHP image runs as UID/GID 33:33. The grading image runs as non-root UID 1654 and has its readiness health check. The Angular image retains the existing Nginx runtime architecture.

## Not executed or environment-limited

- The full infrastructure-dependent Laravel integration suites were not rerun as part of this configuration change; use the isolated Compose workflows when affected areas change. This avoids changing or repeatedly probing the development database.
- SonarQube analysis was not run. Startup was verified, but no quality-gate or coverage-import result is claimed because scanner tokens were not created.
- GitHub Actions, branch protection, Dependabot pull requests, actionlint, and GitHub-hosted runner durations were not observed locally.
- Trivy production-image scans found HIGH/CRITICAL base-image findings: PHP `306` total (`298` HIGH, `8` CRITICAL) and Angular `87` total (`84` HIGH, `3` CRITICAL); grading-service reported `0`. The findings include fixable, deferred, affected, and will-not-fix items and currently violate the documented image-scan failure policy. Trivy infrastructure scanning also failed in the local image while parsing bundled Rego policy, so that result is a scanner execution failure rather than a clean scan.
- No AWS deployment, OIDC configuration, image push, repository-setting change, runner registration, commit, or push was performed.

## LTI-016 security remediation

The production image remediation was validated locally without publishing images:

| Image | Original HIGH/CRITICAL | Remediated HIGH/CRITICAL | Remediated image size | Result |
| --- | ---: | ---: | ---: | --- |
| PHP-FPM | 306 (298 HIGH, 8 CRITICAL) | 105 (102 HIGH, 3 CRITICAL) | 1,026,975,820 bytes | Policy still fails on unresolved Debian findings |
| Angular/Nginx | 87 (84 HIGH, 3 CRITICAL) | 0 | 92,872,286 bytes | Image vulnerability policy passes |
| .NET grading service | 0 | 0 | 361,069,220 bytes | No change required |

The PHP Dockerfile now pins the Composer and PHP base-image digests, removes Composer and build-only packages from the final layer, retains the runtime `libzip4` library, and removes `linux-libc-dev`. Required `bcmath`, `intl`, `mbstring`, `pdo_mysql`, `pdo_sqlsrv`, `redis`, `sqlsrv`, and `zip` extensions are present, and `php-fpm -t` succeeds. The remaining PHP critical findings are `CVE-2025-7458` (`libsqlite3-0`, no fixed version), `CVE-2026-6653` (`libxml2`, deferred upstream fix), and `CVE-2023-45853` (`zlib1g`, Debian will-not-fix). SQLite support remains enabled to avoid changing application behavior; removing it requires a separate compatibility decision and integration validation.

The Angular image uses `apk upgrade --no-cache` in the final Alpine runtime layer. The remediated scan identified Alpine 3.23.3 and no HIGH/CRITICAL vulnerabilities. The .NET image remains clean.

The original Trivy infrastructure failure was a bundled-policy parser incompatibility in Trivy 0.58.2. A clean-cache scan with pinned Trivy `0.77.0@sha256:6c905f47039ccead7e05e9c452b9a880e02d5a410d7eb6b70fa71fd9f7f54a36` completed successfully across all four Terraform roots, producing 32 HIGH/CRITICAL misconfiguration findings (18 CRITICAL, 14 HIGH). Those are real infrastructure findings, not a scanner execution failure, and remain subject to the existing policy.

SonarQube hotspot detail retrieval was not completed in this environment because SonarQube was not running and no `SONAR_TOKEN` was present. No hotspot was marked safe by this remediation.
