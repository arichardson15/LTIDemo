<?php

namespace Tests\Feature;

use App\Enums\SubmissionStatus;
use App\Jobs\GradeSubmissionJob;
use App\Models\Result;
use App\Models\Submission;
use App\Services\AssessmentCompletionOutboxRecorder;
use App\Services\GradingDispatchOutboxState;
use App\Services\GradingQueueDispatcher;
use App\Services\SqsOutboxPublisher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class SqsOutboxPublisherTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'grading.transport' => 'sqs',
            'queue.connections.grading_sqs.endpoint' => 'http://localhost:9324',
            'queue.connections.grading_sqs.key' => 'test',
            'queue.connections.grading_sqs.secret' => 'test',
            'grading.dispatch_outbox.max_attempts' => 2,
            'grading.dispatch_outbox.max_manual_retries' => 1,
        ]);
        DB::table('grading_transport_state')->where('id', 1)->update(['transport' => 'sqs']);
    }

    public function test_committed_dispatch_is_published_with_stable_identifiers_and_marked_published(): void
    {
        Queue::fake();
        $submission = Submission::factory()->create(['status' => SubmissionStatus::Submitted]);
        $receipt = DB::transaction(fn () => app(GradingQueueDispatcher::class)->dispatch($submission));

        $counts = app(SqsOutboxPublisher::class)->publishGradingBatch(10);

        $this->assertSame(['published' => 1, 'retried' => 0, 'failed' => 0], $counts);
        Queue::assertPushedOn('grading', GradeSubmissionJob::class, fn (GradeSubmissionJob $job): bool => $job->submissionId === (int) $submission->id
            && $job->dispatchId === $receipt->dispatchId
            && $job->cycleId === $receipt->cycleId
            && $job->transportGeneration === $receipt->transportGeneration
            && $job->tries === 0
        );
        $this->assertSame('published', DB::table('grading_dispatch_outbox')
            ->where('dispatch_id', $receipt->dispatchId)
            ->value('status'));
    }

    public function test_unsupported_outbox_schema_is_failed_without_publishing(): void
    {
        Queue::fake();
        $submission = Submission::factory()->create(['status' => SubmissionStatus::Submitted]);
        $receipt = DB::transaction(fn () => app(GradingQueueDispatcher::class)->dispatch($submission));
        DB::table('grading_dispatch_outbox')
            ->where('dispatch_id', $receipt->dispatchId)
            ->update(['schema_version' => 2]);

        $counts = app(SqsOutboxPublisher::class)->publishGradingBatch(10);

        $this->assertSame(['published' => 0, 'retried' => 0, 'failed' => 1], $counts);
        $this->assertSame('failed', DB::table('grading_dispatch_outbox')
            ->where('dispatch_id', $receipt->dispatchId)
            ->value('status'));
        Queue::assertNothingPushed();
    }

    public function test_exhausted_outbox_event_requires_bounded_operator_retry(): void
    {
        $submission = Submission::factory()->create(['status' => SubmissionStatus::Submitted]);
        $receipt = DB::transaction(fn () => app(GradingQueueDispatcher::class)->dispatch($submission));
        DB::table('grading_dispatch_outbox')
            ->where('dispatch_id', $receipt->dispatchId)
            ->update(['status' => 'failed']);
        $publisher = app(SqsOutboxPublisher::class);

        $this->assertSame(
            ['retried' => true, 'status' => 'pending'],
            $publisher->retryExhausted('grading', $receipt->dispatchId),
        );
        DB::table('grading_dispatch_outbox')
            ->where('dispatch_id', $receipt->dispatchId)
            ->update(['status' => 'failed', 'manual_retries' => 1]);
        $this->assertSame(
            ['retried' => false, 'status' => 'manual_retry_limit_reached'],
            $publisher->retryExhausted('grading', $receipt->dispatchId),
        );
    }

    public function test_completion_events_publish_to_their_separate_queue_with_minimal_payload(): void
    {
        Queue::fake();
        config([
            'grading.completion_events.enabled' => true,
            'grading.completion_events.queue' => 'assessment-completed',
        ]);
        $submission = Submission::factory()->create(['status' => SubmissionStatus::Graded]);
        $result = Result::factory()->create(['submission_id' => $submission->id, 'revision' => 1]);
        DB::transaction(fn () => app(AssessmentCompletionOutboxRecorder::class)
            ->record($submission, $result, 'automated'));

        $counts = app(SqsOutboxPublisher::class)->publishCompletionBatch(10);

        $this->assertSame(['published' => 1, 'retried' => 0, 'failed' => 0], $counts);
        $push = Queue::pushedRaw()->first();
        $this->assertNotNull($push);
        $this->assertSame('assessment-completed', $push['queue']);
        $payload = json_decode($push['payload'], true, 32, JSON_THROW_ON_ERROR);
        $this->assertSame('assessment.completed', $payload['event_type']);
        $this->assertSame(1, $payload['schema_version']);
        $this->assertArrayNotHasKey('student_id', $payload);
        $this->assertArrayNotHasKey('response_text', $payload);
        $this->assertSame('published', DB::table('assessment_completion_outbox')
            ->where('submission_id', $submission->id)
            ->value('status'));
    }

    public function test_ambiguous_success_remains_processable_and_cannot_regress_to_pending(): void
    {
        Queue::fake();
        Queue::afterPushing(fn () => throw new \RuntimeException('Simulated response timeout after acceptance.'));
        $submission = Submission::factory()->create(['status' => SubmissionStatus::Submitted]);
        $receipt = DB::transaction(fn () => app(GradingQueueDispatcher::class)->dispatch($submission));

        $counts = app(SqsOutboxPublisher::class)->publishGradingBatch(10);

        $this->assertSame(['published' => 0, 'retried' => 1, 'failed' => 0], $counts);
        $this->assertSame('pending', DB::table('grading_dispatch_outbox')
            ->where('dispatch_id', $receipt->dispatchId)
            ->value('status'));
        $this->assertSame(1, Queue::pushed(GradeSubmissionJob::class)->count());

        DB::transaction(fn () => app(GradingDispatchOutboxState::class)->markProcessed(
            (int) $submission->id,
            $receipt->dispatchId,
            $receipt->cycleId,
        ));

        $this->assertSame('processed', DB::table('grading_dispatch_outbox')
            ->where('dispatch_id', $receipt->dispatchId)
            ->value('status'));
    }

    public function test_transport_switch_refuses_queued_work_then_advances_generation_after_drain(): void
    {
        config(['grading.transport' => 'database']);
        DB::table('grading_transport_state')->where('id', 1)->update(['transport' => 'database']);
        $submission = Submission::factory()->create(['status' => SubmissionStatus::Submitted]);
        DB::transaction(fn () => app(GradingQueueDispatcher::class)->dispatch($submission));
        config(['grading.transport' => 'sqs']);

        $this->artisan('grading:transport:switch', ['transport' => 'sqs', '--confirm' => true])
            ->assertExitCode(1)
            ->expectsOutputToContain('Transport switch blocked');
        $this->assertSame('database', DB::table('grading_transport_state')->where('id', 1)->value('transport'));

        DB::table('jobs')->where('queue', 'grading')->delete();
        $submission->forceFill(['status' => SubmissionStatus::Cancelled])->save();
        $this->artisan('grading:transport:switch', ['transport' => 'sqs', '--confirm' => true])
            ->assertExitCode(0);
        $this->assertSame('sqs', DB::table('grading_transport_state')->where('id', 1)->value('transport'));
        $this->assertSame(2, (int) DB::table('grading_transport_state')->where('id', 1)->value('generation'));
    }
}
