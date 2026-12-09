<?php

namespace Tests\Feature;

use App\Enums\AssessmentStatus;
use App\Enums\AssessmentVersionStatus;
use App\Enums\QuestionType;
use App\Models\Assessment;
use App\Models\AssessmentVersion;
use App\Models\Question;
use App\Models\QuestionOption;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class AssessmentManagementConcurrencyTest extends TestCase
{
    use RefreshDatabase;

    public function test_concurrent_draft_creation_leaves_only_one_active_draft(): void
    {
        $this->requireMySql();
        [$administrator, $assessment] = $this->publishedAssessment();
        $this->commitFixtureForIndependentProcesses();

        try {
            $processes = $this->runConcurrently([
                ['operation' => 'create', 'assessment_id' => $assessment->id, 'user_id' => $administrator->id],
                ['operation' => 'create', 'assessment_id' => $assessment->id, 'user_id' => $administrator->id],
            ]);

            $this->assertSame(1, count(array_filter(
                $processes,
                fn (Process $process): bool => $process->isSuccessful(),
            )));
            $this->assertSame(1, count(array_filter(
                $processes,
                fn (Process $process): bool => $process->getExitCode() === 20,
            )));
            $this->assertSame(1, $assessment->versions()
                ->where('status', AssessmentVersionStatus::Draft)
                ->whereNull('discarded_at')
                ->count());
            $this->assertSame(2, (int) $assessment->versions()->max('version_number'));
        } finally {
            $this->cleanupFixture($assessment, $administrator);
        }
    }

    public function test_concurrent_publication_and_draft_update_are_serialized(): void
    {
        $this->requireMySql();
        [$administrator, $assessment, $draft] = $this->assessmentWithDraft();
        $this->commitFixtureForIndependentProcesses();

        try {
            $results = $this->runConcurrently([
                [
                    'operation' => 'publish',
                    'assessment_id' => $assessment->id,
                    'version_id' => $draft->id,
                    'lock_version' => 1,
                ],
                [
                    'operation' => 'update',
                    'assessment_id' => $assessment->id,
                    'version_id' => $draft->id,
                    'lock_version' => 1,
                    'payload' => $this->updatePayload(),
                ],
            ]);

            $this->assertSame(1, count(array_filter(
                $results,
                fn (Process $process): bool => $process->isSuccessful(),
            )));
            $this->assertSame(1, count(array_filter(
                $results,
                fn (Process $process): bool => $process->getExitCode() === 20,
            )));

            $freshDraft = $draft->fresh(['questions']);
            if ($freshDraft->status === AssessmentVersionStatus::Published) {
                $this->assertSame('Original draft question', $freshDraft->questions->first()->prompt);
            } else {
                $this->assertSame(AssessmentVersionStatus::Draft, $freshDraft->status);
                $this->assertSame('Updated draft question', $freshDraft->questions->first()->prompt);
            }
        } finally {
            $this->cleanupFixture($assessment, $administrator);
        }
    }

    public function test_concurrent_archiving_and_publication_leave_a_consistent_terminal_state(): void
    {
        $this->requireMySql();
        [$administrator, $assessment, $draft] = $this->assessmentWithDraft();
        $this->commitFixtureForIndependentProcesses();

        try {
            $results = $this->runConcurrently([
                [
                    'operation' => 'archive',
                    'assessment_id' => $assessment->id,
                ],
                [
                    'operation' => 'publish',
                    'assessment_id' => $assessment->id,
                    'version_id' => $draft->id,
                    'lock_version' => 1,
                ],
            ]);

            $this->assertSame(
                AssessmentStatus::Archived,
                $assessment->fresh()->status,
            );
            $this->assertCount(0, $assessment->versions()
                ->where('status', AssessmentVersionStatus::Draft)
                ->whereNull('discarded_at')
                ->get());

            $finalDraft = $draft->fresh();
            $this->assertTrue(
                $finalDraft->status === AssessmentVersionStatus::Published
                || $finalDraft->isDiscarded(),
            );
            $successfulOperations = count(array_filter(
                $results,
                fn (Process $process): bool => $process->isSuccessful(),
            ));
            $this->assertGreaterThanOrEqual(1, $successfulOperations);
            $this->assertLessThanOrEqual(2, $successfulOperations);
        } finally {
            $this->cleanupFixture($assessment, $administrator);
        }
    }

    private function requireMySql(): void
    {
        if (DB::connection()->getDriverName() !== 'mysql') {
            $this->markTestSkipped('Independent-process concurrency checks require the isolated MySQL suite.');
        }
    }

    /**
     * @return array{User, Assessment}
     */
    private function publishedAssessment(): array
    {
        $administrator = User::factory()->administrator()->create();
        $assessment = Assessment::factory()->create([
            'created_by' => $administrator->id,
            'status' => AssessmentStatus::Published,
        ]);
        $version = AssessmentVersion::factory()->create([
            'assessment_id' => $assessment->id,
            'created_by' => $administrator->id,
            'status' => AssessmentVersionStatus::Published,
            'published_at' => now(),
            'version_number' => 1,
        ]);
        $this->createQuestion($version, 'Published question');

        return [$administrator, $assessment];
    }

    /**
     * @return array{User, Assessment, AssessmentVersion}
     */
    private function assessmentWithDraft(): array
    {
        [$administrator, $assessment] = $this->publishedAssessment();
        $draft = AssessmentVersion::factory()->versionNumber(2)->create([
            'assessment_id' => $assessment->id,
            'created_by' => $administrator->id,
            'lock_version' => 1,
        ]);
        $this->createQuestion($draft, 'Original draft question');

        return [$administrator, $assessment, $draft];
    }

    private function createQuestion(AssessmentVersion $version, string $prompt): void
    {
        $question = Question::factory()->create([
            'assessment_version_id' => $version->id,
            'type' => QuestionType::MultipleChoice,
            'prompt' => $prompt,
            'position' => 1,
        ]);
        QuestionOption::factory()->correct()->create([
            'assessment_version_id' => $version->id,
            'question_id' => $question->id,
            'position' => 1,
        ]);
        QuestionOption::factory()->create([
            'assessment_version_id' => $version->id,
            'question_id' => $question->id,
            'position' => 2,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function updatePayload(): array
    {
        return [
            'title' => 'Updated assessment title',
            'description' => 'Assessment description',
            'instructions' => 'Assessment instructions',
            'language_code' => 'en',
            'questions' => [
                [
                    'type' => QuestionType::MultipleChoice->value,
                    'prompt' => 'Updated draft question',
                    'grading_guide' => null,
                    'points' => 1,
                    'position' => 1,
                    'is_required' => true,
                    'options' => [
                        ['option_text' => 'Correct', 'position' => 1, 'is_correct' => true],
                        ['option_text' => 'Incorrect', 'position' => 2, 'is_correct' => false],
                    ],
                ],
            ],
        ];
    }

    /**
     * @param  array<int, array<string, mixed>>  $operations
     * @return array<int, Process>
     */
    private function runConcurrently(array $operations): array
    {
        $gate = tempnam(sys_get_temp_dir(), 'lti-assessment-race-');
        if ($gate === false) {
            $this->fail('Unable to create a concurrency test gate.');
        }
        file_put_contents($gate, 'wait');

        $processes = [];
        try {
            foreach ($operations as $operation) {
                $process = new Process(
                    [PHP_BINARY, '-r', $this->workerScript()],
                    base_path(),
                    $this->workerEnvironment($gate, $operation),
                );
                $process->setTimeout(30);
                $process->start();
                $processes[] = $process;
            }

            file_put_contents($gate, 'go');
            foreach ($processes as $process) {
                $process->wait();
                $this->assertTrue(
                    $process->isSuccessful() || $process->getExitCode() === 20,
                    $process->getErrorOutput().$process->getOutput(),
                );
            }

            return $processes;
        } finally {
            foreach ($processes as $process) {
                if ($process->isRunning()) {
                    $process->stop(1);
                }
            }
            unlink($gate);
        }
    }

    /**
     * @param  array<string, mixed>  $operation
     * @return array<string, string>
     */
    private function workerEnvironment(string $gate, array $operation): array
    {
        $connection = config('database.connections.mysql');

        return [
            'APP_ENV' => 'testing',
            'APP_KEY' => (string) config('app.key'),
            'DB_CONNECTION' => 'mysql',
            'DB_HOST' => (string) $connection['host'],
            'DB_PORT' => (string) $connection['port'],
            'DB_DATABASE' => (string) $connection['database'],
            'DB_USERNAME' => (string) $connection['username'],
            'DB_PASSWORD' => (string) $connection['password'],
            'ASSESSMENT_APP_AUTOLOAD' => base_path('vendor/autoload.php'),
            'ASSESSMENT_APP_BOOTSTRAP' => base_path('bootstrap/app.php'),
            'ASSESSMENT_TEST_BARRIER' => $gate,
            'ASSESSMENT_TEST_OPERATION' => (string) $operation['operation'],
            'ASSESSMENT_TEST_ASSESSMENT_ID' => (string) $operation['assessment_id'],
            'ASSESSMENT_TEST_VERSION_ID' => (string) ($operation['version_id'] ?? ''),
            'ASSESSMENT_TEST_USER_ID' => (string) ($operation['user_id'] ?? ''),
            'ASSESSMENT_TEST_LOCK_VERSION' => (string) ($operation['lock_version'] ?? ''),
            'ASSESSMENT_TEST_PAYLOAD' => json_encode(
                $operation['payload'] ?? [],
                JSON_THROW_ON_ERROR,
            ),
        ];
    }

    private function workerScript(): string
    {
        return <<<'PHP'
            require getenv('ASSESSMENT_APP_AUTOLOAD');
            $application = require getenv('ASSESSMENT_APP_BOOTSTRAP');
            $application->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

            $deadline = microtime(true) + 10;
            while (file_get_contents(getenv('ASSESSMENT_TEST_BARRIER')) !== 'go') {
                if (microtime(true) > $deadline) {
                    fwrite(STDERR, 'Timed out waiting for the worker barrier.');
                    exit(91);
                }
                usleep(1000);
            }

            $assessment = App\Models\Assessment::query()
                ->findOrFail((int) getenv('ASSESSMENT_TEST_ASSESSMENT_ID'));
            $service = app(App\Services\AssessmentManagementService::class);
            $operation = getenv('ASSESSMENT_TEST_OPERATION');

            try {
                if ($operation === 'create') {
                    $user = App\Models\User::query()->findOrFail(
                        (int) getenv('ASSESSMENT_TEST_USER_ID'),
                    );
                    $service->createDraftVersion($assessment, $user);
                } elseif ($operation === 'publish') {
                    $service->publishVersion(
                        $assessment,
                        (int) getenv('ASSESSMENT_TEST_VERSION_ID'),
                        (int) getenv('ASSESSMENT_TEST_LOCK_VERSION'),
                    );
                } elseif ($operation === 'update') {
                    $service->updateDraft(
                        $assessment,
                        (int) getenv('ASSESSMENT_TEST_VERSION_ID'),
                        (int) getenv('ASSESSMENT_TEST_LOCK_VERSION'),
                        json_decode(
                            getenv('ASSESSMENT_TEST_PAYLOAD'),
                            true,
                            512,
                            JSON_THROW_ON_ERROR,
                        ),
                    );
                } elseif ($operation === 'archive') {
                    $service->archiveAssessment($assessment);
                } else {
                    throw new RuntimeException('Unknown worker operation.');
                }

                echo 'success';
            } catch (App\Exceptions\AssessmentConflictException $exception) {
                echo 'conflict:'.$exception->conflictCode;
                exit(20);
            }
            PHP;
    }

    private function commitFixtureForIndependentProcesses(): void
    {
        if (DB::connection()->transactionLevel() > 0) {
            DB::commit();
        }
    }

    private function cleanupFixture(Assessment $assessment, User $administrator): void
    {
        DB::table('assessments')->where('id', $assessment->id)->delete();
        DB::table('users')->where('id', $administrator->id)->delete();
    }
}
