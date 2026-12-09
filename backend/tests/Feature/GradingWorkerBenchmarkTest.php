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
use App\Services\StudentAssessmentService;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class GradingWorkerBenchmarkTest extends TestCase
{
    public function test_synthetic_workload_compares_one_and_three_mysql_workers(): void
    {
        if (
            env('GRADING_BENCHMARK') !== '1'
            || DB::connection()->getDriverName() !== 'mysql'
            || config('database.connections.mysql.database') !== 'ltidemo_grading_test'
        ) {
            $this->markTestSkipped('Requires GRADING_BENCHMARK=1 on the disposable ltidemo_grading_test MySQL database.');
        }

        Artisan::call('migrate', ['--force' => true]);
        $this->assertSame(0, DB::table('jobs')->where('queue', 'grading')->count());
        fake()->seed(20261128);

        foreach ([1, 3] as $workerCount) {
            $cohort = $this->createCohort(30);
            try {
                $startedAt = microtime(true);
                $this->runWorkers($workerCount);
                $elapsed = max(0.001, microtime(true) - $startedAt);
                $this->assertSame(
                    30,
                    Submission::query()
                        ->whereIn('id', $cohort['submission_ids'])
                        ->where('status', SubmissionStatus::Graded)
                        ->count(),
                );

                $latencies = $this->latencies($cohort['submission_ids']);
                $backlog = DB::table('jobs')->where('queue', 'grading')->count();
                $this->assertSame(0, $backlog);
                fwrite(STDOUT, json_encode([
                    'workers' => $workerCount,
                    'submissions' => count($cohort['submission_ids']),
                    'elapsed_seconds' => round($elapsed, 3),
                    'throughput_per_second' => round(30 / $elapsed, 3),
                    'processing_latency_p50_seconds' => $this->percentile($latencies, 0.50),
                    'processing_latency_p95_seconds' => $this->percentile($latencies, 0.95),
                    'end_to_end_latency_p50_seconds' => $this->percentile($latencies, 0.50, 'end_to_end'),
                    'end_to_end_latency_p95_seconds' => $this->percentile($latencies, 0.95, 'end_to_end'),
                    'remaining_backlog' => $backlog,
                ], JSON_THROW_ON_ERROR).PHP_EOL);
            } finally {
                $this->cleanCohort($cohort);
            }
        }
    }

    /**
     * @return array{submission_ids: list<int>, job_ids: list<int>, user_ids: list<int>, assessment_id: int, version_id: int, question_id: int}
     */
    private function createCohort(int $count): array
    {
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

        $submissionIds = [];
        $jobIds = [];
        $userIds = [(int) $assessment->created_by, (int) $version->created_by];
        for ($index = 0; $index < $count; $index++) {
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
            app(StudentAssessmentService::class)->submit(
                (int) $submission->id,
                (int) $submission->student_id,
            );
            $submissionIds[] = (int) $submission->id;
            $jobIds[] = (int) DB::table('jobs')->where('queue', 'grading')->orderByDesc('id')->value('id');
            $userIds[] = (int) $submission->student_id;
        }

        return [
            'submission_ids' => $submissionIds,
            'job_ids' => $jobIds,
            'user_ids' => array_values(array_unique($userIds)),
            'assessment_id' => (int) $assessment->id,
            'version_id' => (int) $version->id,
            'question_id' => (int) $question->id,
        ];
    }

    /**
     * @param  array{submission_ids: list<int>, job_ids: list<int>, user_ids: list<int>, assessment_id: int, version_id: int, question_id: int}  $cohort
     */
    private function cleanCohort(array $cohort): void
    {
        DB::table('grading_events')->whereIn('submission_id', $cohort['submission_ids'])->delete();
        DB::table('question_grading_outcomes')->whereIn('submission_id', $cohort['submission_ids'])->delete();
        DB::table('results')->whereIn('submission_id', $cohort['submission_ids'])->delete();
        DB::table('answers')->whereIn('submission_id', $cohort['submission_ids'])->delete();
        DB::table('submission_answer_states')->whereIn('submission_id', $cohort['submission_ids'])->delete();
        DB::table('submission_answer_mutations')->whereIn('submission_id', $cohort['submission_ids'])->delete();
        DB::table('submission_start_requests')->whereIn('submission_id', $cohort['submission_ids'])->delete();
        DB::table('jobs')->whereIn('id', $cohort['job_ids'])->delete();
        DB::table('submissions')->whereIn('id', $cohort['submission_ids'])->delete();
        DB::table('question_options')->where('question_id', $cohort['question_id'])->delete();
        DB::table('questions')->where('id', $cohort['question_id'])->delete();
        DB::table('assessment_versions')->where('id', $cohort['version_id'])->delete();
        DB::table('assessments')->where('id', $cohort['assessment_id'])->delete();
        DB::table('users')->whereIn('id', $cohort['user_ids'])->delete();
    }

    private function runWorkers(int $workerCount): void
    {
        $workers = [];
        for ($index = 0; $index < $workerCount; $index++) {
            $pipes = [];
            $process = proc_open([
                PHP_BINARY,
                base_path('artisan'),
                'queue:work',
                'database',
                '--queue=grading',
                '--sleep=0',
                '--tries=15',
                '--timeout=45',
                '--stop-when-empty',
                '--no-interaction',
            ], [
                0 => ['pipe', 'r'],
                1 => ['pipe', 'w'],
                2 => ['pipe', 'w'],
            ], $pipes, base_path());
            $this->assertIsResource($process, 'Could not start a benchmark worker.');
            $workers[] = [$process, $pipes];
        }

        foreach ($workers as [$process, $pipes]) {
            fclose($pipes[0]);
            $stdout = stream_get_contents($pipes[1]);
            $stderr = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $this->assertSame(0, proc_close($process), trim($stdout."\n".$stderr));
        }
    }

    /**
     * @param  list<int>  $submissionIds
     * @return array{processing: list<float>, end_to_end: list<float>}
     */
    private function latencies(array $submissionIds): array
    {
        $events = DB::table('grading_events')
            ->join('submissions', 'submissions.id', '=', 'grading_events.submission_id')
            ->whereIn('grading_events.submission_id', $submissionIds)
            ->orderBy('grading_events.id')
            ->get([
                'grading_events.submission_id',
                'grading_events.event_type',
                'grading_events.logical_attempt',
                'grading_events.occurred_at_us',
            ]);
        $starts = [];
        $endToEndStarts = [];
        $latencies = ['processing' => [], 'end_to_end' => []];
        foreach ($events as $event) {
            if ($event->event_type === 'submission_queued') {
                $endToEndStarts[$event->submission_id] = (int) $event->occurred_at_us;
            } elseif ($event->event_type === 'claim_acquired' && $event->logical_attempt !== null) {
                $starts[$event->submission_id.':'.$event->logical_attempt] = (int) $event->occurred_at_us;
            } elseif ($event->event_type === 'grading_completed' && $event->logical_attempt !== null) {
                $key = $event->submission_id.':'.$event->logical_attempt;
                $completedAtUs = (int) $event->occurred_at_us;
                if (isset($starts[$key])) {
                    $latencies['processing'][] = max(0, $completedAtUs - $starts[$key]) / 1_000_000;
                }
                if (isset($endToEndStarts[$event->submission_id])) {
                    $latencies['end_to_end'][] = max(0, $completedAtUs - $endToEndStarts[$event->submission_id]) / 1_000_000;
                }
            }
        }

        return $latencies;
    }

    /**
     * @param  array{processing: list<float>, end_to_end: list<float>}  $latencies
     */
    private function percentile(array $latencies, float $percentile, string $kind = 'processing'): float
    {
        $values = $latencies[$kind];
        sort($values);

        return round($values[(int) floor((count($values) - 1) * $percentile)], 3);
    }
}
