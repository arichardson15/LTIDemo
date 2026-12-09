# LTIDemo Terraform infrastructure

This directory contains Terraform configuration only. It does not create AWS
resources until an operator explicitly runs an AWS-backed `terraform apply`.
The local validation performed for this change used `terraform init
-backend=false` and `terraform validate`; it did not use AWS credentials.

## Roots and versions

- `bootstrap-state`: creates the encrypted, versioned, public-access-blocked
  S3 state bucket and TLS-only bucket policy. Native S3 lockfiles are enabled
  by the environment roots; no DynamoDB lock table is required.
- `envs/development`: cost-conscious two-AZ foundation with one NAT gateway,
  private application/data subnets, ECR, metadata-only secrets, queues, data
  services, logging, ALB, IAM, and disabled application services by default.
- `envs/staging`: independent staging state and provider root.
- `envs/production`: independent production state and provider root with
  immutable image-digest validation and production-oriented safeguards.

Terraform is constrained to `>= 1.10.0, < 2.0.0` because native S3
`use_lockfile` support is required. The AWS provider is constrained to major
version 5 (`~> 5.80`) and the generated lockfiles currently select 5.100.0.
Provider major 5 is used because the resources in these modules are supported
there without introducing a second AWS provider dependency; exact versions are
reproducible through each root's `.terraform.lock.hcl`. The Lambda packaging
module additionally uses `hashicorp/archive` 2.8.1.

## Deployment stages

1. Run `bootstrap-state` once from a controlled administrative environment.
2. Initialize an environment root with its state bucket and environment key.
3. Apply the foundation while `enable_application_services = false`.
   This creates networking, IAM, ECR repositories, data services, queues,
   cache metadata, log groups, and secret metadata.
4. Publish application images externally and record immutable `@sha256:...`
   references. Populate Secrets Manager values externally; Terraform never
   reads secret values to inject them into tasks.
5. Provision application database identities and run the standalone migration
   task from `deploy/ecs/migration-task-definition.json`. Terraform does not
   run migrations or start them as container entrypoints.
6. Enable application services only after image, secret, and migration checks
   pass. ECS services use deployment circuit breakers and remain private.
7. Activate Lambda event sources only after the completion queue, function,
   permissions, and operational checks are verified.

The normal deployment process should use variables and stage-specific roots,
not repeated `terraform apply -target` commands. A future CI pipeline should
plan and apply the foundation, publish and scan images, populate secrets,
execute and verify migrations, then enable compatible services. Terraform
configuration does not authorize switching between database and SQS grading
workers: operators must drain outstanding work, stop the old workers, update
the persisted application transport through the existing application command,
and then start the new worker set. If a transition is interrupted, keep both
worker families stopped, inspect outbox/queue state and leases, restore the
last persisted transport selection, and resume only one worker family. Do not
rely on Terraform service-update ordering as an atomic switch.

## State and recovery

Use distinct state keys such as
`ltidemo/development/terraform.tfstate`,
`ltidemo/staging/terraform.tfstate`, and
`ltidemo/production/terraform.tfstate`. State files, plans, variable files,
and `.terraform` directories are ignored by Git; provider lockfiles are
intentionally committed.

S3 versioning permits recovery of a prior state object. Bootstrap state itself
must be retained under an administrator-controlled account or separate
bootstrap state location, with bucket access restricted to the bootstrap
operators and backup/versioning enabled. Before recovering an interrupted
operation, inspect the S3 lockfile metadata and the CloudTrail/operator
activity to verify that no active Terraform process owns the lock. Resolve
the failed process or wait for its lease to clear; use `force-unlock` only
after that verification and with the exact lock ID.

Critical stateful resources use deletion protection where enabled by the
environment. Lifecycle protection does not replace backup verification or a
review of database replacement plans. Production database deletion, final
snapshots, restore tests, and account isolation require an explicit operator
review.

## Security and application boundaries

Workloads use private subnets. The ALB targets Nginx on port 80; PHP-FPM is
not exposed. Database, Redis, and grading-service ingress is restricted by
security-group references. Interface endpoints are limited to ECR, CloudWatch
Logs, Secrets Manager, and SSM services; an S3 gateway endpoint supports ECR
layers and other S3 traffic. NAT may still be required for services not
covered by endpoints and remains a single-AZ cost-conscious setting in
development, not a production availability guarantee.

ECS execution and task roles are separate. Secrets are metadata-only until
populated outside Terraform. The application role publishes only to declared
queues; worker permissions are limited to receive/delete/visibility actions.
Administrative redrive permissions are intentionally outside the worker role.
AWS-managed RDS master credentials are used; application database users must
be created by the migration/operations process. Redis is a reporting cache
only, and its authentication/TLS compatibility must be verified against the
application client before production use.

## Timing and operational assumptions

The queue module preserves the established grading values: 45-second worker
timeout in the ECS command, 60-second application claim lease, 90-second
grading visibility timeout, 20-second long polling, and maximum receive
counts of 15 for grading and 5 for assessment completion. Lambda event-source
configuration must be added only after checking its batching window and
visibility timeout against the function timeout. SQS metrics are approximate;
backlog-per-worker and oldest-message age are preferred operational signals,
and DLQ depth is not a scaling signal.

Initial task counts, autoscaling thresholds, database connection budgets,
instance classes, retention values, and cost figures are assumptions requiring
load and AWS-region validation. No notification subscriptions are created.
The current module intentionally does not create autoscaling policies; a future
pipeline must set conservative minimum/maximum counts, cooldowns, and backlog-
per-worker plus oldest-message-age alarms after connection-budget validation.

## Secrets and state exposure

Terraform creates Secrets Manager metadata only. It never uses a
`secretsmanager_secret_version` resource or reads secret values through a data
source. ECS task definitions contain secret ARNs and JSON-key selectors, not
plaintext values. The ECS execution role is separated from the application
task role, and web and worker execution policies are scoped to their declared
secret sets.

RDS master passwords are generated and managed by RDS; the managed secret ARN
is an output, but the password value is not supplied to Terraform. Redis
authentication is different: when `redis_auth_token` is provided, the
provider may persist the sensitive token in Terraform state because the
ElastiCache API models it as a resource argument. Production therefore
requires an externally generated token and the state bucket must be treated as
credential-bearing. Rotate Redis tokens through an approved maintenance
procedure and replace affected ECS tasks. Rotate `APP_KEY`, database users,
and the grading bearer token in Secrets Manager, then force a new ECS
deployment so tasks reread the references. Never change Laravel `APP_KEY`
casually; all replicas and old/new compatible deployments must share it.

## Compatibility review findings

The generated web task uses the existing PHP-FPM plus Nginx same-task model:
PHP has no host port, Nginx exposes port 80, and the ALB targets Nginx only.
Worker commands preserve the 45-second timeout and SQS/database queue names.
Migration is a standalone task definition and has no ECS service. The
grading-service DNS name is `grading.internal` in the private namespace; its
service security group must be attached to the grading-service task.

The Terraform configuration does not claim that provider validation proves
AWS runtime compatibility. Fargate CPU/memory, RDS engine/edition and
Multi-AZ combinations, ElastiCache Redis 7.1 availability, PHP Redis TLS
certificate verification, SQL Server ODBC encryption, Lambda batching
visibility requirements, service quotas, and endpoint/NAT reachability remain
AWS-dependent checks. The current Lambda function uses Node.js 22, matching
the repository package requirement. SQS uses 90-second grading visibility,
20-second long polling, and receive limits of 15/5; Lambda event-source
batching and maximum concurrency are explicit Terraform controls.

## Observability and cost boundaries

Terraform manages only log groups and the SNS alarm topic; it does not
redefine the LTI-014 metric catalog, alarms, dashboard widgets, or
subscriptions. Log group names and retention align with
`deploy/cloudwatch/log-groups.json`; application metrics remain owned by the
existing LTI-014 JSON/EMF artifacts. Alarm metric math, dimensions, and
missing-data policies must continue to be sourced from
`deploy/cloudwatch/alarms.json` rather than duplicated in Terraform.

Illustrative cost categories are fixed baseline: ALB, at least one NAT
gateway, interface endpoints, ECS task hours, RDS instances/storage and
backups, ElastiCache nodes, and baseline CloudWatch log retention. Usage
dependent categories are NAT processed bytes, endpoint hours/data, custom
metrics and log ingestion, SQS requests, Lambda invocations/duration, ECR
storage, and snapshots. SQL Server Standard/Web licensing materially changes
RDS cost and availability options. No prices in this repository are current
AWS quotations. Development uses one NAT and single-node cache settings for
affordability; the full local Docker environment remains the preferred
personal demonstration environment because it avoids AWS baseline charges.

## Local validation

From each root:

```text
terraform fmt -check -recursive
terraform init -backend=false
terraform validate
```

The implementation was validated locally with Terraform 1.10.5:

- bootstrap root: `init -backend=false`, `validate` passed
- development root: `init -backend=false`, `validate` passed; `terraform test`
  passed `foundation_plan_does_not_require_aws`,
  `migration_task_is_prepared_without_starting_services`,
  `application_services_require_explicit_enablement`, and
  `publisher_requires_sqs_transport` (4/4)
- staging root: `init -backend=false`, `validate` passed; `terraform test`
  passed `lambda_event_source_is_off_by_default` and
  `lambda_event_source_is_independently_enableable` (2/2)
- production root: `init -backend=false`, `validate` passed; `terraform test`
  passed `rejects_tag_based_web_image` and
  `enforces_production_security_contract` (2/2)
- deployment artifact JSON parsing passed for the ECS and CloudWatch catalogs.
- `node --test lambda/assessment-completion/handler.test.mjs` passed (4/4).

Every Terraform test declares a mock AWS provider and uses plan mode; no test
can provision real resources. No AWS-backed `terraform plan`, `apply`, or
`destroy` was run. Terraform test coverage is focused on stage gates and
transport/event-source controls; full generated-task-definition comparison,
AWS quota checks, and production alarm evaluation remain deployment-pipeline
work.

