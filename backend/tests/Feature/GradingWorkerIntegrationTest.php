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
use App\Models\Result;
use App\Models\Submission;
use App\Services\StudentAssessmentService;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class GradingWorkerIntegrationTest extends TestCase
{
    public function test_independent_mysql_workers_recover_an_interrupted_claim_and_deduplicate_delivery(): void
    {
        if (
            env('GRADING_WORKER_INTEGRATION') !== '1'
            || DB::connection()->getDriverName() !== 'mysql'
            || config('database.connections.mysql.database') !== 'ltidemo_grading_test'
        ) {
            $this->markTestSkipped('Requires the disposable ltidemo_grading_test MySQL database.');
        }

        Artisan::call('migrate', ['--force' => true]);
        $assessment = Assessment::factory()->create(['status' => AssessmentStatus::Published]);
        $version = AssessmentVersion::factory()->create([
            'assessment_id' => $assessment->id,
            'version_number' => 1,
            'status' => AssessmentVersionStatus::Published,
            'published_at' => now(),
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
        $submission = Submission::factory()->create([
            'assessment_id' => $assessment->id,
            'assessment_version_id' => $version->id,
            'status' => SubmissionStatus::InProgress,
            'submitted_at' => null,
        ]);
        Answer::factory()->create([
            'submission_id' => $submission->id,
            'assessment_version_id' => $version->id,
            'question_id' => $question->id,
            'question_type' => QuestionType::MultipleChoice,
            'selected_option_id' => $correctOption->id,
            'response_text' => null,
        ]);

        $existingJobIds = DB::table('jobs')->pluck('id')->all();
        $this->assertSame(0, DB::table('jobs')->where('queue', 'grading')->count());
        $submissions = [$submission];
        try {
            app(StudentAssessmentService::class)->submit(
                (int) $submission->id,
                (int) $submission->student_id,
            );
            [$killedWorker, $killedPipes] = $this->startCommand([
                'queue:work',
                'database',
                '--queue=grading',
                '--max-jobs=1',
                '--timeout=45',
                '--tries=15',
                '--no-interaction',
            ], [
                'APP_ENV' => 'testing',
                'DB_CONNECTION' => 'mysql',
                'DB_DATABASE' => 'ltidemo_grading_test',
                'GRADING_FAULT_INJECTION_ENABLED' => 'true',
                'GRADING_FAULT_INJECTION_POINT' => 'terminate_after_claim',
                'GRADING_FAULT_INJECTION_SUBMISSION_ID' => (string) $submission->id,
            ]);
            fclose($killedPipes[0]);
            stream_get_contents($killedPipes[1]);
            stream_get_contents($killedPipes[2]);
            fclose($killedPipes[1]);
            fclose($killedPipes[2]);
            $this->assertNotSame(0, proc_close($killedWorker), 'The configured worker should be terminated after claiming.');

            $submission->refresh()->forceFill([
                'grading_claimed_at' => now()->subMinutes(2),
                'grading_last_dispatched_at' => now()->subMinutes(10),
            ])->save();
            DB::table('jobs')->where('queue', 'grading')->delete();
            DB::table('jobs')->where('queue', 'grading')->update([
                'reserved_at' => now()->subMinutes(2)->timestamp,
            ]);

            $recoveries = [
                $this->startCommand(['grading:recover', '--limit=100']),
                $this->startCommand(['grading:recover', '--limit=100']),
            ];
            foreach ($recoveries as [$process, $pipes]) {
                $stdout = stream_get_contents($pipes[1]);
                $stderr = stream_get_contents($pipes[2]);
                fclose($pipes[1]);
                fclose($pipes[2]);
                $exitCode = proc_close($process);
                $this->assertSame(0, $exitCode, trim($stdout."\n".$stderr));
            }
            $this->assertSame(1, DB::table('jobs')->where('queue', 'grading')->count());

            $workers = [$this->startWorker(), $this->startWorker()];
            foreach ($workers as [$process, $pipes]) {
                $stdout = stream_get_contents($pipes[1]);
                $stderr = stream_get_contents($pipes[2]);
                fclose($pipes[1]);
                fclose($pipes[2]);
                $exitCode = proc_close($process);
                $this->assertSame(0, $exitCode, trim($stdout."\n".$stderr));
            }

            $submission->refresh();
            $this->assertSame(SubmissionStatus::Graded, $submission->status);
            $this->assertSame(1, Result::query()->where('submission_id', $submission->id)->count());
            $this->assertSame(
                1,
                DB::table('question_grading_outcomes')
                    ->where('submission_id', $submission->id)
                    ->count(),
            );
            $this->assertGreaterThanOrEqual(2, $submission->grading_attempts);

            $firstRunJobs = DB::table('jobs')->where('queue', 'grading');
            if ($existingJobIds !== []) {
                $firstRunJobs->whereNotIn('id', $existingJobIds);
            }
            $firstRunJobs->delete();

            $submittedAgain = Submission::factory()->create([
                'assessment_id' => $assessment->id,
                'assessment_version_id' => $version->id,
                'status' => SubmissionStatus::InProgress,
                'submitted_at' => null,
            ]);
            $submissions[] = $submittedAgain;
            Answer::factory()->create([
                'submission_id' => $submittedAgain->id,
                'assessment_version_id' => $version->id,
                'question_id' => $question->id,
                'question_type' => QuestionType::MultipleChoice,
                'selected_option_id' => $correctOption->id,
                'response_text' => null,
            ]);
            app(StudentAssessmentService::class)->submit(
                (int) $submittedAgain->id,
                (int) $submittedAgain->student_id,
            );
            [$committedWorker, $committedPipes] = $this->startCommand([
                'queue:work',
                'database',
                '--queue=grading',
                '--max-jobs=1',
                '--timeout=45',
                '--tries=15',
                '--no-interaction',
            ], [
                'APP_ENV' => 'testing',
                'DB_CONNECTION' => 'mysql',
                'DB_DATABASE' => 'ltidemo_grading_test',
                'GRADING_FAULT_INJECTION_ENABLED' => 'true',
                'GRADING_FAULT_INJECTION_POINT' => 'terminate_after_result_commit_before_ack',
                'GRADING_FAULT_INJECTION_SUBMISSION_ID' => (string) $submittedAgain->id,
            ]);
            fclose($committedPipes[0]);
            stream_get_contents($committedPipes[1]);
            stream_get_contents($committedPipes[2]);
            fclose($committedPipes[1]);
            fclose($committedPipes[2]);
            $this->assertNotSame(0, proc_close($committedWorker), 'The configured worker should stop before queue acknowledgement.');
            $this->assertSame(SubmissionStatus::Graded, $submittedAgain->fresh()?->status);
            $this->assertSame(1, Result::query()->where('submission_id', $submittedAgain->id)->count());

            DB::table('jobs')->where('queue', 'grading')->update([
                'reserved_at' => now()->subMinutes(2)->timestamp,
            ]);
            [$redelivery, $redeliveryPipes] = $this->startCommand([
                'queue:work',
                'database',
                '--queue=grading',
                '--once',
                '--timeout=45',
                '--tries=15',
                '--no-interaction',
            ], [
                'APP_ENV' => 'testing',
                'DB_CONNECTION' => 'mysql',
                'DB_DATABASE' => 'ltidemo_grading_test',
                'GRADING_FAULT_INJECTION_ENABLED' => 'false',
            ]);
            fclose($redeliveryPipes[0]);
            $redeliveryStdout = stream_get_contents($redeliveryPipes[1]);
            $redeliveryStderr = stream_get_contents($redeliveryPipes[2]);
            fclose($redeliveryPipes[1]);
            fclose($redeliveryPipes[2]);
            $this->assertSame(0, proc_close($redelivery), trim($redeliveryStdout."\n".$redeliveryStderr));
            $this->assertSame(1, Result::query()->where('submission_id', $submittedAgain->id)->count());
        } finally {
            $newJobQuery = DB::table('jobs');
            if ($existingJobIds !== []) {
                $newJobQuery->whereNotIn('id', $existingJobIds);
            }
            $newJobQuery->delete();
            $submissionIds = collect($submissions)->pluck('id')->all();
            DB::table('grading_events')->whereIn('submission_id', $submissionIds)->delete();
            DB::table('question_grading_outcomes')->whereIn('submission_id', $submissionIds)->delete();
            DB::table('results')->whereIn('submission_id', $submissionIds)->delete();
            DB::table('answers')->whereIn('submission_id', $submissionIds)->delete();
            DB::table('submission_answer_states')->whereIn('submission_id', $submissionIds)->delete();
            DB::table('submission_answer_mutations')->whereIn('submission_id', $submissionIds)->delete();
            DB::table('submission_start_requests')->whereIn('submission_id', $submissionIds)->delete();
            DB::table('assessment_completion_outbox')->whereIn('submission_id', $submissionIds)->delete();
            DB::table('grading_dispatch_outbox')->whereIn('submission_id', $submissionIds)->delete();
            DB::table('submissions')->whereIn('id', $submissionIds)->delete();
            DB::table('question_options')->where('question_id', $question->id)->delete();
            DB::table('questions')->where('id', $question->id)->delete();
            DB::table('assessment_versions')->where('id', $version->id)->delete();
            DB::table('assessments')->where('id', $assessment->id)->delete();
        }
    }

    /**
     * @return array{resource, array<int, resource>}
     */
    private function startWorker(): array
    {
        return $this->startCommand([
            'queue:work',
            'database',
            '--queue=grading',
            '--once',
            '--timeout=45',
            '--tries=15',
            '--no-interaction',
        ]);
    }

    /**
     * @param  list<string>  $arguments
     * @return array{resource, array<int, resource>}
     */
    private function startCommand(array $arguments, array $environment = []): array
    {
        $pipes = [];
        $inheritedEnvironment = getenv();
        $process = proc_open([
            PHP_BINARY,
            base_path('artisan'),
            ...$arguments,
        ], [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ], $pipes, base_path(), array_merge(
            is_array($inheritedEnvironment) ? $inheritedEnvironment : [],
            $_ENV,
            $environment,
        ));

        if (! is_resource($process)) {
            $this->fail('Could not start an independent Laravel queue worker.');
        }

        return [$process, $pipes];
    }
}
