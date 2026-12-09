<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class GradingTelemetry
{
    private const EVENT_TYPES = [
        'job_delivered',
        'stale_dispatch',
        'submission_queued',
        'claim_acquired',
        'duplicate_delivery',
        'grading_completed',
        'retryable_failure',
        'permanent_failure',
        'recovery_dispatched',
        'recovery_exhausted',
        'circuit_short_circuit',
        'circuit_state_transition',
    ];

    public function record(
        int $submissionId,
        string $eventType,
        ?int $logicalAttempt = null,
        ?int $queueDeliveryAttempt = null,
        ?string $outcome = null,
        ?string $failureCode = null,
    ): void {
        if (! in_array($eventType, self::EVENT_TYPES, true)) {
            throw new InvalidArgumentException('Unsupported grading telemetry event.');
        }

        DB::table('grading_events')->insert([
            'submission_id' => $submissionId,
            'event_type' => $eventType,
            'logical_attempt' => $logicalAttempt,
            'queue_delivery_attempt' => $queueDeliveryAttempt,
            'outcome' => $outcome,
            'failure_code' => $failureCode,
            'created_at' => now(),
            'occurred_at_us' => (int) round(microtime(true) * 1_000_000),
        ]);
    }
}
