<?php

namespace Tests\Feature;

use App\Enums\SubmissionStatus;
use App\Models\Submission;
use App\Services\GradingCircuitBreaker;
use App\Services\GradingQueueDispatcher;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class GradingCircuitBreakerWorkerIntegrationTest extends TestCase
{
    public function test_worker_termination_during_a_half_open_probe_is_recovered_by_the_probe_lease(): void
    {
        if (
            env('GRADING_CIRCUIT_PROBE_INTEGRATION') !== '1'
            || DB::connection()->getDriverName() !== 'mysql'
            || config('database.connections.mysql.database') !== 'ltidemo_grading_test'
        ) {
            $this->markTestSkipped('Requires the disposable ltidemo_grading_test MySQL database.');
        }

        $this->artisan('migrate', ['--force' => true])->assertSuccessful();
        $this->assertSame(0, DB::table('jobs')->where('queue', 'grading')->count());
        config([
            'grading.circuit_breaker.failure_threshold' => 1,
            'grading.circuit_breaker.cooldown_seconds' => 1,
            'grading.circuit_breaker.probe_lease_seconds' => 3,
        ]);
        Cache::store('database')->forget('grading:external-circuit:v1');

        $submission = Submission::factory()->create([
            'status' => SubmissionStatus::Submitted,
            'submitted_at' => now(),
            'active_student_id' => null,
            'active_assessment_id' => null,
        ]);
        $submissionId = (int) $submission->id;
        $assessmentId = (int) $submission->assessment_id;
        $versionId = (int) $submission->assessment_version_id;
        $createdUserIds = [
            (int) $submission->student_id,
            (int) $submission->assessment->created_by,
            (int) $submission->assessmentVersion->created_by,
        ];
        DB::transaction(function () use ($submission): void {
            app(GradingQueueDispatcher::class)->dispatch($submission);
        });
        $jobId = (int) DB::table('jobs')->where('queue', 'grading')->value('id');
        $breaker = app(GradingCircuitBreaker::class);
        $breaker->recordAvailabilityFailure($breaker->acquirePermit());
        sleep(4);

        try {
            [$terminatedWorker, $terminatedPipes] = $this->startWorker([
                'GRADING_FAULT_INJECTION_ENABLED' => 'true',
                'GRADING_FAULT_INJECTION_POINT' => 'terminate_after_circuit_probe',
                'GRADING_FAULT_INJECTION_SUBMISSION_ID' => (string) $submissionId,
            ]);
            $this->finishWorker($terminatedWorker, $terminatedPipes, expectedExitCode: null);
            $this->assertSame('half_open', $breaker->snapshot()['state']);
            $this->assertNotNull(DB::table('jobs')->where('id', $jobId)->value('reserved_at'));

            sleep(4);
            $abandonedProbe = Cache::store('database')->get('grading:external-circuit:v1');
            $replacementProbe = $breaker->acquirePermit();
            $this->assertTrue($replacementProbe->allowed);
            $this->assertSame('half_open', $replacementProbe->state);
            $this->assertNotSame($abandonedProbe['probe_token'], $replacementProbe->probeToken);
            $this->assertSame(SubmissionStatus::Submitted, $submission->fresh()?->status);
            $this->assertNull($submission->fresh()?->grading_claim_token);
            $this->assertSame(1, DB::table('jobs')->where('id', $jobId)->value('attempts'));
        } finally {
            DB::table('jobs')->where('id', $jobId)->delete();
            DB::table('grading_events')->where('submission_id', $submissionId)->delete();
            DB::table('submissions')->where('id', $submissionId)->delete();
            DB::table('assessment_versions')->where('id', $versionId)->delete();
            DB::table('assessments')->where('id', $assessmentId)->delete();
            DB::table('users')->whereIn('id', $createdUserIds)->delete();
            Cache::store('database')->forget('grading:external-circuit:v1');
        }
    }

    /**
     * @param  array<string, string>  $environment
     * @return array{resource, array<int, resource>}
     */
    private function startWorker(array $environment): array
    {
        $pipes = [];
        $inheritedEnvironment = getenv();
        $process = proc_open([
            PHP_BINARY,
            base_path('artisan'),
            'queue:work',
            'database',
            '--queue=grading',
            '--max-jobs=1',
            '--timeout=45',
            '--tries=15',
            '--no-interaction',
        ], [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ], $pipes, base_path(), array_merge(
            is_array($inheritedEnvironment) ? $inheritedEnvironment : [],
            $_ENV,
            [
                'APP_ENV' => 'testing',
                'GRADING_PROVIDER' => 'http',
                'GRADING_SERVICE_URL' => 'http://grading-service:8080',
                'GRADING_SERVICE_BEARER_TOKEN' => 'fault-injection-test-token',
                'GRADING_CIRCUIT_COOLDOWN_SECONDS' => '1',
                'GRADING_CIRCUIT_PROBE_LEASE_SECONDS' => '3',
            ],
            $environment,
        ));

        if (! is_resource($process)) {
            $this->fail('Could not start an independent Laravel queue worker.');
        }

        return [$process, $pipes];
    }

    /**
     * @param  array<int, resource>  $pipes
     */
    private function finishWorker(mixed $process, array $pipes, ?int $expectedExitCode): void
    {
        fclose($pipes[0]);
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exitCode = proc_close($process);

        if ($expectedExitCode === null) {
            $this->assertNotSame(0, $exitCode, trim($stdout."\n".$stderr));
        } else {
            $this->assertSame($expectedExitCode, $exitCode, trim($stdout."\n".$stderr));
        }
    }
}
