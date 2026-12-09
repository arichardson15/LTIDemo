<?php

namespace App\Services;

use App\Contracts\GradingProvider;
use App\DTOs\Grading\GradingCircuitPermit;
use App\DTOs\Grading\GradingQuestionOutcome;
use App\Enums\GradingMethod;
use App\Enums\ReportingEventType;
use App\Enums\SubmissionStatus;
use App\Exceptions\PermanentGradingException;
use App\Models\QuestionGradingOutcome;
use App\Models\Result;
use App\Models\Submission;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class GradingService
{
    public function __construct(
        private readonly GradingConfigurationService $configuration,
        private readonly GradingProvider $gradingProvider,
        private readonly DemonstrationRubric $rubric,
        private readonly GradingQueueDispatcher $dispatcher,
        private readonly GradingTelemetry $telemetry,
        private readonly ReportingEventRecorder $reportingEvents,
        private readonly GradingTransportState $transportState,
        private readonly GradingDispatchOutboxState $dispatchOutbox,
        private readonly AssessmentCompletionOutboxRecorder $completionEvents,
    ) {}

    public function acquireProviderPermit(): GradingCircuitPermit
    {
        return $this->gradingProvider->acquirePermit();
    }

    public function cancelProviderPermit(GradingCircuitPermit $permit): void
    {
        $this->gradingProvider->cancelPermit($permit);
    }

    /**
     * @return array{state: string, failures: int, open_until: ?int}
     */
    public function providerCircuitSnapshot(): array
    {
        return $this->gradingProvider->circuitSnapshot();
    }

    /**
     * @return array{token: ?string, release_after: int, logical_attempt: ?int, cycle_attempt: ?int, stale_dispatch?: bool}
     */
    public function claim(
        int $submissionId,
        ?string $dispatchId = null,
        ?string $cycleId = null,
        ?string $transport = null,
        ?int $transportGeneration = null,
    ): array {
        return DB::transaction(function () use (
            $submissionId,
            $dispatchId,
            $cycleId,
            $transport,
            $transportGeneration,
        ): array {
            $state = $this->transportState->lockConfigured();
            $submission = Submission::query()
                ->whereKey($submissionId)
                ->lockForUpdate()
                ->first();

            if (
                $submission !== null
                && $dispatchId !== null
                && (
                    $submission->grading_dispatch_id !== $dispatchId
                    || $submission->grading_cycle_id !== $cycleId
                    || $submission->grading_transport !== $transport
                    || (int) $submission->grading_transport_generation !== $transportGeneration
                    || $state['transport'] !== $transport
                    || $state['generation'] !== $transportGeneration
                    || ($transport === 'sqs' && ! $this->dispatchOutbox->isCurrent(
                        $submissionId,
                        $dispatchId,
                        (string) $cycleId,
                        (int) $transportGeneration,
                    ))
                )
            ) {
                return [
                    'token' => null,
                    'release_after' => 0,
                    'logical_attempt' => null,
                    'cycle_attempt' => null,
                    'stale_dispatch' => true,
                ];
            }

            if ($submission === null || ! in_array(
                $submission->status,
                [SubmissionStatus::Submitted, SubmissionStatus::Grading],
                true,
            )) {
                return ['token' => null, 'release_after' => 0, 'logical_attempt' => null, 'cycle_attempt' => null];
            }

            $now = now();
            if (
                $submission->status === SubmissionStatus::Grading
                && $submission->grading_claim_token !== null
                && $submission->grading_claimed_at !== null
            ) {
                $leaseExpires = $submission->grading_claimed_at
                    ->copy()
                    ->addSeconds((int) config('grading.lease_seconds', 60));
                $secondsRemaining = $leaseExpires->getTimestamp() - $now->getTimestamp();

                if ($secondsRemaining > 0) {
                    return [
                        'token' => null,
                        'release_after' => $secondsRemaining,
                        'logical_attempt' => null,
                        'cycle_attempt' => null,
                    ];
                }
            }

            $token = (string) Str::uuid();
            if (
                $submission->grading_algorithm_version === null
                || $submission->grading_rubric_version === null
                || $submission->grading_rubric_snapshot === null
            ) {
                try {
                    $submission->forceFill($this->configuration->snapshot());
                } catch (PermanentGradingException $exception) {
                    $logicalAttempt = (int) $submission->grading_attempts + 1;
                    $submission->forceFill([
                        'status' => SubmissionStatus::Grading,
                        'grading_claim_token' => $token,
                        'grading_claimed_at' => $now,
                        'grading_attempts' => $logicalAttempt,
                        'grading_cycle_attempts' => (int) $submission->grading_cycle_attempts + 1,
                    ])->save();
                    $submission->forceFill([
                        'status' => SubmissionStatus::GradingFailed,
                        'grading_claim_token' => null,
                        'grading_claimed_at' => null,
                        'grading_failure_code' => $exception->failureCode,
                    ])->save();
                    $this->telemetry->record(
                        $submissionId,
                        'permanent_failure',
                        $logicalAttempt,
                        failureCode: $exception->failureCode,
                    );
                    $this->reportingEvents->submission(
                        $submission,
                        ReportingEventType::GradingFailed,
                        [
                            'failure_code' => $exception->failureCode,
                            'logical_attempt' => $logicalAttempt,
                        ],
                    );
                    $this->dispatchOutbox->markProcessed(
                        $submissionId,
                        $dispatchId,
                        $cycleId,
                        $exception->failureCode,
                    );

                    return ['token' => null, 'release_after' => 0, 'logical_attempt' => null, 'cycle_attempt' => null];
                }
            }

            if (
                (int) $submission->grading_cycle_attempts
                >= (int) config('grading.max_logical_attempts', 5)
            ) {
                $submission->forceFill([
                    'status' => SubmissionStatus::Grading,
                    'grading_claim_token' => $token,
                    'grading_claimed_at' => $now,
                ])->save();
                $submission->forceFill([
                    'status' => SubmissionStatus::GradingFailed,
                    'grading_claim_token' => null,
                    'grading_claimed_at' => null,
                    'grading_failure_code' => 'grading_attempts_exhausted',
                ])->save();

                Log::warning('Submission grading failed.', [
                    'submission_id' => $submissionId,
                    'dispatch_id' => $dispatchId,
                    'grading_cycle_id' => $cycleId,
                    'grading_attempt' => $submission->grading_attempts,
                    'failure_code' => 'grading_attempts_exhausted',
                ]);
                $this->telemetry->record(
                    $submissionId,
                    'permanent_failure',
                    (int) $submission->grading_attempts,
                    failureCode: 'grading_attempts_exhausted',
                );
                $this->reportingEvents->submission(
                    $submission,
                    ReportingEventType::GradingFailed,
                    [
                        'failure_code' => 'grading_attempts_exhausted',
                        'logical_attempt' => (int) $submission->grading_attempts,
                    ],
                );
                $this->dispatchOutbox->markProcessed(
                    $submissionId,
                    $dispatchId,
                    $cycleId,
                    'grading_attempts_exhausted',
                );

                return ['token' => null, 'release_after' => 0, 'logical_attempt' => null, 'cycle_attempt' => null];
            }

            $logicalAttempt = (int) $submission->grading_attempts + 1;
            $cycleAttempt = (int) $submission->grading_cycle_attempts + 1;
            $submission->forceFill([
                'status' => SubmissionStatus::Grading,
                'grading_claim_token' => $token,
                'grading_claimed_at' => $now,
                'grading_attempts' => $logicalAttempt,
                'grading_cycle_attempts' => $cycleAttempt,
            ])->save();
            $this->reportingEvents->submission(
                $submission,
                ReportingEventType::GradingStarted,
                ['logical_attempt' => $logicalAttempt],
            );
            $this->telemetry->record($submissionId, 'claim_acquired', $logicalAttempt);

            return [
                'token' => $token,
                'release_after' => 0,
                'logical_attempt' => $logicalAttempt,
                'cycle_attempt' => $cycleAttempt,
            ];
        }, 3);
    }

    public function grade(
        int $submissionId,
        string $claimToken,
        ?GradingCircuitPermit $permit = null,
        ?string $dispatchId = null,
        ?string $cycleId = null,
    ): void {
        $submission = Submission::query()
            ->with(['assessmentVersion.questions.options', 'answers'])
            ->find($submissionId);

        if ($submission === null) {
            throw new PermanentGradingException('grading_data_invalid');
        }

        if ($submission->grading_algorithm_version !== 'multiple-choice-v1') {
            throw new PermanentGradingException('grading_policy_unavailable');
        }

        $permit ??= $this->gradingProvider->acquirePermit();
        if (! $permit->allowed) {
            throw new \RuntimeException('The external grading service circuit is open.');
        }
        $calculation = $this->gradingProvider->calculate($submission, $permit);
        $snapshot = $submission->grading_rubric_snapshot;
        if (! is_array($snapshot)) {
            throw new PermanentGradingException('grading_policy_unavailable');
        }

        $proficiency = $calculation->hasFreeText
            ? null
            : $this->rubric->proficiencyLevel(
                $calculation->score,
                $calculation->maxScore,
                $snapshot,
            );

        $resultCreated = DB::transaction(function () use (
            $submissionId,
            $claimToken,
            $calculation,
            $submission,
            $snapshot,
            $proficiency,
            $dispatchId,
            $cycleId,
        ): bool {
            $lockedSubmission = Submission::query()
                ->whereKey($submissionId)
                ->lockForUpdate()
                ->first();

            if (
                $lockedSubmission === null
                || $lockedSubmission->status !== SubmissionStatus::Grading
                || ! is_string($lockedSubmission->grading_claim_token)
                || ! hash_equals($lockedSubmission->grading_claim_token, $claimToken)
            ) {
                return false;
            }

            if (QuestionGradingOutcome::query()->where('submission_id', $submissionId)->exists()) {
                throw new PermanentGradingException('grading_data_invalid');
            }

            $outcomeRows = array_map(
                fn (GradingQuestionOutcome $outcome): array => [
                    'submission_id' => $submissionId,
                    'assessment_version_id' => $submission->assessment_version_id,
                    'question_id' => $outcome->questionId,
                    'status' => $outcome->status,
                    'score' => $outcome->score,
                    'max_score' => $outcome->maxScore,
                    'is_correct' => $outcome->isCorrect,
                    'revision' => 1,
                    'algorithm_version' => $lockedSubmission->grading_algorithm_version,
                    'rubric_version' => $lockedSubmission->grading_rubric_version,
                    'graded_by' => null,
                    'graded_at' => $outcome->status === 'automated' ? now() : null,
                    'created_at' => now(),
                ],
                $calculation->outcomes,
            );
            QuestionGradingOutcome::query()->insert($outcomeRows);

            $result = null;
            if (! $calculation->hasFreeText) {
                $revision = (int) Result::query()
                    ->where('submission_id', $submissionId)
                    ->max('revision') + 1;
                $result = Result::query()->create([
                    'submission_id' => $submissionId,
                    'revision' => $revision,
                    'score' => $calculation->score,
                    'max_score' => $calculation->maxScore,
                    'proficiency_level' => $proficiency,
                    'grading_method' => GradingMethod::Automated,
                    'grading_version' => $lockedSubmission->grading_rubric_version,
                    'algorithm_version' => $lockedSubmission->grading_algorithm_version,
                    'rubric_definition' => $snapshot,
                    'graded_by' => null,
                    'graded_at' => now(),
                ]);
            }

            $lockedSubmission->forceFill([
                'status' => $calculation->hasFreeText
                    ? SubmissionStatus::AwaitingReview
                    : SubmissionStatus::Graded,
                'grading_claim_token' => null,
                'grading_claimed_at' => null,
                'grading_failure_code' => null,
            ])->save();
            $this->reportingEvents->submission(
                $lockedSubmission,
                $calculation->hasFreeText
                    ? ReportingEventType::GradingAwaitingReview
                    : ReportingEventType::ResultRevisionCreated,
                ['logical_attempt' => (int) $lockedSubmission->grading_attempts],
                $result,
            );
            $this->dispatchOutbox->markProcessed($submissionId, $dispatchId, $cycleId);
            if ($result !== null && $lockedSubmission->status === SubmissionStatus::Graded) {
                $this->completionEvents->record($lockedSubmission, $result, 'automated');
            }
            $this->telemetry->record(
                $submissionId,
                'grading_completed',
                (int) $lockedSubmission->grading_attempts,
                outcome: $calculation->hasFreeText ? 'awaiting_review' : 'graded',
            );

            return true;
        }, 3);

        if ($resultCreated) {
            Log::info('Submission grading completed.', [
                'submission_id' => $submissionId,
                'dispatch_id' => $dispatchId,
                'grading_cycle_id' => $cycleId,
                'grading_attempt' => $submission->grading_attempts,
                'outcome' => $calculation->hasFreeText ? 'awaiting_review' : 'graded',
            ]);
        }
    }

    public function releaseForRetry(int $submissionId, string $claimToken): void
    {
        DB::transaction(function () use ($submissionId, $claimToken): void {
            $submission = Submission::query()->whereKey($submissionId)->lockForUpdate()->first();
            if (
                $submission !== null
                && $submission->status === SubmissionStatus::Grading
                && is_string($submission->grading_claim_token)
                && hash_equals($submission->grading_claim_token, $claimToken)
            ) {
                $submission->forceFill([
                    'status' => SubmissionStatus::Submitted,
                    'grading_claim_token' => null,
                    'grading_claimed_at' => null,
                ])->save();
                $this->reportingEvents->submission(
                    $submission,
                    ReportingEventType::GradingAttemptFailed,
                    [
                        'failure_classification' => 'transient',
                        'logical_attempt' => (int) $submission->grading_attempts,
                    ],
                );
                $this->telemetry->record(
                    $submissionId,
                    'retryable_failure',
                    (int) $submission->grading_attempts,
                );
            }
        }, 3);
    }

    public function markFailedIfCurrentOwner(
        int $submissionId,
        ?string $claimToken,
        string $failureCode,
        ?string $dispatchId = null,
        ?string $cycleId = null,
    ): bool {
        if ($claimToken === null) {
            return false;
        }
        if (! in_array($failureCode, [
            'grading_policy_unavailable',
            'grading_data_invalid',
            'grading_attempts_exhausted',
            'grading_service_auth_failed',
            'grading_service_rejected_request',
            'grading_service_invalid_response',
            'grading_request_too_large',
        ], true)) {
            $failureCode = 'grading_internal_failure';
        }

        return DB::transaction(function () use (
            $submissionId,
            $claimToken,
            $failureCode,
            $dispatchId,
            $cycleId,
        ): bool {
            $submission = Submission::query()->whereKey($submissionId)->lockForUpdate()->first();
            if (
                $submission === null
                || ! in_array($submission->status, [SubmissionStatus::Grading, SubmissionStatus::Submitted], true)
                || ! is_string($submission->grading_claim_token)
                || ! hash_equals($submission->grading_claim_token, $claimToken)
            ) {
                return false;
            }

            $submission->forceFill([
                'status' => SubmissionStatus::GradingFailed,
                'grading_claim_token' => null,
                'grading_claimed_at' => null,
                'grading_failure_code' => $failureCode,
            ])->save();
            $this->reportingEvents->submission(
                $submission,
                ReportingEventType::GradingFailed,
                [
                    'failure_code' => $failureCode,
                    'logical_attempt' => (int) $submission->grading_attempts,
                ],
            );
            $this->telemetry->record(
                $submissionId,
                'permanent_failure',
                (int) $submission->grading_attempts,
                failureCode: $failureCode,
            );
            $this->dispatchOutbox->markProcessed(
                $submissionId,
                $dispatchId,
                $cycleId,
                $failureCode,
            );

            Log::warning('Submission grading failed.', [
                'submission_id' => $submissionId,
                'dispatch_id' => $dispatchId,
                'grading_cycle_id' => $cycleId,
                'grading_attempt' => $submission->grading_attempts,
                'failure_code' => $failureCode,
            ]);

            return true;
        }, 3);
    }

    public function retryFailedSubmission(int $submissionId): bool
    {
        return DB::transaction(function () use ($submissionId): bool {
            $this->dispatcher->lockConfiguredTransport();
            $submission = Submission::query()->whereKey($submissionId)->lockForUpdate()->first();
            if ($submission === null || $submission->status !== SubmissionStatus::GradingFailed) {
                return false;
            }

            if (
                $submission->grading_algorithm_version === null
                || $submission->grading_rubric_version === null
                || $submission->grading_rubric_snapshot === null
            ) {
                $submission->forceFill($this->configuration->snapshot());
            }

            $previousFailureCode = $submission->grading_failure_code;
            $submission->forceFill([
                'status' => SubmissionStatus::Submitted,
                'grading_claim_token' => null,
                'grading_claimed_at' => null,
                'grading_failure_code' => null,
                'grading_last_dispatched_at' => now(),
                'grading_attempts' => 0,
                'grading_cycle_attempts' => 0,
                'grading_recovery_attempts' => 0,
                'grading_cycle_id' => (string) Str::uuid(),
                'grading_dispatch_id' => null,
                'grading_dispatch_generation' => 0,
            ])->save();
            $this->dispatcher->dispatch($submission);
            $this->reportingEvents->submission(
                $submission,
                ReportingEventType::GradingRetried,
                ['previous_failure_code' => $previousFailureCode],
            );

            return true;
        }, 3);
    }

    /**
     * @return array{recovered: int, skipped: int, exhausted: int}
     */
    public function recover(int $limit): array
    {
        $cooldown = now()->subSeconds((int) config('grading.recovery_after_seconds', 300));
        $leaseCutoff = now()->subSeconds((int) config('grading.lease_seconds', 60));
        $submissionIds = Submission::query()
            ->where(function ($query) use ($cooldown, $leaseCutoff): void {
                $query->where(function ($submitted) use ($cooldown): void {
                    $submitted->where('status', SubmissionStatus::Submitted)
                        ->where(function ($dispatch) use ($cooldown): void {
                            $dispatch->whereNull('grading_last_dispatched_at')
                                ->orWhere('grading_last_dispatched_at', '<=', $cooldown);
                        });
                })->orWhere(function ($grading) use ($cooldown, $leaseCutoff): void {
                    $grading->where('status', SubmissionStatus::Grading)
                        ->where(function ($claim) use ($leaseCutoff): void {
                            $claim->whereNull('grading_claimed_at')
                                ->orWhere('grading_claimed_at', '<=', $leaseCutoff);
                        })
                        ->where(function ($dispatch) use ($cooldown): void {
                            $dispatch->whereNull('grading_last_dispatched_at')
                                ->orWhere('grading_last_dispatched_at', '<=', $cooldown);
                        });
                });
            })
            ->orderBy('id')
            ->limit($limit)
            ->pluck('id');

        $recovered = 0;
        $skipped = 0;
        $exhausted = 0;
        foreach ($submissionIds as $submissionId) {
            $result = DB::transaction(function () use ($submissionId, $cooldown, $leaseCutoff): string {
                $transport = $this->dispatcher->lockConfiguredTransport();
                $submission = Submission::query()->whereKey($submissionId)->lockForUpdate()->first();
                if ($submission === null) {
                    return 'skipped';
                }

                $isSubmittedReady = $submission->status === SubmissionStatus::Submitted
                    && ($submission->grading_last_dispatched_at === null
                        || $submission->grading_last_dispatched_at->lessThanOrEqualTo($cooldown));
                $isExpiredClaim = $submission->status === SubmissionStatus::Grading
                    && ($submission->grading_claimed_at === null
                        || $submission->grading_claimed_at->lessThanOrEqualTo($leaseCutoff))
                    && ($submission->grading_last_dispatched_at === null
                        || $submission->grading_last_dispatched_at->lessThanOrEqualTo($cooldown));

                if (! $isSubmittedReady && ! $isExpiredClaim) {
                    return 'skipped';
                }

                if ($transport['transport'] === 'database') {
                    $queueConfig = config('queue.connections.database');
                    $queueConnection = (string) ($queueConfig['connection'] ?? DB::getDefaultConnection());
                    $queueTable = (string) ($queueConfig['table'] ?? 'jobs');
                    if (
                        $submission->grading_job_id !== null
                        && DB::connection($queueConnection)->table($queueTable)
                            ->where('id', $submission->grading_job_id)
                            ->exists()
                    ) {
                        return 'skipped';
                    }
                } elseif ($submission->grading_dispatch_id !== null) {
                    $outbox = DB::table('grading_dispatch_outbox')
                        ->where('dispatch_id', $submission->grading_dispatch_id)
                        ->where('submission_id', $submission->id)
                        ->where('grading_cycle_id', $submission->grading_cycle_id)
                        ->first();
                    if ($outbox !== null && in_array($outbox->status, [
                        'pending',
                        'claimed',
                        'published',
                        'failed',
                    ], true)) {
                        return 'skipped';
                    }
                }

                if (
                    (int) $submission->grading_recovery_attempts
                    >= (int) config('grading.max_recovery_dispatches', 10)
                ) {
                    $token = (string) Str::uuid();
                    $submission->forceFill([
                        'status' => SubmissionStatus::Grading,
                        'grading_claim_token' => $token,
                        'grading_claimed_at' => now(),
                    ])->save();
                    $submission->forceFill([
                        'status' => SubmissionStatus::GradingFailed,
                        'grading_claim_token' => null,
                        'grading_claimed_at' => null,
                        'grading_failure_code' => 'grading_recovery_exhausted',
                    ])->save();
                    $this->telemetry->record(
                        (int) $submission->id,
                        'recovery_exhausted',
                        (int) $submission->grading_attempts,
                        failureCode: 'grading_recovery_exhausted',
                    );
                    $this->reportingEvents->submission(
                        $submission,
                        ReportingEventType::GradingRecoveryExhausted,
                        ['failure_code' => 'grading_recovery_exhausted'],
                    );
                    $this->dispatchOutbox->markProcessed(
                        (int) $submission->id,
                        is_string($submission->grading_dispatch_id) ? $submission->grading_dispatch_id : null,
                        is_string($submission->grading_cycle_id) ? $submission->grading_cycle_id : null,
                        'grading_recovery_exhausted',
                    );
                    Log::warning('Submission grading recovery budget exhausted.', [
                        'submission_id' => $submission->id,
                        'recovery_attempts' => $submission->grading_recovery_attempts,
                        'failure_code' => 'grading_recovery_exhausted',
                    ]);

                    return 'exhausted';
                }

                if (
                    $submission->grading_algorithm_version === null
                    || $submission->grading_rubric_version === null
                    || $submission->grading_rubric_snapshot === null
                ) {
                    $submission->forceFill($this->configuration->snapshot());
                }

                $submission->forceFill(['grading_last_dispatched_at' => now()])->save();
                $this->dispatcher->dispatch($submission);
                $submission->increment('grading_recovery_attempts');
                $this->telemetry->record(
                    (int) $submission->id,
                    'recovery_dispatched',
                    (int) $submission->grading_attempts,
                );
                $this->reportingEvents->submission(
                    $submission,
                    ReportingEventType::GradingRecoveryDispatched,
                    ['recovery_attempt' => (int) $submission->grading_recovery_attempts],
                );
                Log::info('Submission grading work recovered.', [
                    'submission_id' => $submission->id,
                    'logical_attempt' => $submission->grading_attempts,
                    'recovery_attempt' => (int) $submission->grading_recovery_attempts + 1,
                ]);

                return 'recovered';
            }, 3);

            if ($result === 'recovered') {
                $recovered++;
            } elseif ($result === 'exhausted') {
                $exhausted++;
            } else {
                $skipped++;
            }
        }

        return ['recovered' => $recovered, 'skipped' => $skipped, 'exhausted' => $exhausted];
    }
}
