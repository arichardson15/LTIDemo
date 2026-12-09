<?php

namespace Tests\Feature;

use App\Enums\AssessmentStatus;
use App\Enums\AssessmentVersionStatus;
use App\Enums\QuestionType;
use App\Enums\SubmissionStatus;
use App\Jobs\GradeSubmissionJob;
use App\Models\Answer;
use App\Models\Assessment;
use App\Models\AssessmentVersion;
use App\Models\Question;
use App\Models\QuestionGradingOutcome;
use App\Models\QuestionOption;
use App\Models\Result;
use App\Models\Submission;
use App\Providers\AppServiceProvider;
use App\Services\AutomatedGradingService;
use App\Services\DemonstrationRubric;
use App\Services\GradingFaultInjector;
use App\Services\GradingService;
use App\Services\GradingTelemetry;
use App\Services\SqsOutboxPublisher;
use App\Services\StudentAssessmentService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class GradingPipelineTest extends TestCase
{
    use RefreshDatabase;

    public function test_external_provider_matches_local_outcomes_and_keeps_mixed_results_pending(): void
    {
        [$localSubmission] = $this->automatedSubmission(includeFreeText: true);
        app(StudentAssessmentService::class)->submit(
            (int) $localSubmission->id,
            (int) $localSubmission->student_id,
        );
        (new GradeSubmissionJob((int) $localSubmission->id))->handle(
            app(GradingService::class),
            app(GradingTelemetry::class),
            app(GradingFaultInjector::class),
        );
        $localOutcomes = DB::table('question_grading_outcomes')
            ->where('submission_id', $localSubmission->id)
            ->orderBy('question_id')
            ->get(['question_id', 'status', 'score', 'max_score', 'is_correct'])
            ->toArray();

        [$externalSubmission] = $this->automatedSubmission(includeFreeText: true);
        app(StudentAssessmentService::class)->submit(
            (int) $externalSubmission->id,
            (int) $externalSubmission->student_id,
        );
        $externalSubmission = $externalSubmission->fresh()->load([
            'assessmentVersion.questions.options',
            'answers',
        ]);
        $localCalculation = app(AutomatedGradingService::class)->calculate($externalSubmission);
        config([
            'grading.provider' => 'http',
            'grading.external.base_url' => 'http://grading-service:8080',
            'grading.external.bearer_token' => 'test-only-token',
        ]);
        Cache::store('database')->forget('grading:external-circuit:v1');
        Http::fake(function (HttpRequest $request) use ($localCalculation) {
            $data = $request->data();
            $questions = collect($data['questions'])->keyBy('questionId');
            $outcomes = array_map(
                fn (array $outcome): array => [
                    'questionId' => $outcome['question_id'],
                    'questionType' => $questions[$outcome['question_id']]['type'],
                    'status' => $outcome['status'],
                    'score' => $outcome['score'],
                    'maxScore' => $outcome['max_score'],
                    'isCorrect' => $outcome['is_correct'],
                ],
                $localCalculation['outcomes'],
            );
            $this->assertArrayNotHasKey('response_text', $data);
            $this->assertArrayNotHasKey('grading_guide', $data);

            return Http::response([
                'gradingRequestId' => $data['gradingRequestId'],
                'algorithmVersion' => $data['algorithmVersion'],
                'requiresManualReview' => $localCalculation['has_free_text'],
                'earnedPoints' => $localCalculation['score'],
                'availablePoints' => $localCalculation['max_score'],
                'outcomes' => $outcomes,
            ]);
        });

        (new GradeSubmissionJob((int) $externalSubmission->id))->handle(
            app(GradingService::class),
            app(GradingTelemetry::class),
            app(GradingFaultInjector::class),
        );

        $externalOutcomes = DB::table('question_grading_outcomes')
            ->where('submission_id', $externalSubmission->id)
            ->orderBy('question_id')
            ->get(['question_id', 'status', 'score', 'max_score', 'is_correct'])
            ->toArray();
        $this->assertSame(SubmissionStatus::AwaitingReview, $externalSubmission->fresh()?->status);
        $normalize = fn (array $outcomes): array => array_map(
            fn (\stdClass $outcome): array => [
                $outcome->status,
                $outcome->score,
                $outcome->max_score,
                $outcome->is_correct,
            ],
            $outcomes,
        );
        $this->assertSame($normalize($localOutcomes), $normalize($externalOutcomes));
        $this->assertSame(0, Result::query()->where('submission_id', $externalSubmission->id)->count());
        Http::assertSent(fn (HttpRequest $request): bool => $request->hasHeader('Authorization')
            && $request->hasHeader('X-Correlation-ID')
            && $request->data()['gradingRequestId'] !== $request->header('X-Correlation-ID'));
    }

    public function test_external_invalid_response_is_permanent_and_does_not_persist_partial_outcomes(): void
    {
        [$submission] = $this->automatedSubmission();
        app(StudentAssessmentService::class)->submit((int) $submission->id, (int) $submission->student_id);
        config([
            'grading.provider' => 'http',
            'grading.external.base_url' => 'http://grading-service:8080',
            'grading.external.bearer_token' => 'test-only-token',
        ]);
        Cache::store('database')->forget('grading:external-circuit:v1');
        Http::fake([
            '*/api/v1/grades' => Http::response([
                'gradingRequestId' => 'not-the-request-id',
                'algorithmVersion' => 'multiple-choice-v1',
                'requiresManualReview' => false,
                'earnedPoints' => '1.25',
                'availablePoints' => '2.00',
                'outcomes' => [],
            ]),
        ]);

        (new GradeSubmissionJob((int) $submission->id))->handle(
            app(GradingService::class),
            app(GradingTelemetry::class),
            app(GradingFaultInjector::class),
        );

        $this->assertSame(SubmissionStatus::GradingFailed, $submission->fresh()?->status);
        $this->assertSame('grading_service_invalid_response', $submission->fresh()?->grading_failure_code);
        $this->assertSame(0, QuestionGradingOutcome::query()->where('submission_id', $submission->id)->count());
        $this->assertSame(0, Result::query()->where('submission_id', $submission->id)->count());
        $this->assertSame(0, app(GradingService::class)->providerCircuitSnapshot()['failures']);
    }

    public function test_external_connection_timeout_is_transient_and_counts_toward_the_breaker(): void
    {
        [$submission] = $this->automatedSubmission();
        app(StudentAssessmentService::class)->submit((int) $submission->id, (int) $submission->student_id);
        config([
            'grading.provider' => 'http',
            'grading.external.base_url' => 'http://grading-service:8080',
            'grading.external.bearer_token' => 'test-only-token',
        ]);
        Cache::store('database')->forget('grading:external-circuit:v1');
        Http::fake(fn () => throw new ConnectionException('Simulated request timeout.'));

        try {
            (new GradeSubmissionJob((int) $submission->id))->handle(
                app(GradingService::class),
                app(GradingTelemetry::class),
                app(GradingFaultInjector::class),
            );
            $this->fail('A connection timeout must be retried.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('The external grading service is unavailable.', $exception->getMessage());
        }

        $submission->refresh();
        $this->assertSame(SubmissionStatus::Submitted, $submission->status);
        $this->assertNull($submission->grading_claim_token);
        $this->assertSame(1, $submission->grading_attempts);
        $this->assertSame(1, app(GradingService::class)->providerCircuitSnapshot()['failures']);
    }

    public function test_stale_worker_cannot_finalize_after_external_http_response(): void
    {
        [$submission] = $this->automatedSubmission();
        app(StudentAssessmentService::class)->submit((int) $submission->id, (int) $submission->student_id);
        config([
            'grading.provider' => 'http',
            'grading.external.base_url' => 'http://grading-service:8080',
            'grading.external.bearer_token' => 'test-only-token',
        ]);
        Cache::store('database')->forget('grading:external-circuit:v1');
        Http::fake(function (HttpRequest $request) use ($submission) {
            DB::table('submissions')->where('id', $submission->id)->update([
                'grading_claim_token' => 'new-worker-claim-token',
            ]);
            $data = $request->data();
            $outcomes = array_map(fn (array $question): array => [
                'questionId' => $question['questionId'],
                'questionType' => $question['type'],
                'status' => 'automated',
                'score' => $question['selectedOptionId'] === $question['correctOptionId']
                    ? $question['maxPoints']
                    : '0.00',
                'maxScore' => $question['maxPoints'],
                'isCorrect' => $question['selectedOptionId'] === $question['correctOptionId'],
            ], $data['questions']);

            return Http::response([
                'gradingRequestId' => $data['gradingRequestId'],
                'algorithmVersion' => $data['algorithmVersion'],
                'requiresManualReview' => false,
                'earnedPoints' => '1.25',
                'availablePoints' => '2.00',
                'outcomes' => $outcomes,
            ]);
        });

        (new GradeSubmissionJob((int) $submission->id))->handle(
            app(GradingService::class),
            app(GradingTelemetry::class),
            app(GradingFaultInjector::class),
        );

        $this->assertSame(SubmissionStatus::Grading, $submission->fresh()?->status);
        $this->assertSame('new-worker-claim-token', $submission->fresh()?->grading_claim_token);
        $this->assertSame(0, QuestionGradingOutcome::query()->where('submission_id', $submission->id)->count());
        $this->assertSame(0, Result::query()->where('submission_id', $submission->id)->count());
    }

    public function test_open_circuit_deferral_does_not_consume_logical_attempts_or_strand_submission(): void
    {
        [$submission] = $this->automatedSubmission();
        app(StudentAssessmentService::class)->submit((int) $submission->id, (int) $submission->student_id);
        config([
            'grading.provider' => 'http',
            'grading.external.base_url' => 'http://grading-service:8080',
            'grading.external.bearer_token' => 'test-only-token',
            'grading.circuit_breaker.failure_threshold' => 1,
            'grading.circuit_breaker.cooldown_seconds' => 60,
        ]);
        Cache::store('database')->forget('grading:external-circuit:v1');
        Http::fake(['*/api/v1/grades' => Http::response([], 503)]);

        try {
            (new GradeSubmissionJob((int) $submission->id))->handle(
                app(GradingService::class),
                app(GradingTelemetry::class),
                app(GradingFaultInjector::class),
            );
            $this->fail('The external service outage must be retried.');
        } catch (\RuntimeException) {
        }

        $afterFailure = $submission->fresh();
        $attemptsBeforeDeferral = $afterFailure?->grading_attempts;
        $cycleBeforeDeferral = $afterFailure?->grading_cycle_attempts;
        $this->assertSame('open', app(GradingService::class)->providerCircuitSnapshot()['state']);

        (new GradeSubmissionJob((int) $submission->id))->handle(
            app(GradingService::class),
            app(GradingTelemetry::class),
            app(GradingFaultInjector::class),
        );

        $this->assertSame($attemptsBeforeDeferral, $submission->fresh()?->grading_attempts);
        $this->assertSame($cycleBeforeDeferral, $submission->fresh()?->grading_cycle_attempts);
        $this->assertSame(SubmissionStatus::Submitted, $submission->fresh()?->status);
        $this->assertSame(1, DB::table('grading_events')
            ->where('submission_id', $submission->id)
            ->where('event_type', 'circuit_short_circuit')
            ->count());
        Http::assertSentCount(1);
    }

    public function test_submission_and_database_queue_record_are_atomic_and_repeated_submit_is_idempotent(): void
    {
        [$submission] = $this->automatedSubmission();

        $submitted = app(StudentAssessmentService::class)->submit(
            (int) $submission->id,
            (int) $submission->student_id,
        );
        $firstTimestamp = $submitted->submitted_at?->toISOString();
        $jobs = DB::table('jobs')->where('queue', 'grading')->get();

        $this->assertSame(1, $jobs->count());
        $this->assertSame(SubmissionStatus::Submitted, $submitted->status);
        $this->assertNotNull($submitted->grading_rubric_snapshot);
        $this->assertSame((int) $jobs->first()->id, $submitted->grading_job_id);
        $this->assertStringContainsString((string) $submission->id, $jobs->first()->payload);
        $this->assertStringNotContainsString('answer text', $jobs->first()->payload);

        $replayed = app(StudentAssessmentService::class)->submit(
            (int) $submission->id,
            (int) $submission->student_id,
        );

        $this->assertSame($firstTimestamp, $replayed->submitted_at?->toISOString());
        $this->assertSame(1, DB::table('jobs')->where('queue', 'grading')->count());
    }

    public function test_queue_insertion_failure_rolls_back_submission_finalization(): void
    {
        [$submission] = $this->automatedSubmission();
        config(['queue.connections.database.table' => 'missing_grading_queue']);

        try {
            try {
                app(StudentAssessmentService::class)->submit(
                    (int) $submission->id,
                    (int) $submission->student_id,
                );
                $this->fail('The unavailable queue table should abort finalization.');
            } catch (QueryException) {
            }
        } finally {
            config(['queue.connections.database.table' => 'jobs']);
        }

        $fresh = $submission->fresh();
        $this->assertSame(SubmissionStatus::InProgress, $fresh?->status);
        $this->assertNull($fresh?->submitted_at);
    }

    public function test_outer_submission_rollback_does_not_leave_an_executable_queue_job(): void
    {
        [$submission] = $this->automatedSubmission();

        try {
            DB::transaction(function () use ($submission): void {
                app(StudentAssessmentService::class)->submit(
                    (int) $submission->id,
                    (int) $submission->student_id,
                );
                throw new \RuntimeException('rollback outer transaction');
            });
            $this->fail('The surrounding transaction should roll back.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('rollback outer transaction', $exception->getMessage());
        }

        $this->assertSame(SubmissionStatus::InProgress, $submission->fresh()?->status);
        $this->assertSame(0, DB::table('jobs')->where('queue', 'grading')->count());
    }

    public function test_non_database_queue_is_rejected_without_finalizing(): void
    {
        [$submission] = $this->automatedSubmission();
        config(['queue.default' => 'sync']);

        try {
            app(StudentAssessmentService::class)->submit(
                (int) $submission->id,
                (int) $submission->student_id,
            );
            $this->fail('A non-transactional queue must be rejected.');
        } catch (\LogicException) {
        }

        $fresh = $submission->fresh();
        $this->assertSame(SubmissionStatus::InProgress, $fresh?->status);
        $this->assertNull($fresh?->submitted_at);
    }

    public function test_failed_grading_has_an_explicit_idempotent_retry_workflow(): void
    {
        [$submission] = $this->automatedSubmission();
        app(StudentAssessmentService::class)->submit((int) $submission->id, (int) $submission->student_id);
        $submission->forceFill([
            'status' => SubmissionStatus::GradingFailed,
            'grading_failure_code' => 'grading_attempts_exhausted',
        ])->save();
        $service = app(GradingService::class);

        $this->assertTrue($service->retryFailedSubmission((int) $submission->id));
        $this->assertFalse($service->retryFailedSubmission((int) $submission->id));
        $this->assertSame(2, DB::table('jobs')->where('queue', 'grading')->count());

        $claim = $service->claim((int) $submission->id);
        $service->grade((int) $submission->id, (string) $claim['token']);

        $this->assertSame(SubmissionStatus::Graded, $submission->fresh()?->status);
        $this->assertSame(1, Result::query()->where('submission_id', $submission->id)->count());
        $this->assertSame(1, DB::table('grading_events')
            ->where('submission_id', $submission->id)
            ->where('event_type', 'grading_completed')
            ->count());
        $this->artisan('grading:status')
            ->assertExitCode(0)
            ->expectsOutputToContain('Processing latency');
        $this->assertSame(2, QuestionGradingOutcome::query()->where('submission_id', $submission->id)->count());
    }

    public function test_duplicate_delivery_does_not_consume_a_logical_attempt_and_recovery_requeues_expired_work(): void
    {
        [$submission] = $this->automatedSubmission();
        app(StudentAssessmentService::class)->submit((int) $submission->id, (int) $submission->student_id);
        $service = app(GradingService::class);
        $firstClaim = $service->claim((int) $submission->id);

        (new GradeSubmissionJob((int) $submission->id))->handle(
            $service,
            app(GradingTelemetry::class),
            app(GradingFaultInjector::class),
        );

        $this->assertSame(1, $submission->fresh()?->grading_attempts);
        $this->assertSame(1, DB::table('grading_events')
            ->where('submission_id', $submission->id)
            ->where('event_type', 'duplicate_delivery')
            ->count());

        DB::table('jobs')->where('queue', 'grading')->delete();
        $this->travel(301)->seconds();
        $recovered = $service->recover(10);
        $this->assertSame(['recovered' => 1, 'skipped' => 0, 'exhausted' => 0], $recovered);
        $secondClaim = $service->claim((int) $submission->id);
        $this->assertSame(2, $secondClaim['logical_attempt']);
        $service->grade((int) $submission->id, (string) $secondClaim['token']);
        $service->grade((int) $submission->id, (string) $firstClaim['token']);

        $this->assertSame(SubmissionStatus::Graded, $submission->fresh()?->status);
        $this->assertSame(1, Result::query()->where('submission_id', $submission->id)->count());
    }

    public function test_sqs_duplicate_delivery_and_old_cycle_messages_cannot_create_duplicate_results(): void
    {
        config([
            'grading.transport' => 'sqs',
            'queue.connections.grading_sqs.endpoint' => 'http://localhost:9324',
            'queue.connections.grading_sqs.key' => 'test',
            'queue.connections.grading_sqs.secret' => 'test',
        ]);
        DB::table('grading_transport_state')->where('id', 1)->update(['transport' => 'sqs']);
        Queue::fake();
        [$submission] = $this->automatedSubmission();
        app(StudentAssessmentService::class)->submit((int) $submission->id, (int) $submission->student_id);
        app(SqsOutboxPublisher::class)->publishGradingBatch(10);
        $publishedJob = Queue::pushed(GradeSubmissionJob::class)->first();
        $this->assertInstanceOf(GradeSubmissionJob::class, $publishedJob);

        $publishedJob->handle(
            app(GradingService::class),
            app(GradingTelemetry::class),
            app(GradingFaultInjector::class),
        );
        $publishedJob->handle(
            app(GradingService::class),
            app(GradingTelemetry::class),
            app(GradingFaultInjector::class),
        );
        $this->assertSame(SubmissionStatus::Graded, $submission->fresh()?->status);
        $this->assertSame(1, Result::query()->where('submission_id', $submission->id)->count());

        $previousDispatchId = $publishedJob->dispatchId;
        $submission->forceFill([
            'status' => SubmissionStatus::GradingFailed,
            'grading_failure_code' => 'grading_attempts_exhausted',
        ])->save();
        $this->assertTrue(app(GradingService::class)->retryFailedSubmission((int) $submission->id));
        $this->assertNotSame($previousDispatchId, $submission->fresh()?->grading_dispatch_id);
        $publishedJob->handle(
            app(GradingService::class),
            app(GradingTelemetry::class),
            app(GradingFaultInjector::class),
        );

        $this->assertSame(SubmissionStatus::Submitted, $submission->fresh()?->status);
        $this->assertSame(0, $submission->fresh()?->grading_attempts);
        $this->assertSame(1, Result::query()->where('submission_id', $submission->id)->count());
    }

    public function test_completion_outbox_emits_only_when_automated_grading_is_complete(): void
    {
        config(['grading.completion_events.enabled' => true]);
        [$awaitingReview] = $this->automatedSubmission(includeFreeText: true);
        app(StudentAssessmentService::class)->submit(
            (int) $awaitingReview->id,
            (int) $awaitingReview->student_id,
        );
        $claim = app(GradingService::class)->claim((int) $awaitingReview->id);
        app(GradingService::class)->grade((int) $awaitingReview->id, (string) $claim['token']);
        $this->assertSame(SubmissionStatus::AwaitingReview, $awaitingReview->fresh()?->status);
        $this->assertSame(0, DB::table('assessment_completion_outbox')
            ->where('submission_id', $awaitingReview->id)
            ->count());

        [$completed] = $this->automatedSubmission();
        app(StudentAssessmentService::class)->submit((int) $completed->id, (int) $completed->student_id);
        $claim = app(GradingService::class)->claim((int) $completed->id);
        app(GradingService::class)->grade((int) $completed->id, (string) $claim['token']);
        $event = DB::table('assessment_completion_outbox')
            ->where('submission_id', $completed->id)
            ->first();

        $this->assertNotNull($event);
        $this->assertSame(1, $event->result_revision);
        $this->assertSame('assessment.completed', $event->event_type);
        $this->assertSame(1, DB::table('assessment_completion_outbox')
            ->where('submission_id', $completed->id)
            ->count());
    }

    public function test_recovery_budget_is_bounded_and_transitions_to_a_sanitized_failure(): void
    {
        [$submission] = $this->automatedSubmission();
        app(StudentAssessmentService::class)->submit((int) $submission->id, (int) $submission->student_id);
        $submission->forceFill([
            'grading_recovery_attempts' => 10,
            'grading_last_dispatched_at' => now()->subMinutes(10),
        ])->save();
        DB::table('jobs')->where('queue', 'grading')->delete();

        $result = app(GradingService::class)->recover(10);

        $this->assertSame(['recovered' => 0, 'skipped' => 0, 'exhausted' => 1], $result);
        $this->assertSame(SubmissionStatus::GradingFailed, $submission->fresh()?->status);
        $this->assertSame('grading_recovery_exhausted', $submission->fresh()?->grading_failure_code);
        $this->assertNull($submission->fresh()?->grading_claim_token);
    }

    public function test_recovery_does_not_duplicate_an_existing_pending_queue_job(): void
    {
        [$submission] = $this->automatedSubmission();
        app(StudentAssessmentService::class)->submit((int) $submission->id, (int) $submission->student_id);
        $submission->forceFill(['grading_last_dispatched_at' => now()->subMinutes(10)])->save();

        $result = app(GradingService::class)->recover(10);

        $this->assertSame(['recovered' => 0, 'skipped' => 1, 'exhausted' => 0], $result);
        $this->assertSame(1, DB::table('jobs')->where('queue', 'grading')->count());
    }

    public function test_fault_injection_is_rejected_outside_local_and_testing(): void
    {
        config(['grading.fault_injection.enabled' => true]);
        $this->app['env'] = 'production';

        $this->expectException(\LogicException::class);
        (new AppServiceProvider($this->app))->boot();
    }

    public function test_injected_transient_failure_releases_claim_and_retries_with_a_new_logical_attempt(): void
    {
        [$submission] = $this->automatedSubmission();
        app(StudentAssessmentService::class)->submit((int) $submission->id, (int) $submission->student_id);
        config([
            'grading.fault_injection.enabled' => true,
            'grading.fault_injection.point' => 'transient_failure',
            'grading.fault_injection.submission_id' => $submission->id,
        ]);

        try {
            (new GradeSubmissionJob((int) $submission->id))->handle(
                app(GradingService::class),
                app(GradingTelemetry::class),
                app(GradingFaultInjector::class),
            );
            $this->fail('The injected transient failure should be retried.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('Injected transient grading failure.', $exception->getMessage());
        }

        $this->assertSame(SubmissionStatus::Submitted, $submission->fresh()?->status);
        $this->assertSame(1, $submission->fresh()?->grading_attempts);
        $this->assertSame(1, DB::table('grading_events')
            ->where('submission_id', $submission->id)
            ->where('event_type', 'retryable_failure')
            ->count());

        config(['grading.fault_injection.enabled' => false]);
        (new GradeSubmissionJob((int) $submission->id))->handle(
            app(GradingService::class),
            app(GradingTelemetry::class),
            app(GradingFaultInjector::class),
        );

        $this->assertSame(SubmissionStatus::Graded, $submission->fresh()?->status);
        $this->assertSame(2, $submission->fresh()?->grading_attempts);
    }

    public function test_injected_permanent_failure_does_not_retry_or_create_partial_results(): void
    {
        [$submission] = $this->automatedSubmission();
        app(StudentAssessmentService::class)->submit((int) $submission->id, (int) $submission->student_id);
        config([
            'grading.fault_injection.enabled' => true,
            'grading.fault_injection.point' => 'permanent_failure',
            'grading.fault_injection.submission_id' => $submission->id,
        ]);

        (new GradeSubmissionJob((int) $submission->id))->handle(
            app(GradingService::class),
            app(GradingTelemetry::class),
            app(GradingFaultInjector::class),
        );

        $this->assertSame(SubmissionStatus::GradingFailed, $submission->fresh()?->status);
        $this->assertSame('grading_data_invalid', $submission->fresh()?->grading_failure_code);
        $this->assertSame(0, Result::query()->where('submission_id', $submission->id)->count());
        $this->assertSame(0, QuestionGradingOutcome::query()->where('submission_id', $submission->id)->count());
        $this->assertSame(1, $submission->fresh()?->grading_attempts);
    }

    public function test_retry_backoff_is_bounded_and_exponentially_capped(): void
    {
        $job = new GradeSubmissionJob(1);

        foreach ($job->backoff() as $delay) {
            $this->assertGreaterThanOrEqual(1, $delay);
            $this->assertLessThanOrEqual(120, $delay);
        }
    }

    public function test_multiple_choice_grading_scores_correct_and_unanswered_optional_questions(): void
    {
        [$submission, $correctQuestion, $optionalQuestion] = $this->automatedSubmission();
        app(StudentAssessmentService::class)->submit((int) $submission->id, (int) $submission->student_id);
        $service = app(GradingService::class);
        $claim = $service->claim((int) $submission->id);

        $service->grade((int) $submission->id, (string) $claim['token']);

        $this->assertSame(SubmissionStatus::Graded, $submission->fresh()?->status);
        $this->assertDatabaseHas('results', [
            'submission_id' => $submission->id,
            'score' => '1.25',
            'max_score' => '2.00',
            'grading_version' => 'demo-cefr-v1',
            'algorithm_version' => 'multiple-choice-v1',
        ]);
        $this->assertDatabaseHas('question_grading_outcomes', [
            'submission_id' => $submission->id,
            'question_id' => $correctQuestion->id,
            'score' => '1.25',
            'is_correct' => true,
        ]);
        $this->assertDatabaseHas('question_grading_outcomes', [
            'submission_id' => $submission->id,
            'question_id' => $optionalQuestion->id,
            'score' => '0.00',
            'is_correct' => false,
        ]);

        $this->actingAs($submission->student, 'web')
            ->getJson("/api/student/submissions/{$submission->id}")
            ->assertOk()
            ->assertJsonPath('data.result.score', '1.25')
            ->assertJsonPath('data.result.max_score', '2.00')
            ->assertJsonPath('data.result.proficiency_level', 'B1')
            ->assertJsonMissingPath('data.result.algorithm_version')
            ->assertJsonMissingPath('data.grading_claim_token')
            ->assertJsonMissingPath('data.version.questions.0.options.0.is_correct');
    }

    public function test_mixed_assessment_records_unscored_free_text_and_waits_for_review(): void
    {
        [$submission, $mcQuestion, , $freeTextQuestion] = $this->automatedSubmission(true);
        app(StudentAssessmentService::class)->submit((int) $submission->id, (int) $submission->student_id);
        $service = app(GradingService::class);
        $claim = $service->claim((int) $submission->id);

        $service->grade((int) $submission->id, (string) $claim['token']);

        $this->assertSame(SubmissionStatus::AwaitingReview, $submission->fresh()?->status);
        $this->assertSame(0, Result::query()->where('submission_id', $submission->id)->count());
        $this->assertDatabaseHas('question_grading_outcomes', [
            'submission_id' => $submission->id,
            'question_id' => $mcQuestion->id,
            'status' => 'automated',
            'score' => '1.25',
        ]);
        $this->assertDatabaseHas('question_grading_outcomes', [
            'submission_id' => $submission->id,
            'question_id' => $freeTextQuestion->id,
            'status' => 'pending_review',
            'score' => null,
            'is_correct' => null,
            'max_score' => '3.00',
        ]);
    }

    public function test_stale_worker_cannot_finalize_or_mark_a_new_owners_submission_failed(): void
    {
        [$submission] = $this->automatedSubmission();
        app(StudentAssessmentService::class)->submit((int) $submission->id, (int) $submission->student_id);
        $service = app(GradingService::class);
        $firstClaim = $service->claim((int) $submission->id);
        $duplicateClaim = $service->claim((int) $submission->id);

        $this->assertNull($duplicateClaim['token']);
        $this->assertGreaterThan(0, $duplicateClaim['release_after']);

        $this->travel(61)->seconds();
        $secondClaim = $service->claim((int) $submission->id);

        $service->grade((int) $submission->id, (string) $firstClaim['token']);
        $this->assertFalse($service->markFailedIfCurrentOwner(
            (int) $submission->id,
            (string) $firstClaim['token'],
            'grading_attempts_exhausted',
        ));
        $this->assertSame(0, QuestionGradingOutcome::query()->where('submission_id', $submission->id)->count());

        $service->grade((int) $submission->id, (string) $secondClaim['token']);

        $this->assertSame(SubmissionStatus::Graded, $submission->fresh()?->status);
        $this->assertSame(1, Result::query()->where('submission_id', $submission->id)->count());
        $this->assertFalse($service->markFailedIfCurrentOwner(
            (int) $submission->id,
            (string) $secondClaim['token'],
            'grading_attempts_exhausted',
        ));
    }

    public function test_recovery_requeues_expired_claims_without_changing_captured_rubric(): void
    {
        [$submission] = $this->automatedSubmission();
        app(StudentAssessmentService::class)->submit((int) $submission->id, (int) $submission->student_id);
        $service = app(GradingService::class);
        $firstClaim = $service->claim((int) $submission->id);
        $submission->forceFill(['grading_last_dispatched_at' => now()->subMinutes(10)])->save();
        DB::table('jobs')->where('queue', 'grading')->delete();
        $snapshot = $submission->fresh()?->grading_rubric_snapshot;
        $algorithmVersion = $submission->fresh()?->grading_algorithm_version;
        $rubricVersion = $submission->fresh()?->grading_rubric_version;
        $this->travel(61)->seconds();
        config([
            'grading.algorithm_version' => 'multiple-choice-v2',
            'grading.active_rubric_version' => 'demo-cefr-v2',
        ]);

        $result = $service->recover(10);

        $this->assertSame(['recovered' => 1, 'skipped' => 0, 'exhausted' => 0], $result);
        $this->assertSame(1, DB::table('jobs')->where('queue', 'grading')->count());
        $this->assertSame($snapshot, $submission->fresh()?->grading_rubric_snapshot);
        $this->assertSame($algorithmVersion, $submission->fresh()?->grading_algorithm_version);
        $this->assertSame($rubricVersion, $submission->fresh()?->grading_rubric_version);
        $secondClaim = $service->claim((int) $submission->id);
        $this->assertNotSame($firstClaim['token'], $secondClaim['token']);
        $service->grade((int) $submission->id, (string) $secondClaim['token']);
        $this->assertSame(SubmissionStatus::Graded, $submission->fresh()?->status);
        $this->assertDatabaseHas('results', [
            'submission_id' => $submission->id,
            'algorithm_version' => 'multiple-choice-v1',
            'grading_version' => 'demo-cefr-v1',
        ]);
    }

    public function test_rubric_thresholds_are_inclusive_without_percentage_rounding(): void
    {
        $rubric = [
            'thresholds' => ['A1' => 0, 'A2' => 25, 'B1' => 45, 'B2' => 65, 'C1' => 80, 'C2' => 90],
            'disclaimer' => 'demo',
        ];
        $service = app(DemonstrationRubric::class);

        $thresholds = $rubric['thresholds'];
        $levels = array_keys($thresholds);
        foreach ($levels as $index => $level) {
            $threshold = $thresholds[$level];
            $this->assertSame(
                $level,
                $service->proficiencyLevel(number_format($threshold, 2), '100.00', $rubric)->value,
            );
            $this->assertSame(
                $level,
                $service->proficiencyLevel(number_format($threshold + 0.01, 2), '100.00', $rubric)->value,
            );

            if ($index > 0) {
                $below = bcsub((string) $threshold, '0.01', 2);
                $this->assertSame($levels[$index - 1], $service->proficiencyLevel($below, '100.00', $rubric)->value);
            }
        }
    }

    /**
     * @return array{Submission, Question, Question, Question|null}
     */
    private function automatedSubmission(bool $includeFreeText = false): array
    {
        $assessment = Assessment::factory()->create(['status' => AssessmentStatus::Published]);
        $version = AssessmentVersion::factory()->create([
            'assessment_id' => $assessment->id,
            'version_number' => 1,
            'status' => AssessmentVersionStatus::Published,
            'published_at' => now(),
        ]);
        $submission = Submission::factory()->create([
            'assessment_id' => $assessment->id,
            'assessment_version_id' => $version->id,
            'status' => SubmissionStatus::InProgress,
            'submitted_at' => null,
        ]);
        $correctQuestion = $this->multipleChoiceQuestion($version, 1, '1.25');
        $optionalQuestion = $this->multipleChoiceQuestion($version, 2, '0.75', false);
        $correctOption = QuestionOption::query()
            ->where('question_id', $correctQuestion->id)
            ->where('is_correct', true)
            ->firstOrFail();
        Answer::factory()->create([
            'submission_id' => $submission->id,
            'assessment_version_id' => $version->id,
            'question_id' => $correctQuestion->id,
            'question_type' => QuestionType::MultipleChoice->value,
            'selected_option_id' => $correctOption->id,
            'response_text' => null,
        ]);

        $freeTextQuestion = null;
        if ($includeFreeText) {
            $freeTextQuestion = Question::factory()->freeText()->create([
                'assessment_version_id' => $version->id,
                'position' => 3,
                'points' => '3.00',
                'is_required' => false,
            ]);
        }

        return [$submission, $correctQuestion, $optionalQuestion, $freeTextQuestion];
    }

    private function multipleChoiceQuestion(
        AssessmentVersion $version,
        int $position,
        string $points,
        bool $required = true,
    ): Question {
        $question = Question::factory()->create([
            'assessment_version_id' => $version->id,
            'type' => QuestionType::MultipleChoice,
            'position' => $position,
            'points' => $points,
            'is_required' => $required,
        ]);
        QuestionOption::factory()->create([
            'assessment_version_id' => $version->id,
            'question_id' => $question->id,
            'position' => 1,
            'is_correct' => true,
        ]);
        QuestionOption::factory()->create([
            'assessment_version_id' => $version->id,
            'question_id' => $question->id,
            'position' => 2,
            'is_correct' => false,
        ]);

        return $question;
    }
}
