<?php

return [
    'outbox' => [
        'max_attempts' => (int) env('REPORTING_OUTBOX_MAX_ATTEMPTS', 8),
        'max_manual_retries' => (int) env('REPORTING_OUTBOX_MAX_MANUAL_RETRIES', 3),
        'lease_seconds' => (int) env('REPORTING_OUTBOX_LEASE_SECONDS', 90),
        'batch_size' => (int) env('REPORTING_OUTBOX_BATCH_SIZE', 50),
        'retry_base_seconds' => (int) env('REPORTING_OUTBOX_RETRY_BASE_SECONDS', 5),
        'retry_cap_seconds' => (int) env('REPORTING_OUTBOX_RETRY_CAP_SECONDS', 900),
    ],
    'backfill' => [
        'batch_size' => (int) env('REPORTING_BACKFILL_BATCH_SIZE', 100),
    ],
    'freshness' => [
        'delay_warning_seconds' => (int) env('REPORTING_SYNC_DELAY_WARNING_SECONDS', 60),
    ],
    'cache' => [
        'enabled' => filter_var(env('REPORTING_CACHE_ENABLED', true), FILTER_VALIDATE_BOOL),
        'ttl_seconds' => max(5, min(3600, (int) env('REPORTING_CACHE_TTL_SECONDS', 60))),
        'ttl_jitter_seconds' => max(0, min(300, (int) env('REPORTING_CACHE_TTL_JITTER_SECONDS', 15))),
        'lock_seconds' => max(5, min(60, (int) env('REPORTING_CACHE_LOCK_SECONDS', 15))),
        'wait_milliseconds' => max(0, min(2000, (int) env('REPORTING_CACHE_WAIT_MILLISECONDS', 750))),
        'fallback_lock_seconds' => max(2, min(30, (int) env('REPORTING_CACHE_FALLBACK_LOCK_SECONDS', 7))),
        'date_range_limit_days' => max(1, min(366, (int) env('REPORTING_DATE_RANGE_LIMIT_DAYS', 366))),
        'slow_query_milliseconds' => (int) env('REPORTING_SLOW_QUERY_MILLISECONDS', 500),
        'prefix' => env('REPORTING_CACHE_NAMESPACE', 'reporting:v1'),
    ],
    'fault_injection' => [
        'enabled' => filter_var(env('REPORTING_FAULT_INJECTION_ENABLED', false), FILTER_VALIDATE_BOOL),
        'point' => env('REPORTING_FAULT_INJECTION_POINT'),
        'event_id' => env('REPORTING_FAULT_INJECTION_EVENT_ID'),
    ],
];
