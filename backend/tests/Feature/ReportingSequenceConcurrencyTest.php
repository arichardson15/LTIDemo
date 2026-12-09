<?php

namespace Tests\Feature;

use App\Models\Assessment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class ReportingSequenceConcurrencyTest extends TestCase
{
    use RefreshDatabase;

    public function test_independent_transactions_allocate_unique_aggregate_sequences(): void
    {
        if (
            DB::connection()->getDriverName() !== 'mysql'
            || config('database.connections.mysql.database') !== 'ltidemo_grading_test'
        ) {
            $this->markTestSkipped('Independent reporting sequence checks require isolated MySQL 8.4.');
        }

        $assessment = Assessment::factory()->create();
        $assessmentId = (int) $assessment->id;
        if (DB::transactionLevel() > 0) {
            DB::commit();
        }

        $gate = tempnam(sys_get_temp_dir(), 'lti-reporting-sequence-');
        if ($gate === false) {
            $this->fail('Unable to create reporting sequence test gate.');
        }
        file_put_contents($gate, 'wait');

        $connection = config('database.connections.mysql');
        $environment = array_merge(getenv() ?: [], [
            'APP_ENV' => 'testing',
            'APP_KEY' => (string) config('app.key'),
            'DB_CONNECTION' => 'mysql',
            'DB_HOST' => (string) $connection['host'],
            'DB_PORT' => (string) $connection['port'],
            'DB_DATABASE' => (string) $connection['database'],
            'DB_USERNAME' => (string) $connection['username'],
            'DB_PASSWORD' => (string) $connection['password'],
            'REPORTING_SEQUENCE_APP_AUTOLOAD' => base_path('vendor/autoload.php'),
            'REPORTING_SEQUENCE_APP_BOOTSTRAP' => base_path('bootstrap/app.php'),
            'REPORTING_SEQUENCE_ASSESSMENT_ID' => (string) $assessmentId,
            'REPORTING_SEQUENCE_GATE' => $gate,
        ]);
        $processes = [];

        try {
            for ($index = 0; $index < 2; $index++) {
                $environment['REPORTING_SEQUENCE_WORKER'] = (string) $index;
                $process = new Process([PHP_BINARY, '-r', $this->workerScript()], base_path(), $environment);
                $process->setTimeout(30);
                $process->start();
                $processes[] = $process;
            }

            $deadline = microtime(true) + 10;
            while (
                (! file_exists($gate.'.ready.0') || ! file_exists($gate.'.ready.1'))
                && microtime(true) < $deadline
            ) {
                usleep(1000);
            }
            $this->assertFileExists($gate.'.ready.0');
            $this->assertFileExists($gate.'.ready.1');
            file_put_contents($gate, 'go');

            foreach ($processes as $process) {
                $process->wait();
                $this->assertTrue($process->isSuccessful(), $process->getErrorOutput().$process->getOutput());
            }

            $sequences = DB::table('reporting_outbox')
                ->where('aggregate_type', 'assessment')
                ->where('aggregate_id', $assessmentId)
                ->orderBy('aggregate_sequence')
                ->pluck('aggregate_sequence')
                ->map(fn ($sequence): int => (int) $sequence)
                ->all();
            $this->assertSame([1, 2], $sequences);
            $this->assertSame(2, (int) $assessment->fresh()->reporting_sequence);
        } finally {
            foreach ($processes as $process) {
                if ($process->isRunning()) {
                    $process->stop(1);
                }
            }
            DB::table('reporting_outbox')
                ->where('aggregate_type', 'assessment')
                ->where('aggregate_id', $assessmentId)
                ->delete();
            Assessment::query()->whereKey($assessmentId)->delete();
            @unlink($gate);
            @unlink($gate.'.ready.0');
            @unlink($gate.'.ready.1');
        }
    }

    private function workerScript(): string
    {
        return <<<'PHP'
            require getenv('REPORTING_SEQUENCE_APP_AUTOLOAD');
            $app = require getenv('REPORTING_SEQUENCE_APP_BOOTSTRAP');
            $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
            $gate = getenv('REPORTING_SEQUENCE_GATE');
            file_put_contents($gate.'.ready.'.getenv('REPORTING_SEQUENCE_WORKER'), 'ready');
            $deadline = microtime(true) + 10;
            while (file_get_contents($gate) !== 'go') {
                if (microtime(true) > $deadline) {
                    fwrite(STDERR, 'Timed out waiting for the sequence barrier.');
                    exit(91);
                }
                usleep(1000);
            }
            try {
                Illuminate\Support\Facades\DB::transaction(function (): void {
                    app(App\Services\ReportingEventRecorder::class)->assessment(
                        App\Models\Assessment::query()->findOrFail((int) getenv('REPORTING_SEQUENCE_ASSESSMENT_ID')),
                        App\Enums\ReportingEventType::AssessmentSnapshot,
                    );
                }, 3);
            } catch (Throwable $exception) {
                fwrite(STDERR, $exception::class.': '.$exception->getMessage());
                exit(92);
            }
            PHP;
    }
}
