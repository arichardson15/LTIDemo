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
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class StudentAssessmentConcurrencyTest extends TestCase
{
    use RefreshDatabase;

    public function test_concurrent_start_requests_create_only_one_active_attempt(): void
    {
        $this->requireMySql();
        [$administrator, $assessment, , , $student] = $this->publishedAssessment();
        $this->commitFixtureForIndependentProcesses();

        try {
            $results = $this->runConcurrently([
                [
                    'operation' => 'start',
                    'assessment_id' => $assessment->id,
                    'student_id' => $student->id,
                    'request_uuid' => (string) Str::uuid(),
                ],
                [
                    'operation' => 'start',
                    'assessment_id' => $assessment->id,
                    'student_id' => $student->id,
                    'request_uuid' => (string) Str::uuid(),
                ],
            ]);

            $this->assertCount(2, array_filter(
                $results,
                fn (Process $process): bool => $process->isSuccessful(),
            ));
            $this->assertDatabaseCount('submissions', 1);
            $submission = Submission::query()->firstOrFail();
            $this->assertSame(1, $submission->attempt_number);
            $this->assertSame(SubmissionStatus::InProgress, $submission->status);
            $this->assertSame($student->id, $submission->active_student_id);
            $this->assertSame($assessment->id, $submission->active_assessment_id);
            $this->assertDatabaseCount('submission_start_requests', 2);
        } finally {
            $this->cleanupFixture($assessment, [$administrator, $student]);
        }
    }

    public function test_concurrent_answer_save_and_finalization_leave_a_consistent_terminal_submission(): void
    {
        $this->requireMySql();
        [$administrator, $assessment, $version, $question, $student, $correctOption, $otherOption] =
            $this->publishedAssessment();
        $submission = Submission::factory()->create([
            'assessment_id' => $assessment->id,
            'assessment_version_id' => $version->id,
            'student_id' => $student->id,
            'attempt_number' => 1,
        ]);
        Answer::query()->create([
            'submission_id' => $submission->id,
            'assessment_version_id' => $version->id,
            'question_id' => $question->id,
            'question_type' => QuestionType::MultipleChoice,
            'selected_option_id' => $correctOption->id,
            'response_text' => null,
        ]);
        $this->commitFixtureForIndependentProcesses();

        try {
            $results = $this->runConcurrently([
                [
                    'operation' => 'save',
                    'submission_id' => $submission->id,
                    'student_id' => $student->id,
                    'question_id' => $question->id,
                    'payload' => [
                        'revision' => 0,
                        'mutation_uuid' => (string) Str::uuid(),
                        'selected_option_id' => $otherOption->id,
                        'response_text' => null,
                    ],
                ],
                [
                    'operation' => 'submit',
                    'submission_id' => $submission->id,
                    'student_id' => $student->id,
                ],
            ]);

            $successfulOperations = array_filter(
                $results,
                fn (Process $process): bool => $process->isSuccessful(),
            );
            $conflictedOperations = array_filter(
                $results,
                fn (Process $process): bool => $process->getExitCode() === 20,
            );
            $this->assertContains(count($successfulOperations), [1, 2]);
            $this->assertCount(2, $successfulOperations + $conflictedOperations);
            $this->assertSame(SubmissionStatus::Submitted, $submission->fresh()->status);
            $this->assertNotNull($submission->fresh()->submitted_at);
            $this->assertNull($submission->fresh()->active_student_id);
            $this->assertNull($submission->fresh()->active_assessment_id);
            $this->assertSame(1, Answer::query()
                ->where('submission_id', $submission->id)
                ->where('question_id', $question->id)
                ->count());
        } finally {
            $this->cleanupFixture($assessment, [$administrator, $student]);
        }
    }

    public function test_concurrent_saves_for_one_question_cannot_overwrite_each_other(): void
    {
        $this->requireMySql();
        [$administrator, $assessment, $version, $question, $student, $correctOption, $otherOption] =
            $this->publishedAssessment();
        $submission = Submission::factory()->create([
            'assessment_id' => $assessment->id,
            'assessment_version_id' => $version->id,
            'student_id' => $student->id,
            'attempt_number' => 1,
        ]);
        $this->commitFixtureForIndependentProcesses();

        try {
            $results = $this->runConcurrently([
                [
                    'operation' => 'save',
                    'submission_id' => $submission->id,
                    'student_id' => $student->id,
                    'question_id' => $question->id,
                    'payload' => [
                        'revision' => 0,
                        'mutation_uuid' => (string) Str::uuid(),
                        'selected_option_id' => $correctOption->id,
                        'response_text' => null,
                    ],
                ],
                [
                    'operation' => 'save',
                    'submission_id' => $submission->id,
                    'student_id' => $student->id,
                    'question_id' => $question->id,
                    'payload' => [
                        'revision' => 0,
                        'mutation_uuid' => (string) Str::uuid(),
                        'selected_option_id' => $otherOption->id,
                        'response_text' => null,
                    ],
                ],
            ]);

            $this->assertCount(1, array_filter(
                $results,
                fn (Process $process): bool => $process->isSuccessful(),
            ));
            $this->assertCount(1, array_filter(
                $results,
                fn (Process $process): bool => $process->getExitCode() === 20,
            ));
            $this->assertDatabaseCount('answers', 1);
            $this->assertDatabaseHas('submission_answer_states', [
                'submission_id' => $submission->id,
                'question_id' => $question->id,
                'revision' => 1,
            ]);
            $this->assertDatabaseCount('submission_answer_mutations', 1);
        } finally {
            $this->cleanupFixture($assessment, [$administrator, $student]);
        }
    }

    public function test_independent_students_save_without_assessment_or_version_row_locks(): void
    {
        $this->requireMySql();
        [$administrator, $assessment, $version, $question, $firstStudent, $correctOption, $otherOption] =
            $this->publishedAssessment();
        $secondStudent = User::factory()->student()->create();
        $submissions = [
            Submission::factory()->create([
                'assessment_id' => $assessment->id,
                'assessment_version_id' => $version->id,
                'student_id' => $firstStudent->id,
                'attempt_number' => 1,
            ]),
            Submission::factory()->create([
                'assessment_id' => $assessment->id,
                'assessment_version_id' => $version->id,
                'student_id' => $secondStudent->id,
                'attempt_number' => 1,
            ]),
        ];
        $this->commitFixtureForIndependentProcesses();

        $gate = tempnam(sys_get_temp_dir(), 'lti-student-lock-');
        if ($gate === false) {
            $this->fail('Unable to create the worker-start marker.');
        }
        unlink($gate);
        $processes = [];

        try {
            DB::beginTransaction();
            Assessment::query()->whereKey($assessment->id)->lockForUpdate()->firstOrFail();
            AssessmentVersion::query()->whereKey($version->id)->lockForUpdate()->firstOrFail();

            foreach ($submissions as $index => $submission) {
                $student = $index === 0 ? $firstStudent : $secondStudent;
                $process = $this->createWorker([
                    'operation' => 'save',
                    'submission_id' => $submission->id,
                    'student_id' => $student->id,
                    'question_id' => $question->id,
                    'payload' => [
                        'revision' => 0,
                        'mutation_uuid' => (string) Str::uuid(),
                        'selected_option_id' => $otherOption->id,
                        'response_text' => null,
                    ],
                ], null, $gate.'.'.$index);
                $process->start();
                $processes[] = $process;
            }

            $deadline = microtime(true) + 5;
            while (
                (! file_exists($gate.'.0') || ! file_exists($gate.'.1'))
                && microtime(true) < $deadline
            ) {
                usleep(1000);
            }
            $this->assertFileExists($gate.'.0');
            $this->assertFileExists($gate.'.1');

            $deadline = microtime(true) + 3;
            while (
                ($processes[0]->isRunning() || $processes[1]->isRunning())
                && microtime(true) < $deadline
            ) {
                usleep(1000);
            }
            $finishedWhileLifecycleRowsWereLocked = ! $processes[0]->isRunning()
                && ! $processes[1]->isRunning();

            DB::commit();
            foreach ($processes as $process) {
                $process->wait();
                $this->assertTrue(
                    $process->isSuccessful(),
                    $process->getErrorOutput().$process->getOutput(),
                );
            }
            $this->assertTrue(
                $finishedWhileLifecycleRowsWereLocked,
                'Answer saves blocked on assessment lifecycle rows.',
            );
            $this->assertSame(2, DB::table('answers')
                ->whereIn('submission_id', array_map(fn (Submission $item): int => $item->id, $submissions))
                ->count());
        } finally {
            if (DB::transactionLevel() > 0) {
                DB::rollBack();
            }
            foreach ($processes as $process) {
                if ($process->isRunning()) {
                    $process->stop(1);
                }
            }
            @unlink($gate);
            @unlink($gate.'.0');
            @unlink($gate.'.1');
            $this->cleanupFixture($assessment, [$administrator, $firstStudent, $secondStudent]);
        }
    }

    /**
     * @return array{User, Assessment, AssessmentVersion, Question, User, QuestionOption, QuestionOption}
     */
    private function publishedAssessment(): array
    {
        $administrator = User::factory()->administrator()->create();
        $student = User::factory()->student()->create();
        $assessment = Assessment::factory()->create([
            'created_by' => $administrator->id,
            'status' => AssessmentStatus::Published,
        ]);
        $version = AssessmentVersion::factory()->create([
            'assessment_id' => $assessment->id,
            'created_by' => $administrator->id,
            'version_number' => 1,
            'status' => AssessmentVersionStatus::Published,
            'published_at' => now(),
        ]);
        $question = Question::factory()->create([
            'assessment_version_id' => $version->id,
            'type' => QuestionType::MultipleChoice,
            'position' => 1,
            'is_required' => true,
        ]);
        $correctOption = QuestionOption::factory()->correct()->create([
            'assessment_version_id' => $version->id,
            'question_id' => $question->id,
            'position' => 1,
        ]);
        $otherOption = QuestionOption::factory()->create([
            'assessment_version_id' => $version->id,
            'question_id' => $question->id,
            'position' => 2,
        ]);

        return [
            $administrator,
            $assessment,
            $version,
            $question,
            $student,
            $correctOption,
            $otherOption,
        ];
    }

    private function requireMySql(): void
    {
        if (DB::connection()->getDriverName() !== 'mysql') {
            $this->markTestSkipped('Independent-process concurrency checks require isolated MySQL 8.4.');
        }
    }

    /**
     * @param  array<string, mixed>  $operation
     * @return array<int, Process>
     */
    private function runConcurrently(array $operations): array
    {
        $gate = tempnam(sys_get_temp_dir(), 'lti-student-race-');
        if ($gate === false) {
            $this->fail('Unable to create a concurrency test gate.');
        }
        file_put_contents($gate, 'wait');

        $processes = [];
        try {
            foreach ($operations as $operation) {
                $process = $this->createWorker($operation, $gate);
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
     */
    private function createWorker(
        array $operation,
        ?string $gate,
        ?string $startedFile = null,
    ): Process {
        $connection = config('database.connections.mysql');
        $environment = [
            'APP_ENV' => 'testing',
            'APP_KEY' => (string) config('app.key'),
            'DB_CONNECTION' => 'mysql',
            'DB_HOST' => (string) $connection['host'],
            'DB_PORT' => (string) $connection['port'],
            'DB_DATABASE' => (string) $connection['database'],
            'DB_USERNAME' => (string) $connection['username'],
            'DB_PASSWORD' => (string) $connection['password'],
            'STUDENT_APP_AUTOLOAD' => base_path('vendor/autoload.php'),
            'STUDENT_APP_BOOTSTRAP' => base_path('bootstrap/app.php'),
            'STUDENT_TEST_GATE' => $gate ?? '',
            'STUDENT_TEST_STARTED_FILE' => $startedFile ?? '',
            'STUDENT_TEST_OPERATION' => (string) $operation['operation'],
            'STUDENT_TEST_ASSESSMENT_ID' => (string) ($operation['assessment_id'] ?? ''),
            'STUDENT_TEST_SUBMISSION_ID' => (string) ($operation['submission_id'] ?? ''),
            'STUDENT_TEST_STUDENT_ID' => (string) ($operation['student_id'] ?? ''),
            'STUDENT_TEST_QUESTION_ID' => (string) ($operation['question_id'] ?? ''),
            'STUDENT_TEST_REQUEST_UUID' => (string) ($operation['request_uuid'] ?? ''),
            'STUDENT_TEST_PAYLOAD' => json_encode(
                $operation['payload'] ?? [],
                JSON_THROW_ON_ERROR,
            ),
        ];

        return new Process(
            [PHP_BINARY, '-r', $this->workerScript()],
            base_path(),
            $environment,
        );
    }

    private function workerScript(): string
    {
        return <<<'PHP'
            require getenv('STUDENT_APP_AUTOLOAD');
            $application = require getenv('STUDENT_APP_BOOTSTRAP');
            $application->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

            $gate = getenv('STUDENT_TEST_GATE');
            if ($gate !== '') {
                $deadline = microtime(true) + 10;
                while (file_get_contents($gate) !== 'go') {
                    if (microtime(true) > $deadline) {
                        fwrite(STDERR, 'Timed out waiting for the worker barrier.');
                        exit(91);
                    }
                    usleep(1000);
                }
            }

            $startedFile = getenv('STUDENT_TEST_STARTED_FILE');
            if ($startedFile !== '') {
                file_put_contents($startedFile, 'started');
            }

            $service = app(App\Services\StudentAssessmentService::class);
            $operation = getenv('STUDENT_TEST_OPERATION');

            try {
                if ($operation === 'start') {
                    $service->startOrResume(
                        App\Models\Assessment::query()->findOrFail(
                            (int) getenv('STUDENT_TEST_ASSESSMENT_ID'),
                        ),
                        App\Models\User::query()->findOrFail(
                            (int) getenv('STUDENT_TEST_STUDENT_ID'),
                        ),
                        getenv('STUDENT_TEST_REQUEST_UUID'),
                    );
                } elseif ($operation === 'save') {
                    $service->saveAnswer(
                        (int) getenv('STUDENT_TEST_SUBMISSION_ID'),
                        (int) getenv('STUDENT_TEST_STUDENT_ID'),
                        (int) getenv('STUDENT_TEST_QUESTION_ID'),
                        json_decode(
                            getenv('STUDENT_TEST_PAYLOAD'),
                            true,
                            512,
                            JSON_THROW_ON_ERROR,
                        ),
                    );
                } elseif ($operation === 'submit') {
                    $service->submit(
                        (int) getenv('STUDENT_TEST_SUBMISSION_ID'),
                        (int) getenv('STUDENT_TEST_STUDENT_ID'),
                    );
                } else {
                    throw new RuntimeException('Unknown worker operation.');
                }

                echo 'success';
            } catch (App\Exceptions\SubmissionConflictException $exception) {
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

    /**
     * @param  array<int, User>  $users
     */
    private function cleanupFixture(Assessment $assessment, array $users): void
    {
        $submissionIds = DB::table('submissions')
            ->where('assessment_id', $assessment->id)
            ->pluck('id');
        DB::table('grading_events')->whereIn('submission_id', $submissionIds)->delete();
        DB::table('answers')->whereIn('submission_id', $submissionIds)->delete();
        DB::table('submissions')->where('assessment_id', $assessment->id)->delete();
        DB::table('assessments')->where('id', $assessment->id)->delete();
        DB::table('users')->whereIn(
            'id',
            array_map(fn (User $user): int => $user->id, $users),
        )->delete();
    }
}
