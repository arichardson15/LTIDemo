<?php

namespace Tests\Feature;

use App\Enums\AssessmentStatus;
use App\Enums\AssessmentVersionStatus;
use App\Enums\QuestionType;
use App\Enums\SubmissionStatus;
use App\Models\Answer;
use App\Models\Assessment;
use App\Models\AssessmentVersion;
use App\Models\Question;
use App\Models\QuestionOption;
use App\Models\Submission;
use App\Services\SqsOutboxPublisher;
use App\Services\StudentAssessmentService;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Queue\SqsQueue;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class SqsWorkerProcessIntegrationTest extends TestCase
{
    use DatabaseMigrations;

    public function test_concurrent_publisher_processes_claim_one_event_once(): void
    {
        $this->requireIntegrationEnvironment();
        $queueName = 'grading-it-'.Str::lower(Str::random(10));
        $queueUrl = $this->createQueue($queueName);
        $this->useSqsTransport($queueName);
        $submission = $this->submittedMultipleChoiceAssessment();

        try {
            $publisherOne = $this->artisanProcess([
                'sqs:outbox:publish', '--type=grading', '--once', '--batch=1',
            ], $queueName);
            $publisherTwo = $this->artisanProcess([
                'sqs:outbox:publish', '--type=grading', '--once', '--batch=1',
            ], $queueName);
            $publisherOne->start();
            $publisherTwo->start();
            $publisherOne->wait();
            $publisherTwo->wait();

            $this->assertSame(0, $publisherOne->getExitCode(), $publisherOne->getErrorOutput());
            $this->assertSame(0, $publisherTwo->getExitCode(), $publisherTwo->getErrorOutput());
            $this->assertSame(1, (int) DB::table('grading_dispatch_outbox')
                ->where('submission_id', $submission->id)
                ->value('attempts'));
            $this->assertSame('published', DB::table('grading_dispatch_outbox')
                ->where('submission_id', $submission->id)
                ->value('status'));
            $this->assertSame(1, $this->queueMetric($queueUrl, 'ApproximateNumberOfMessages'));
        } finally {
            $this->deleteQueueAndMessages($queueUrl);
        }
    }

    public function test_worker_redelivery_after_result_commit_before_ack_is_idempotent(): void
    {
        $this->requireIntegrationEnvironment();
        $queueName = 'grading-it-'.Str::lower(Str::random(10));
        $queueUrl = $this->createQueue($queueName);
        $this->useSqsTransport($queueName);
        $submission = $this->submittedMultipleChoiceAssessment();
        $publishCounts = app(SqsOutboxPublisher::class)->publishGradingBatch(1);
        $this->assertSame(['published' => 1, 'retried' => 0, 'failed' => 0], $publishCounts);
        $this->assertSame(1, $this->queueMetric($queueUrl, 'ApproximateNumberOfMessages'));

        try {
            $firstWorker = $this->artisanProcess([
                'queue:work', 'grading_sqs', '--queue='.$queueName, '--once', '--tries=0', '--timeout=45',
            ], $queueName, [
                'GRADING_FAULT_INJECTION_ENABLED' => 'true',
                'GRADING_FAULT_INJECTION_POINT' => 'after_result_commit_before_ack',
                'GRADING_FAULT_INJECTION_SUBMISSION_ID' => (string) $submission->id,
                'GRADING_RETRY_BACKOFF_BASE_SECONDS' => '1',
                'GRADING_RETRY_BACKOFF_CAP_SECONDS' => '1',
            ]);
            $firstWorker->mustRun();
            $this->assertSame(
                SubmissionStatus::Graded->value,
                $submission->fresh()->status->value,
                $firstWorker->getOutput().$firstWorker->getErrorOutput(),
            );
            $this->assertSame(1, DB::table('results')->where('submission_id', $submission->id)->count());
            $this->assertSame('processed', DB::table('grading_dispatch_outbox')
                ->where('submission_id', $submission->id)
                ->value('status'));

            sleep(2);
            $secondWorker = $this->artisanProcess([
                'queue:work', 'grading_sqs', '--queue='.$queueName, '--once', '--tries=0', '--timeout=45',
            ], $queueName);
            $secondWorker->mustRun();

            $this->assertSame(1, DB::table('results')->where('submission_id', $submission->id)->count());
            $this->assertSame(0, $this->queueMetric($queueUrl, 'ApproximateNumberOfMessages'));
            $this->assertSame(0, $this->queueMetric($queueUrl, 'ApproximateNumberOfMessagesNotVisible'));
        } finally {
            $this->deleteQueueAndMessages($queueUrl);
        }
    }

    private function requireIntegrationEnvironment(): void
    {
        if (env('RUN_SQS_WORKER_INTEGRATION') !== '1') {
            $this->markTestSkipped('Run with RUN_SQS_WORKER_INTEGRATION=1 against isolated MySQL and ElasticMQ.');
        }
    }

    private function useSqsTransport(string $queueName): void
    {
        config([
            'grading.transport' => 'sqs',
            'grading.queue' => $queueName,
            'grading.sqs.queue' => $queueName,
            'queue.connections.grading_sqs.endpoint' => env('GRADING_SQS_ENDPOINT', 'http://elasticmq:9324'),
            'queue.connections.grading_sqs.prefix' => env(
                'GRADING_SQS_URL_PREFIX',
                'http://elasticmq:9324/000000000000',
            ),
            'queue.connections.grading_sqs.key' => 'test',
            'queue.connections.grading_sqs.secret' => 'test',
        ]);
        DB::table('grading_transport_state')->where('id', 1)->update(['transport' => 'sqs']);
    }

    private function createQueue(string $queueName): string
    {
        $queue = Queue::connection('grading_sqs');
        $this->assertInstanceOf(SqsQueue::class, $queue);
        $client = $queue->getSqs();
        $url = $client->createQueue(['QueueName' => $queueName])['QueueUrl'];
        $client->setQueueAttributes([
            'QueueUrl' => $url,
            'Attributes' => [
                'VisibilityTimeout' => '90',
                'ReceiveMessageWaitTimeSeconds' => '0',
                'MessageRetentionPeriod' => '600',
            ],
        ]);

        return $url;
    }

    private function queueMetric(string $queueUrl, string $attribute): int
    {
        $queue = Queue::connection('grading_sqs');
        $attributes = $queue->getSqs()->getQueueAttributes([
            'QueueUrl' => $queueUrl,
            'AttributeNames' => [$attribute],
        ])['Attributes'];

        return (int) ($attributes[$attribute] ?? 0);
    }

    private function deleteQueueAndMessages(string $queueUrl): void
    {
        $queue = Queue::connection('grading_sqs');
        $client = $queue->getSqs();
        for ($count = 0; $count < 10; $count++) {
            $messages = $client->receiveMessage([
                'QueueUrl' => $queueUrl,
                'WaitTimeSeconds' => 0,
            ])['Messages'] ?? [];
            if ($messages === []) {
                break;
            }
            foreach ($messages as $message) {
                $client->deleteMessage([
                    'QueueUrl' => $queueUrl,
                    'ReceiptHandle' => $message['ReceiptHandle'],
                ]);
            }
        }
        $client->deleteQueue(['QueueUrl' => $queueUrl]);
    }

    /**
     * @param  list<string>  $arguments
     * @param  array<string, string>  $overrides
     */
    private function artisanProcess(array $arguments, string $queueName, array $overrides = []): Process
    {
        $environment = getenv();
        if (! is_array($environment)) {
            $environment = [];
        }
        $environment = array_merge($environment, [
            'APP_ENV' => 'testing',
            'DB_CONNECTION' => 'mysql',
            'DB_HOST' => (string) env('DB_HOST', 'mysql'),
            'DB_PORT' => (string) env('DB_PORT', '3306'),
            'DB_DATABASE' => (string) env('DB_DATABASE', 'ltidemo_grading_test'),
            'DB_USERNAME' => (string) env('DB_USERNAME', 'ltidemo_test'),
            'DB_PASSWORD' => (string) env('DB_PASSWORD', ''),
            'GRADING_TRANSPORT' => 'sqs',
            'GRADING_SQS_ACCESS_KEY' => 'test',
            'GRADING_SQS_SECRET_KEY' => 'test',
            'GRADING_SQS_ENDPOINT' => (string) env('GRADING_SQS_ENDPOINT', 'http://elasticmq:9324'),
            'GRADING_SQS_URL_PREFIX' => (string) env(
                'GRADING_SQS_URL_PREFIX',
                'http://elasticmq:9324/000000000000',
            ),
            'GRADING_SQS_QUEUE' => $queueName,
            'GRADING_PROVIDER' => 'local',
            'QUEUE_CONNECTION' => 'database',
        ], $overrides);

        return new Process(
            [PHP_BINARY, 'artisan', ...$arguments],
            base_path(),
            $environment,
            timeout: 90,
        );
    }

    private function submittedMultipleChoiceAssessment(): Submission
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
        ]);
        $question = Question::factory()->create([
            'assessment_version_id' => $version->id,
            'type' => QuestionType::MultipleChoice,
            'position' => 1,
            'points' => '1.00',
            'is_required' => true,
        ]);
        $correctOption = QuestionOption::factory()->create([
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
        Answer::factory()->create([
            'submission_id' => $submission->id,
            'assessment_version_id' => $version->id,
            'question_id' => $question->id,
            'question_type' => QuestionType::MultipleChoice->value,
            'selected_option_id' => $correctOption->id,
            'response_text' => null,
        ]);

        app(StudentAssessmentService::class)->submit((int) $submission->id, (int) $submission->student_id);

        return $submission;
    }
}
