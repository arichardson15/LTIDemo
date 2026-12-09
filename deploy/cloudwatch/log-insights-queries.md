# CloudWatch Logs Insights queries

The application records JSON logs. These queries are illustrative and require deployed log groups. Replace `SOURCE` with the approved group names.

```sql
fields @timestamp, service, event, outcome, correlation_id, duration_ms, context
| filter severity = "error" or outcome = "failure"
| sort @timestamp desc
| limit 100
```

```sql
fields @timestamp, correlation_id, service, event, outcome, context
| filter correlation_id = "REPLACE_WITH_CORRELATION_ID"
| sort @timestamp asc
| limit 200
```

```sql
fields @timestamp, duration_ms, route_group, status_class, correlation_id
| filter ispresent(duration_ms) and duration_ms >= 1000
| sort duration_ms desc
| limit 100
```

```sql
fields @timestamp, service, event, outcome, correlation_id, context
| filter event like /grading/ and (outcome = "failure" or event like /retry/)
| sort @timestamp desc
| limit 200
```

```sql
fields @timestamp, service, event, correlation_id, context
| filter event like /circuit/ or event like /breaker/
| sort @timestamp desc
| limit 100
```

```sql
fields @timestamp, service, event, correlation_id, context
| filter event like /outbox/ and outcome = "failure"
| sort @timestamp desc
| limit 100
```

```sql
fields @timestamp, service, event, outcome, context
| filter event like /redis/ or event like /cache/
| sort @timestamp desc
| limit 100
```

```sql
fields @timestamp, service, event, context
| filter event like /termination/ or event like /shutdown/
| sort @timestamp desc
| limit 100
```

Application logs and infrastructure logs must be queried separately. ECS, ALB, RDS, ElastiCache, SQS, and Lambda native metrics are not application log records.
