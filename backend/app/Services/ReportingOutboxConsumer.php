<?php

namespace App\Services;

use App\Enums\ReportingOutboxStatus;
use App\Exceptions\PermanentReportingEventException;
use App\Exceptions\ReportingDependencyMissingException;
use App\Observability\EmfMetricEmitter;
use App\Support\CorrelationContext;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use JsonException;

class ReportingOutboxConsumer
{
    public function __construct(
        private readonly ReportingProjectionWriter $projectionWriter,
        private readonly ReportingFaultInjector $faultInjector,
        private readonly EmfMetricEmitter $metrics,
    ) {}

    /**
     * @return array{processed: int, retried: int, failed: int, stale_acknowledgements: int}
     */
    public function processBatch(int $limit): array
    {
        $startedAt = microtime(true);
        $this->assertProjectionReady();
        $claimed = $this->claimBatch($limit);
        $counts = ['processed' => 0, 'retried' => 0, 'failed' => 0, 'stale_acknowledgements' => 0];

        foreach ($claimed as $event) {
            CorrelationContext::set($event['correlation_id'] ?? null);
            try {
                $outcome = $this->processEvent($event);
            } finally {
                CorrelationContext::clear();
            }
            if ($outcome === 'stale') {
                $counts['stale_acknowledgements']++;
            } else {
                $counts[$outcome]++;
                if ($outcome === 'processed') {
                    $this->metrics->emit('reporting_completion', [
                        'Environment' => (string) env('APP_ENV', 'unknown'),
                        'Service' => (string) env('OBSERVABILITY_SERVICE', 'reporting-worker'),
                        'Outcome' => 'success',
                    ], [
                        'ReportingEventProcessedCount' => ['unit' => 'Count', 'value' => 1],
                    ]);
                }
            }
        }
        Log::info('Reporting consumer batch completed.', [
            'metric' => 'reporting.consumer.batch',
            ...$counts,
            'claimed_count' => count($claimed),
            'duration_ms' => (int) round((microtime(true) - $startedAt) * 1000),
        ]);

        return $counts;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function claimBatch(int $limit): array
    {
        return DB::transaction(function () use ($limit): array {
            $now = now('UTC');
            $rows = DB::table('reporting_outbox')
                ->where('available_at', '<=', $now)
                ->where(function ($query) use ($now): void {
                    $query->where('status', ReportingOutboxStatus::Pending->value)
                        ->orWhere(function ($expired) use ($now): void {
                            $expired->where('status', ReportingOutboxStatus::Claimed->value)
                                ->where('claimed_until', '<=', $now);
                        });
                })
                ->orderBy('id')
                ->limit($limit)
                ->lock('FOR UPDATE SKIP LOCKED')
                ->get();

            $claimed = [];
            $maximumAttempts = max(1, (int) config('reporting.outbox.max_attempts', 8));
            foreach ($rows as $row) {
                if ((int) $row->attempts >= $maximumAttempts) {
                    DB::table('reporting_outbox')->where('id', $row->id)->update([
                        'status' => ReportingOutboxStatus::Failed->value,
                        'claim_token' => null,
                        'claimed_until' => null,
                        'last_failure_code' => 'delivery_budget_exhausted',
                        'updated_at' => $now,
                    ]);

                    continue;
                }

                $token = (string) Str::uuid();
                $attempts = (int) $row->attempts + 1;
                DB::table('reporting_outbox')->where('id', $row->id)->update([
                    'status' => ReportingOutboxStatus::Claimed->value,
                    'attempts' => $attempts,
                    'claim_token' => $token,
                    'claimed_until' => $now->copy()->addSeconds(
                        max(10, (int) config('reporting.outbox.lease_seconds', 90)),
                    ),
                    'updated_at' => $now,
                ]);
                $claimed[] = [
                    'id' => (int) $row->id,
                    'event_id' => (string) $row->event_id,
                    'source_key' => $row->source_key === null ? null : (string) $row->source_key,
                    'aggregate_type' => (string) $row->aggregate_type,
                    'aggregate_id' => (int) $row->aggregate_id,
                    'aggregate_sequence' => (int) $row->aggregate_sequence,
                    'event_type' => (string) $row->event_type,
                    'schema_version' => (int) $row->schema_version,
                    'payload' => $row->payload,
                    'occurred_at' => (string) $row->occurred_at,
                    'attempts' => $attempts,
                    'claim_token' => $token,
                ];
            }

            return $claimed;
        }, 3);
    }

    /**
     * @param  array<string, mixed>  $event
     * @return 'processed'|'retried'|'failed'|'stale'
     */
    private function processEvent(array $event): string
    {
        try {
            $payload = json_decode((string) $event['payload'], true, 64, JSON_THROW_ON_ERROR);
            if (! is_array($payload)) {
                throw new PermanentReportingEventException('invalid_event_payload');
            }
            $event['payload'] = $payload;
            $processed = DB::connection('reporting_writer')->transaction(function () use ($event): bool {
                $inbox = DB::connection('reporting_writer')->table('reporting_processed_events');
                if ($inbox->where('event_id', $event['event_id'])->exists()) {
                    return false;
                }
                if ($event['source_key'] !== null && $inbox->where('source_key', $event['source_key'])->exists()) {
                    return false;
                }

                $this->projectionWriter->apply($event);
                $inbox->insert([
                    'event_id' => $event['event_id'],
                    'source_key' => $event['source_key'],
                    'aggregate_type' => $event['aggregate_type'],
                    'aggregate_id' => $event['aggregate_id'],
                    'aggregate_sequence' => $event['aggregate_sequence'],
                    'event_type' => $event['event_type'],
                    'schema_version' => $event['schema_version'],
                    'occurred_at' => $event['occurred_at'],
                    'processed_at' => now('UTC'),
                ]);

                return true;
            }, 3);

            if ($processed) {
                $this->faultInjector->afterProjectionCommit((string) $event['event_id']);
            }

            return $this->acknowledge($event) ? 'processed' : 'stale';
        } catch (PermanentReportingEventException $exception) {
            return $this->fail($event, $exception->failureCode) ? 'failed' : 'stale';
        } catch (ReportingDependencyMissingException) {
            return $this->deferOrFail($event, 'dependency_missing');
        } catch (JsonException) {
            return $this->fail($event, 'invalid_event_json') ? 'failed' : 'stale';
        } catch (QueryException $exception) {
            Log::warning('Reporting event SQL statement failed.', [
                'event_id' => $event['event_id'],
                'event_type' => $event['event_type'],
                'sql_state' => (string) ($exception->errorInfo[0] ?? $exception->getCode()),
                'driver_code' => (int) ($exception->errorInfo[1] ?? 0),
            ]);
            DB::purge('reporting_writer');
            if ($this->wasProcessed($event)) {
                return $this->acknowledge($event) ? 'processed' : 'stale';
            }
            if ($this->isTransientSqlFailure($exception)) {
                return $this->deferOrFail($event, 'reporting_store_unavailable');
            }

            return $this->fail($event, 'reporting_projection_rejected') ? 'failed' : 'stale';
        } catch (\Throwable $exception) {
            DB::purge('reporting_writer');
            Log::error('Reporting event processing failed unexpectedly.', [
                'event_id' => $event['event_id'],
                'event_type' => $event['event_type'],
                'failure_type' => $exception::class,
            ]);

            return $this->deferOrFail($event, 'reporting_internal_failure');
        }
    }

    /**
     * @param  array<string, mixed>  $event
     */
    private function wasProcessed(array $event): bool
    {
        try {
            $inbox = DB::connection('reporting_writer')->table('reporting_processed_events');

            return $inbox->where('event_id', $event['event_id'])->exists()
                || ($event['source_key'] !== null
                    && $inbox->where('source_key', $event['source_key'])->exists());
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * @param  array<string, mixed>  $event
     */
    private function acknowledge(array $event): bool
    {
        $updated = DB::table('reporting_outbox')
            ->where('id', $event['id'])
            ->where('status', ReportingOutboxStatus::Claimed->value)
            ->where('claim_token', $event['claim_token'])
            ->update([
                'status' => ReportingOutboxStatus::Processed->value,
                'claim_token' => null,
                'claimed_until' => null,
                'processed_at' => now('UTC'),
                'last_failure_code' => null,
                'updated_at' => now('UTC'),
            ]);

        if ($updated === 0) {
            Log::notice('Stale reporting consumer acknowledgement ignored.', [
                'event_id' => $event['event_id'],
                'event_type' => $event['event_type'],
            ]);

            return false;
        }

        return true;
    }

    /**
     * @param  array<string, mixed>  $event
     */
    private function deferOrFail(array $event, string $failureCode): string
    {
        $attempts = (int) $event['attempts'];
        $maxAttempts = max(1, (int) config('reporting.outbox.max_attempts', 8));
        if ($attempts >= $maxAttempts) {
            return $this->fail(
                $event,
                $failureCode === 'dependency_missing'
                    ? 'dependency_retry_budget_exhausted'
                    : 'delivery_retry_budget_exhausted',
            ) ? 'failed' : 'stale';
        }

        $base = max(1, (int) config('reporting.outbox.retry_base_seconds', 5));
        $cap = max($base, (int) config('reporting.outbox.retry_cap_seconds', 900));
        $ceiling = min($cap, $base * (2 ** min(16, max(0, $attempts - 1))));
        $delay = random_int(max(1, (int) ceil($ceiling / 2)), $ceiling);
        $updated = DB::table('reporting_outbox')
            ->where('id', $event['id'])
            ->where('status', ReportingOutboxStatus::Claimed->value)
            ->where('claim_token', $event['claim_token'])
            ->update([
                'status' => ReportingOutboxStatus::Pending->value,
                'claim_token' => null,
                'claimed_until' => null,
                'available_at' => now('UTC')->addSeconds($delay),
                'last_failure_code' => $failureCode,
                'updated_at' => now('UTC'),
            ]);

        if ($updated > 0) {
            Log::warning('Reporting event deferred for retry.', [
                'event_id' => $event['event_id'],
                'event_type' => $event['event_type'],
                'attempt' => $attempts,
                'failure_code' => $failureCode,
                'retry_after_seconds' => $delay,
            ]);
        }

        return $updated > 0 ? 'retried' : 'stale';
    }

    /**
     * @param  array<string, mixed>  $event
     */
    private function fail(array $event, string $failureCode): bool
    {
        $updated = DB::table('reporting_outbox')
            ->where('id', $event['id'])
            ->where('status', ReportingOutboxStatus::Claimed->value)
            ->where('claim_token', $event['claim_token'])
            ->update([
                'status' => ReportingOutboxStatus::Failed->value,
                'claim_token' => null,
                'claimed_until' => null,
                'last_failure_code' => $failureCode,
                'updated_at' => now('UTC'),
            ]);

        if ($updated > 0) {
            Log::error('Reporting event moved to the failed state.', [
                'event_id' => $event['event_id'],
                'event_type' => $event['event_type'],
                'attempt' => $event['attempts'],
                'failure_code' => $failureCode,
            ]);
        }

        return $updated > 0;
    }

    private function isTransientSqlFailure(QueryException $exception): bool
    {
        $sqlState = (string) ($exception->errorInfo[0] ?? $exception->getCode());

        return str_starts_with($sqlState, '08')
            || str_starts_with($sqlState, 'HYT')
            || $sqlState === '40001';
    }

    private function assertProjectionReady(): void
    {
        $ready = DB::connection('reporting_writer')->table('reporting_metadata')
            ->where('metadata_key', 'schema_version')
            ->where('metadata_value', '1')
            ->exists();
        if (! $ready) {
            throw new \RuntimeException('Reporting projection schema is not ready.');
        }
    }
}
