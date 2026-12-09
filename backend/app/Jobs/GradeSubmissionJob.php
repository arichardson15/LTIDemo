<?php

namespace App\Jobs;

use App\Exceptions\PermanentGradingException;
use App\Models\Submission;
use App\Observability\EmfMetricEmitter;
use App\Services\GradingDispatchOutboxState;
use App\Services\GradingFaultInjector;
use App\Services\GradingService;
use App\Services\GradingTelemetry;
use App\Services\GradingTransportState;
use App\Support\CorrelationContext;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Throwable;

class GradeSubmissionJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries;

    private ?string $claimToken = null;

    public function __construct(
        public readonly int $submissionId,
        public readonly ?string $dispatchId = null,
        public readonly ?string $cycleId = null,
        public readonly string $transport = 'database',
        public readonly int $transportGeneration = 1,
        public readonly int $schemaVersion = 1,
        public readonly ?string $correlationId = null,
    ) {
        $this->tries = $transport === 'sqs'
            ? 0
            : (int) config('grading.max_queue_delivery_attempts', 15);
    }

    /**
     * @return list<int>
     */
    public function backoff(): array
    {
        $base = max(1, (int) config('grading.retry_backoff_base_seconds', 5));
        $cap = max($base, (int) config('grading.retry_backoff_cap_seconds', 120));

        return array_map(function (int $attempt) use ($base, $cap): int {
            $ceiling = min($cap, $base * (2 ** min($attempt, 16)));

            return random_int(max(1, intdiv($ceiling, 2)), $ceiling);
        }, range(0, max(0, $this->tries - 2)));
    }

    public function handle(
        GradingService $service,
        GradingTelemetry $telemetry,
        GradingFaultInjector $faultInjector,
        ?EmfMetricEmitter $metrics = null,
        ?GradingTransportState $transportState = null,
    ): void {
        CorrelationContext::set($this->correlationId);
        try {
            $this->process(
                $service,
                $telemetry,
                $faultInjector,
                $metrics ?? app(EmfMetricEmitter::class),
                $transportState,
            );
        } finally {
            CorrelationContext::clear();
        }
    }

    private function process(
        GradingService $service,
        GradingTelemetry $telemetry,
        GradingFaultInjector $faultInjector,
        EmfMetricEmitter $metrics,
        ?GradingTransportState $transportState = null,
    ): void {
        if ($this->schemaVersion !== 1) {
            Log::error('Grading SQS message schema is unsupported.', [
                'submission_id' => $this->submissionId,
                'schema_version' => $this->schemaVersion,
            ]);
            throw new \RuntimeException('The grading message schema version is unsupported.');
        }

        $message = $this->dispatchEnvelope($transportState ?? app(GradingTransportState::class));
        if ($message === null) {
            $telemetry->record($this->submissionId, 'stale_dispatch', queueDeliveryAttempt: $this->attempts());
            Log::info('Stale grading delivery was acknowledged.', [
                'submission_id' => $this->submissionId,
                'dispatch_id' => $this->dispatchId,
                'grading_cycle_id' => $this->cycleId,
                'transport_generation' => $this->transportGeneration,
            ]);

            return;
        }

        $deliveryAttempt = $this->attempts();
        $telemetry->record($this->submissionId, 'job_delivered', queueDeliveryAttempt: $deliveryAttempt);
        $permit = $service->acquireProviderPermit();
        if ($permit->allowed && $permit->state === 'half_open') {
            $faultInjector->trigger('after_circuit_probe', $this->submissionId, $deliveryAttempt);
        }
        if (! $permit->allowed) {
            $telemetry->record(
                $this->submissionId,
                'circuit_short_circuit',
                queueDeliveryAttempt: $deliveryAttempt,
                outcome: $permit->state,
            );
            $releaseAfter = min(
                max(1, $permit->retryAfterSeconds),
                max(1, (int) config('grading.circuit_breaker.max_release_seconds', 60)),
            );
            $this->release($releaseAfter);

            return;
        }

        $claim = $service->claim(
            $this->submissionId,
            $message['dispatch_id'],
            $message['cycle_id'],
            $message['transport'],
            $message['transport_generation'],
        );
        if ($claim['release_after'] > 0) {
            $service->cancelProviderPermit($permit);
            $telemetry->record(
                $this->submissionId,
                'duplicate_delivery',
                queueDeliveryAttempt: $deliveryAttempt,
            );
            Log::info('Duplicate grading delivery acknowledged while a current claim is active.', [
                'submission_id' => $this->submissionId,
                'dispatch_id' => $message['dispatch_id'],
                'queue_delivery_attempt' => $deliveryAttempt,
            ]);

            return;
        }
        if ($claim['stale_dispatch'] ?? false) {
            $service->cancelProviderPermit($permit);
            $telemetry->record(
                $this->submissionId,
                'stale_dispatch',
                queueDeliveryAttempt: $deliveryAttempt,
            );

            return;
        }
        if ($claim['token'] === null) {
            $service->cancelProviderPermit($permit);

            return;
        }

        $this->claimToken = $claim['token'];
        $logicalAttempt = $claim['logical_attempt'];
        $cycleAttempt = $claim['cycle_attempt'];
        try {
            $faultInjector->trigger('after_claim', $this->submissionId, $deliveryAttempt, $logicalAttempt);
            $faultInjector->trigger('transient_failure', $this->submissionId, $deliveryAttempt, $logicalAttempt);
            $faultInjector->trigger('permanent_failure', $this->submissionId, $deliveryAttempt, $logicalAttempt);
            $service->grade(
                $this->submissionId,
                $this->claimToken,
                $permit,
                $message['dispatch_id'],
                $message['cycle_id'],
            );
            $metrics->emit('grading_completion', [
                'Environment' => (string) env('APP_ENV', 'unknown'),
                'Service' => (string) env('OBSERVABILITY_SERVICE', 'grading-worker'),
                'Transport' => $message['transport'],
                'Outcome' => 'success',
            ], [
                'LogicalGradingCompletionCount' => ['unit' => 'Count', 'value' => 1],
            ]);
            $faultInjector->trigger(
                'after_result_commit_before_ack',
                $this->submissionId,
                $deliveryAttempt,
                $logicalAttempt,
            );
        } catch (PermanentGradingException $exception) {
            $service->cancelProviderPermit($permit);
            $service->markFailedIfCurrentOwner(
                $this->submissionId,
                $this->claimToken,
                $exception->failureCode,
                $message['dispatch_id'],
                $message['cycle_id'],
            );
            $this->fail($exception);
        } catch (Throwable $exception) {
            if ($cycleAttempt >= (int) config('grading.max_logical_attempts', 5)) {
                $service->markFailedIfCurrentOwner(
                    $this->submissionId,
                    $this->claimToken,
                    'grading_attempts_exhausted',
                    $message['dispatch_id'],
                    $message['cycle_id'],
                );
            } else {
                try {
                    $service->releaseForRetry($this->submissionId, $this->claimToken);
                    Log::warning('A grading attempt will be retried.', [
                        'submission_id' => $this->submissionId,
                        'dispatch_id' => $message['dispatch_id'],
                        'logical_attempt' => $logicalAttempt,
                        'queue_delivery_attempt' => $deliveryAttempt,
                        'failure_type' => $exception::class,
                    ]);
                } catch (Throwable $releaseException) {
                    Log::error('Could not release a grading claim after a retryable failure.', [
                        'submission_id' => $this->submissionId,
                        'dispatch_id' => $message['dispatch_id'],
                        'failure_type' => $releaseException::class,
                    ]);
                    report($releaseException);
                }
            }

            throw $exception;
        }
    }

    public function failed(?Throwable $exception): void
    {
        Log::error('Grading queue delivery was recorded as failed.', [
            'submission_id' => $this->submissionId,
            'dispatch_id' => $this->dispatchId,
            'grading_cycle_id' => $this->cycleId,
            'failure_type' => $exception === null ? null : $exception::class,
        ]);
    }

    /**
     * @return array{dispatch_id: ?string, cycle_id: ?string, transport: string, transport_generation: int}|null
     */
    private function dispatchEnvelope(GradingTransportState $transportState): ?array
    {
        $submission = Submission::query()->find($this->submissionId);
        if ($submission === null) {
            return null;
        }

        if ($this->dispatchId === null && $this->cycleId === null && $this->job === null) {
            return [
                'dispatch_id' => is_string($submission->grading_dispatch_id)
                    ? $submission->grading_dispatch_id
                    : null,
                'cycle_id' => is_string($submission->grading_cycle_id)
                    ? $submission->grading_cycle_id
                    : null,
                'transport' => (string) ($submission->grading_transport ?? 'database'),
                'transport_generation' => (int) ($submission->grading_transport_generation ?? 1),
            ];
        }

        if ($this->dispatchId === null && $this->cycleId === null) {
            $state = $transportState->current();
            if (
                $state['transport'] === 'database'
                && $submission->grading_cycle_id === null
                && $submission->grading_dispatch_id === null
                && $submission->grading_job_id !== null
                && (string) $submission->grading_job_id === (string) $this->getJobId()
            ) {
                return [
                    'dispatch_id' => null,
                    'cycle_id' => null,
                    'transport' => 'database',
                    'transport_generation' => $state['generation'],
                ];
            }

            return null;
        }

        if (
            $this->dispatchId === null
            || $this->cycleId === null
            || ! $transportState->matches($this->transport, $this->transportGeneration)
        ) {
            return null;
        }

        if (
            $submission->grading_dispatch_id !== $this->dispatchId
            || $submission->grading_cycle_id !== $this->cycleId
            || $submission->grading_transport !== $this->transport
            || (int) $submission->grading_transport_generation !== $this->transportGeneration
        ) {
            return null;
        }

        if (
            $this->transport === 'sqs'
            && ! app(GradingDispatchOutboxState::class)->isCurrent(
                $this->submissionId,
                $this->dispatchId,
                $this->cycleId,
                $this->transportGeneration,
            )
        ) {
            return null;
        }

        return [
            'dispatch_id' => $this->dispatchId,
            'cycle_id' => $this->cycleId,
            'transport' => $this->transport,
            'transport_generation' => $this->transportGeneration,
        ];
    }
}
