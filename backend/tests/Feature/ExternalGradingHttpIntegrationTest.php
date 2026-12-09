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
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ExternalGradingHttpIntegrationTest extends TestCase
{
    public function test_actual_dotnet_service_grades_a_mysql_submission_exactly_once(): void
    {
        if (
            env('GRADING_REAL_SERVICE') !== '1'
            || DB::connection()->getDriverName() !== 'mysql'
            || config('database.connections.mysql.database') !== 'ltidemo_grading_test'
            || config('grading.provider') !== 'http'
        ) {
            $this->markTestSkipped('Requires the isolated MySQL database and actual .NET grading service.');
        }

        $this->artisan('migrate', ['--force' => true])->assertSuccessful();
        $this->assertSame(0, DB::table('jobs')->where('queue', 'grading')->count());
        Cache::store('database')->forget('grading:external-circuit:v1');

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
            'points' => '1.25',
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
        ]);
        $createdUserIds = array_values(array_unique([
            (int) $assessment->created_by,
            (int) $version->created_by,
            (int) $submission->student_id,
        ]));
        Answer::factory()->create([
            'submission_id' => $submission->id,
            'assessment_version_id' => $version->id,
            'question_id' => $question->id,
            'question_type' => QuestionType::MultipleChoice,
            'selected_option_id' => $correctOption->id,
            'response_text' => null,
        ]);

        try {
            app(StudentAssessmentService::class)->submit(
                (int) $submission->id,
                (int) $submission->student_id,
            );
            [$worker, $pipes] = $this->startWorker();
            fclose($pipes[0]);
            $stdout = stream_get_contents($pipes[1]);
            $stderr = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $this->assertSame(0, proc_close($worker), trim($stdout."\n".$stderr));

            $submission->refresh();
            $this->assertSame(SubmissionStatus::Graded, $submission->status);
            $this->assertSame(1, Result::query()->where('submission_id', $submission->id)->count());
            $this->assertDatabaseHas('results', [
                'submission_id' => $submission->id,
                'score' => '1.25',
                'max_score' => '1.25',
            ]);
            $this->assertSame(
                1,
                DB::table('question_grading_outcomes')->where('submission_id', $submission->id)->count(),
            );
        } finally {
            $jobId = $submission->fresh()?->grading_job_id;
            if ($jobId !== null) {
                DB::table('jobs')->where('id', $jobId)->delete();
            }
            DB::table('grading_events')->where('submission_id', $submission->id)->delete();
            DB::table('question_grading_outcomes')->where('submission_id', $submission->id)->delete();
            DB::table('results')->where('submission_id', $submission->id)->delete();
            DB::table('answers')->where('submission_id', $submission->id)->delete();
            DB::table('submissions')->where('id', $submission->id)->delete();
            DB::table('question_options')->where('question_id', $question->id)->delete();
            DB::table('questions')->where('id', $question->id)->delete();
            DB::table('assessment_versions')->where('id', $version->id)->delete();
            DB::table('assessments')->where('id', $assessment->id)->delete();
            DB::table('users')->whereIn('id', $createdUserIds)->delete();
        }
    }

    /**
     * @return array{resource, array<int, resource>}
     */
    private function startWorker(): array
    {
        $pipes = [];
        $process = proc_open([
            PHP_BINARY,
            base_path('artisan'),
            'queue:work',
            'database',
            '--queue=grading',
            '--once',
            '--timeout=45',
            '--tries=15',
            '--no-interaction',
        ], [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ], $pipes, base_path(), array_merge(
            is_array(getenv()) ? getenv() : [],
            $_ENV,
            ['APP_ENV' => 'testing', 'GRADING_PROVIDER' => 'http'],
        ));

        if (! is_resource($process)) {
            $this->fail('Could not start the external grading integration worker.');
        }

        return [$process, $pipes];
    }
}
