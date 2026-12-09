<?php

namespace Tests\Feature;

use App\Exceptions\ReportingUnavailableException;
use App\Services\ReportingCacheService;
use App\Services\ReportingFreshnessService;
use App\Services\ReportingGenerationReader;
use App\Services\ReportingGenerationWriter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class ReportingCacheIntegrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_generation_scopes_advance_atomically_and_filtered_scopes_remain_independent(): void
    {
        $this->requireIntegrationStack();
        $writer = app(ReportingGenerationWriter::class);
        $reader = app(ReportingGenerationReader::class);
        $firstAssessment = random_int(1_000_000_000, 2_000_000_000);
        $secondAssessment = $firstAssessment + 1;
        $version = $firstAssessment + 2;

        $writer->increment([
            'version:'.$version,
            'assessment:'.$firstAssessment,
            'global',
        ]);
        $firstBefore = $reader->generations([
            'assessment_id' => $firstAssessment,
            'version_id' => $version,
        ]);
        $secondBefore = $reader->generations(['assessment_id' => $secondAssessment]);
        $globalBefore = $reader->generations([]);

        $writer->increment(['global']);
        $this->assertSame(
            $firstBefore,
            $reader->generations(['assessment_id' => $firstAssessment, 'version_id' => $version]),
        );
        $this->assertNotSame($globalBefore, $reader->generations([]));
        $this->assertSame(
            $secondBefore,
            $reader->generations(['assessment_id' => $secondAssessment]),
        );

        $writer->increment([
            'version:'.$version,
            'assessment:'.$firstAssessment,
            'global',
        ]);
        $this->assertSame(
            $firstBefore['assessment:'.$firstAssessment] + 1,
            $reader->generations(['assessment_id' => $firstAssessment])['assessment:'.$firstAssessment],
        );
    }

    public function test_cache_population_started_before_commit_cannot_fill_the_new_generation(): void
    {
        $this->requireIntegrationStack();
        $assessmentId = random_int(1_000_000_000, 2_000_000_000);
        $writer = app(ReportingGenerationWriter::class);
        $writer->increment(['global', 'assessment:'.$assessmentId]);
        $cache = app(ReportingCacheService::class);

        $first = $cache->remember(
            'generation-race',
            ['assessment_id' => $assessmentId],
            function () use ($writer, $assessmentId): array {
                $writer->increment(['global', 'assessment:'.$assessmentId]);

                return ['value' => 'before-commit'];
            },
        );
        $second = $cache->remember(
            'generation-race',
            ['assessment_id' => $assessmentId],
            fn (): array => ['value' => 'after-commit'],
        );

        $this->assertSame('before-commit', $first['data']['value']);
        $this->assertSame('after-commit', $second['data']['value']);
        $this->assertSame('miss', $second['cache']['status']);
    }

    public function test_concurrent_processes_do_not_lose_generation_increments(): void
    {
        $this->requireIntegrationStack();
        $assessmentId = random_int(1_000_000_000, 2_000_000_000);
        $scopes = ['global', 'assessment:'.$assessmentId, 'version:'.($assessmentId + 1)];
        $writer = app(ReportingGenerationWriter::class);
        $writer->increment($scopes);
        $reader = app(ReportingGenerationReader::class);
        $before = $reader->generations([
            'assessment_id' => $assessmentId,
            'version_id' => $assessmentId + 1,
        ]);
        $globalBefore = $reader->generations([])['global'];
        $gate = tempnam(sys_get_temp_dir(), 'lti-reporting-generation-');
        if ($gate === false) {
            $this->fail('Unable to create the generation race gate.');
        }
        file_put_contents($gate, 'wait');
        $environment = array_merge(getenv() ?: [], [
            'APP_ENV' => 'testing',
            'REPORTING_GENERATION_GATE' => $gate,
            'REPORTING_GENERATION_SCOPES' => implode(',', $scopes),
        ]);
        $processes = [];

        try {
            for ($worker = 0; $worker < 2; $worker++) {
                $environment['REPORTING_GENERATION_WORKER'] = (string) $worker;
                $process = new Process([PHP_BINARY, '-r', $this->generationWorkerScript()], base_path(), $environment);
                $process->setTimeout(20);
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

            $after = $reader->generations([
                'assessment_id' => $assessmentId,
                'version_id' => $assessmentId + 1,
            ]);
            $this->assertSame($before['assessment:'.$assessmentId] + 2, $after['assessment:'.$assessmentId]);
            $this->assertSame($before['version:'.($assessmentId + 1)] + 2, $after['version:'.($assessmentId + 1)]);
            $this->assertSame($globalBefore + 2, $reader->generations([])['global']);
        } finally {
            foreach ($processes as $process) {
                if ($process->isRunning()) {
                    $process->stop(1);
                }
            }
            @unlink($gate);
            @unlink($gate.'.ready.0');
            @unlink($gate.'.ready.1');
        }
    }

    public function test_concurrent_processes_coalesce_a_cold_cache_miss(): void
    {
        $this->requireIntegrationStack();
        $assessmentId = random_int(1_000_000_000, 2_000_000_000);
        $gate = tempnam(sys_get_temp_dir(), 'lti-reporting-cache-');
        $counter = tempnam(sys_get_temp_dir(), 'lti-reporting-query-count-');
        if ($gate === false || $counter === false) {
            $this->fail('Unable to create reporting cache process gates.');
        }
        file_put_contents($gate, 'wait');
        file_put_contents($counter, '');
        $environment = array_merge(getenv() ?: [], [
            'APP_ENV' => 'testing',
            'REPORTING_CACHE_GATE' => $gate,
            'REPORTING_CACHE_COUNTER' => $counter,
            'REPORTING_CACHE_ASSESSMENT_ID' => (string) $assessmentId,
        ]);
        $processes = [];

        try {
            for ($worker = 0; $worker < 2; $worker++) {
                $environment['REPORTING_CACHE_WORKER'] = (string) $worker;
                $process = new Process([PHP_BINARY, '-r', $this->cacheWorkerScript()], base_path(), $environment);
                $process->setTimeout(20);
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

            $this->assertSame('query', file_get_contents($counter));
            $this->assertStringContainsString('miss', $processes[0]->getOutput().$processes[1]->getOutput());
            $this->assertStringContainsString('hit', $processes[0]->getOutput().$processes[1]->getOutput());
        } finally {
            foreach ($processes as $process) {
                if ($process->isRunning()) {
                    $process->stop(1);
                }
            }
            @unlink($gate);
            @unlink($gate.'.ready.0');
            @unlink($gate.'.ready.1');
            @unlink($counter);
        }
    }

    public function test_expired_population_lock_is_reclaimed_and_redis_outage_bypasses_cache(): void
    {
        $this->requireIntegrationStack();
        $assessmentId = random_int(1_000_000_000, 2_000_000_000);
        $filters = ['assessment_id' => $assessmentId];
        $generations = app(ReportingGenerationReader::class)->generations($filters);
        $keyMethod = new \ReflectionMethod(ReportingCacheService::class, 'key');
        $key = $keyMethod->invoke(app(ReportingCacheService::class), 'expired-lock', $filters, $generations);
        $lock = Cache::store('reporting')->lock($key.':populate', 1);
        $this->assertTrue($lock->get());
        sleep(2);

        $reclaimed = app(ReportingCacheService::class)->remember(
            'expired-lock',
            $filters,
            fn (): array => ['value' => 'reclaimed'],
        );
        $this->assertSame('reclaimed', $reclaimed['data']['value']);

        $redisHost = config('database.redis.reporting_cache.host');
        $redisPort = config('database.redis.reporting_cache.port');
        config([
            'database.redis.reporting_cache.host' => '127.0.0.1',
            'database.redis.reporting_cache.port' => 1,
        ]);
        app()->forgetInstance('redis');
        Redis::clearResolvedInstance('redis');
        Cache::forgetDriver('reporting');
        try {
            $fallback = app(ReportingCacheService::class)->remember(
                'redis-outage',
                $filters,
                fn (): array => ['value' => 'sql-server-fallback'],
            );
            $this->assertSame('sql-server-fallback', $fallback['data']['value']);
            $this->assertSame('bypassed', $fallback['cache']['status']);
        } finally {
            config([
                'database.redis.reporting_cache.host' => $redisHost,
                'database.redis.reporting_cache.port' => $redisPort,
            ]);
            app()->forgetInstance('redis');
            Redis::clearResolvedInstance('redis');
            Cache::forgetDriver('reporting');
        }
    }

    public function test_sql_server_outage_does_not_serve_cached_data_without_generation_verification(): void
    {
        $this->requireIntegrationStack();
        $assessmentId = random_int(1_000_000_000, 2_000_000_000);
        $filters = ['assessment_id' => $assessmentId];
        app(ReportingGenerationWriter::class)->increment(['global', 'assessment:'.$assessmentId]);
        app(ReportingCacheService::class)->remember(
            'sql-server-outage',
            $filters,
            fn (): array => ['value' => 'cached'],
        );

        $host = config('database.connections.reporting.host');
        config(['database.connections.reporting.host' => 'reporting-sqlserver-unavailable']);
        DB::purge('reporting');
        try {
            $this->expectException(ReportingUnavailableException::class);
            app(ReportingCacheService::class)->remember(
                'sql-server-outage',
                $filters,
                fn (): array => ['value' => 'must-not-be-called'],
            );
        } finally {
            config(['database.connections.reporting.host' => $host]);
            DB::purge('reporting');
        }
    }

    public function test_zero_backlog_with_incomplete_initial_backfill_has_no_lag_but_is_delayed(): void
    {
        $this->requireIntegrationStack();
        DB::table('reporting_outbox')
            ->whereIn('status', ['pending', 'claimed', 'failed'])
            ->update([
                'status' => 'processed',
                'claim_token' => null,
                'claimed_until' => null,
                'processed_at' => now('UTC'),
            ]);
        $freshness = app(ReportingFreshnessService::class)->snapshot();

        $this->assertSame(0, $freshness['pending_event_count']);
        $this->assertSame(0, $freshness['failed_event_count']);
        $this->assertNull($freshness['synchronization_lag_seconds']);
        $this->assertFalse($freshness['initial_backfill_complete']);
        $this->assertSame('delayed', $freshness['state']);
    }

    private function cacheWorkerScript(): string
    {
        return <<<'PHP'
            require 'vendor/autoload.php';
            $app = require 'bootstrap/app.php';
            $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
            $gate = getenv('REPORTING_CACHE_GATE');
            file_put_contents($gate.'.ready.'.getenv('REPORTING_CACHE_WORKER'), 'ready');
            $deadline = microtime(true) + 10;
            while (file_get_contents($gate) !== 'go') {
                if (microtime(true) > $deadline) {
                    fwrite(STDERR, 'Timed out waiting for the cache barrier.');
                    exit(91);
                }
                usleep(1000);
            }
            try {
                $result = app(App\Services\ReportingCacheService::class)->remember(
                    'independent-process',
                    ['assessment_id' => (int) getenv('REPORTING_CACHE_ASSESSMENT_ID')],
                    function (): array {
                        $handle = fopen(getenv('REPORTING_CACHE_COUNTER'), 'c+');
                        flock($handle, LOCK_EX);
                        ftruncate($handle, 0);
                        fwrite($handle, 'query');
                        fflush($handle);
                        flock($handle, LOCK_UN);
                        fclose($handle);
                        usleep(300000);
                        return ['value' => 'computed'];
                    },
                );
                fwrite(STDOUT, json_encode($result, JSON_THROW_ON_ERROR));
            } catch (Throwable $exception) {
                fwrite(STDERR, $exception::class.': '.$exception->getMessage());
                exit(92);
            }
            PHP;
    }

    private function generationWorkerScript(): string
    {
        return <<<'PHP'
            require 'vendor/autoload.php';
            $app = require 'bootstrap/app.php';
            $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
            $gate = getenv('REPORTING_GENERATION_GATE');
            file_put_contents($gate.'.ready.'.getenv('REPORTING_GENERATION_WORKER'), 'ready');
            $deadline = microtime(true) + 10;
            while (file_get_contents($gate) !== 'go') {
                if (microtime(true) > $deadline) {
                    fwrite(STDERR, 'Timed out waiting for the generation barrier.');
                    exit(91);
                }
                usleep(1000);
            }
            try {
                $scopes = explode(',', getenv('REPORTING_GENERATION_SCOPES'));
                Illuminate\Support\Facades\DB::connection('reporting_writer')->transaction(
                    fn () => app(App\Services\ReportingGenerationWriter::class)->increment($scopes),
                    3,
                );
            } catch (Throwable $exception) {
                fwrite(STDERR, $exception::class.': '.$exception->getMessage());
                exit(92);
            }
            PHP;
    }

    private function requireIntegrationStack(): void
    {
        if (
            env('REPORTING_INTEGRATION_TESTS') !== '1'
            || DB::connection()->getDriverName() !== 'mysql'
            || config('database.connections.mysql.database') !== 'ltidemo_grading_test'
        ) {
            $this->markTestSkipped('Requires the isolated MySQL 8.4, SQL Server 2022, and Redis stack.');
        }
    }
}
