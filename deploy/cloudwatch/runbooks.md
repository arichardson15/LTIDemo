# Observability incident runbooks

These are safe first-response procedures. Thresholds and capacity limits require production validation.

## API latency or 5xx spike

Check the API latency/error alarm, ALB target health, recent deployment events, and the `duration_ms`/`status_class` queries. Check `php artisan grading:status` only if grading calls are on the request path. Roll back or stop a bad deployment using the approved ECS procedure; do not increase workers before checking database and downstream capacity.

## Database connection exhaustion

Check RDS connections, Laravel error logs, task count, and connection pool/configuration. Use `php artisan grading:status` and `php artisan reporting:status` to separate queue/outbox pressure from database availability. Reduce load or restore the affected dependency through the approved change process; do not reset or delete the database.

## Grading backlog or external grading outage

Compare exact MySQL queue/outbox counts with approximate SQS metrics. Inspect grading failure, retry, circuit, and DLQ queries. Confirm the circuit breaker state with `php artisan grading:status`. Restore the provider or use the approved transport-switch procedure only after the drain/fencing preconditions pass; do not purge queues or blindly redrive messages.

## Dead-letter messages

Inspect DLQ payload metadata through the approved restricted process and correlate by event/dispatch identifier. Verify claim fencing and failure reason before a bounded, reviewed redrive. Never edit message bodies, bypass idempotency, or use redrive as a substitute for fixing the failing boundary.

## Outbox publication failure

Run `php artisan grading:status` or `php artisan reporting:status`, inspect failed rows and publisher logs, and verify database connectivity and destination availability. Use the existing bounded retry/recovery command only after identifying the cause. Do not mark rows complete manually or create a second publisher.

## Reporting freshness or SQL Server outage

Run `php artisan reporting:status`; inspect reporting outbox age, claim expiry, SQL Server availability, and Redis fallback logs independently. Restore SQL Server or the network path, then verify projection progress and freshness. Do not write directly to the projection tables or purge the reporting outbox.

## Redis outage

Confirm cache errors and SQL Server/database health. The reporting cache is allowed to fall back; verify report correctness and latency while Redis is unavailable. Restore Redis credentials/connectivity and verify cache hits after recovery. Do not treat cache misses as data loss or reset the cache as a first response.

## ECS deployment failure or worker termination

Check task stopped reasons, target health, ECS capacity, and structured termination logs. Confirm active claims/outbox leases and recovery activity with the existing status commands. Restart or roll back through the approved ECS procedure; do not kill active workers repeatedly or shorten leases without evaluating duplicate delivery and fencing behavior.

## Common recovery verification

Verify health endpoints, task stability, queue/outbox age decreasing, no new DLQ growth, circuit state closed or probing as expected, reporting freshness recovering, and absence of new failure records. CloudWatch ingestion, alarm evaluation, SNS delivery, and IAM enforcement require AWS evidence and cannot be established by local JSON validation.
