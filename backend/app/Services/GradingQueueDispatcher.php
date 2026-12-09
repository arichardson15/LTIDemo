<?php

namespace App\Services;

use App\DTOs\Grading\GradingDispatchReceipt;
use App\Jobs\GradeSubmissionJob;
use App\Models\Submission;
use App\Support\CorrelationContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use LogicException;

class GradingQueueDispatcher
{
    public function __construct(
        private readonly GradingTransportState $transportState,
    ) {}

    /**
     * @return array{transport: string, generation: int}
     */
    public function lockConfiguredTransport(): array
    {
        return $this->transportState->lockConfigured();
    }

    public function dispatch(Submission $submission): GradingDispatchReceipt
    {
        if (DB::transactionLevel() < 1) {
            throw new LogicException('Grading dispatches must be recorded in the authoritative transaction.');
        }

        $state = $this->transportState->lockConfigured();
        $transport = $state['transport'];
        $transportGeneration = $state['generation'];
        $dispatchId = (string) Str::uuid();
        $cycleId = is_string($submission->grading_cycle_id)
            ? $submission->grading_cycle_id
            : (string) Str::uuid();
        $dispatchGeneration = (int) $submission->grading_dispatch_generation + 1;
        $databaseQueueId = null;

        $submission->forceFill([
            'grading_cycle_id' => $cycleId,
            'grading_dispatch_id' => $dispatchId,
            'grading_dispatch_generation' => $dispatchGeneration,
            'grading_transport' => $transport,
            'grading_transport_generation' => $transportGeneration,
            'grading_job_id' => null,
        ])->save();

        if ($transport === 'database') {
            $databaseQueue = config('queue.connections.database');
            $defaultQueue = config('queue.connections.'.(string) config('queue.default'));
            $databaseConnection = $databaseQueue['connection'] ?? DB::getDefaultConnection();
            $workerTimeout = (int) config('grading.worker_timeout', 45);
            $leaseSeconds = (int) config('grading.lease_seconds', 60);
            $retryAfter = (int) ($databaseQueue['retry_after'] ?? 0);

            if (
                ($databaseQueue['driver'] ?? null) !== 'database'
                || ($defaultQueue['driver'] ?? null) !== 'database'
                || ($databaseQueue['after_commit'] ?? false) !== false
                || $databaseConnection !== DB::connection()->getName()
                || $workerTimeout < 1
                || $workerTimeout >= $leaseSeconds
                || $leaseSeconds >= $retryAfter
            ) {
                throw new LogicException(
                    'Database grading requires an immediate queue on the active transaction connection and worker timeout < claim lease < queue retry_after.',
                );
            }

            $jobId = Queue::connection('database')->pushOn(
                (string) config('grading.queue', 'grading'),
                new GradeSubmissionJob(
                    (int) $submission->getKey(),
                    $dispatchId,
                    $cycleId,
                    'database',
                    $transportGeneration,
                    1,
                    CorrelationContext::current(),
                ),
            );

            if (! is_numeric($jobId)) {
                throw new LogicException('The database queue did not return a job identifier for grading dispatch.');
            }

            $databaseQueueId = (int) $jobId;
            $submission->forceFill(['grading_job_id' => $databaseQueueId])->save();
        } elseif ($transport === 'sqs') {
            $payload = [
                'event_id' => $dispatchId,
                'event_type' => 'grading.requested',
                'schema_version' => 1,
                'submission_id' => (int) $submission->getKey(),
                'grading_cycle_id' => $cycleId,
                'dispatch_generation' => $dispatchGeneration,
                'transport_generation' => $transportGeneration,
            ];
            DB::table('grading_dispatch_outbox')->insert([
                'dispatch_id' => $dispatchId,
                'submission_id' => (int) $submission->getKey(),
                'grading_cycle_id' => $cycleId,
                'dispatch_generation' => $dispatchGeneration,
                'transport_generation' => $transportGeneration,
                'event_type' => 'grading.requested',
                'schema_version' => 1,
                'source_key' => implode(':', [
                    'grading-dispatch',
                    $submission->getKey(),
                    $cycleId,
                    $dispatchGeneration,
                ]),
                'correlation_id' => CorrelationContext::current(),
                'payload' => json_encode($payload, JSON_THROW_ON_ERROR),
                'status' => 'pending',
                'attempts' => 0,
                'retry_attempts' => 0,
                'manual_retries' => 0,
                'available_at' => now('UTC'),
                'created_at' => now('UTC'),
                'updated_at' => now('UTC'),
            ]);
        } else {
            throw new LogicException('The configured grading transport is unsupported.');
        }

        return new GradingDispatchReceipt(
            $dispatchId,
            $cycleId,
            $transport,
            $transportGeneration,
            $dispatchGeneration,
            $databaseQueueId,
        );
    }
}
