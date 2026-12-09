<?php

use App\Services\ReportingGenerationWriter;
use App\Services\ReportingReadService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Symfony\Component\Process\Process;

require __DIR__.'/../vendor/autoload.php';

$app = require_once __DIR__.'/../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$options = getopt('', [
    'assessments::',
    'submissions::',
    'requests::',
    'concurrency::',
    'warmup::',
    'generation-worker::',
    'scope-key::',
    'iterations::',
    'worker::',
    'prefix::',
]);
$workerMode = $options['worker'] ?? null;
$generationWorker = $options['generation-worker'] ?? null;
$prefix = (string) ($options['prefix'] ?? 'reporting-benchmark');
$stats = ['queries' => [], 'database_ms' => []];
DB::listen(static function (QueryExecuted $query) use (&$stats): void {
    $connection = $query->connectionName;
    $stats['queries'][$connection] = ($stats['queries'][$connection] ?? 0) + 1;
    $stats['database_ms'][$connection] = ($stats['database_ms'][$connection] ?? 0) + max(0, $query->time);
});

$runReports = static function (int $requests, ?string $cachePrefix = null, bool $uniquePrefixes = false) use (&$stats): array {
    $stats = ['queries' => [], 'database_ms' => []];
    $latencies = [];
    $statuses = [];
    $service = app(ReportingReadService::class);
    $startedAt = hrtime(true);
    for ($index = 0; $index < $requests; $index++) {
        if ($cachePrefix !== null) {
            config(['reporting.cache.prefix' => $cachePrefix.($uniquePrefixes ? ':'.$index : '')]);
        }
        $started = hrtime(true);
        $result = $service->assessmentSummary(1, 100);
        $latencies[] = (hrtime(true) - $started) / 1_000_000;
        $statuses[] = $result['cache']['status'];
    }

    return [
        'requests' => $requests,
        'elapsed_ms' => (hrtime(true) - $startedAt) / 1_000_000,
        'latency_ms' => $latencies,
        'cache_statuses' => $statuses,
        'queries' => $stats['queries'],
        'database_ms' => $stats['database_ms'],
    ];
};

$percentile = static function (array $samples, float $percentile): float {
    sort($samples);
    $index = max(0, (int) ceil(count($samples) * $percentile) - 1);

    return round((float) ($samples[$index] ?? 0), 2);
};

$summarize = static function (array $measurement) use ($percentile): array {
    $latencies = $measurement['latency_ms'];

    return [
        'requests' => $measurement['requests'],
        'p50_ms' => $percentile($latencies, 0.50),
        'p95_ms' => $percentile($latencies, 0.95),
        'p99_ms' => $percentile($latencies, 0.99),
        'throughput_requests_per_second' => $measurement['elapsed_ms'] > 0
            ? round(count($latencies) / ($measurement['elapsed_ms'] / 1000), 2)
            : 0,
        'cache_statuses' => array_count_values($measurement['cache_statuses']),
        'queries_by_connection' => $measurement['queries'],
        'database_execution_ms_by_connection' => array_map(
            static fn (float $duration): float => round($duration, 2),
            $measurement['database_ms'],
        ),
    ];
};

if ($generationWorker !== null) {
    $iterations = max(1, min(1000, (int) ($options['iterations'] ?? 25)));
    $scopeKey = (string) ($options['scope-key'] ?? 'global');
    $startedAt = hrtime(true);
    for ($iteration = 0; $iteration < $iterations; $iteration++) {
        DB::connection('reporting_writer')->transaction(
            fn () => app(ReportingGenerationWriter::class)->increment([$scopeKey]),
        );
    }
    echo json_encode([
        'iterations' => $iterations,
        'elapsed_ms' => (hrtime(true) - $startedAt) / 1_000_000,
    ], JSON_THROW_ON_ERROR).PHP_EOL;
    exit(0);
}

if ($workerMode !== null) {
    $requests = max(1, min(1000, (int) ($options['requests'] ?? 10)));
    config(['reporting.cache.prefix' => $prefix]);
    $result = $runReports($requests);
    echo json_encode($result, JSON_THROW_ON_ERROR).PHP_EOL;
    exit(0);
}

$database = (string) config('database.connections.reporting.database');
if (! preg_match('/_(test|benchmark)$/', $database)) {
    fwrite(STDERR, "Refusing to benchmark non-isolated reporting database [{$database}].\n");
    exit(2);
}

$assessmentCount = max(1, min(1000, (int) ($options['assessments'] ?? 20)));
$submissionCount = max(1, min(200_000, (int) ($options['submissions'] ?? 20_000)));
$requestCount = max(3, min(500, (int) ($options['requests'] ?? 30)));
$concurrency = max(1, min(16, (int) ($options['concurrency'] ?? 4)));
$warmupCount = max(1, min(50, (int) ($options['warmup'] ?? 5)));
$runId = bin2hex(random_bytes(6));
$assessmentIds = [];
$versionIds = [];
$submissionIds = [];
$resultIds = [];
$idBase = 800_000_000_000_000 + random_int(0, 100_000_000);

$insertChunks = static function (string $table, array $rows): void {
    foreach (array_chunk($rows, 100) as $chunk) {
        DB::connection('reporting_writer')->table($table)->insert($chunk);
    }
};

$deleteChunks = static function (string $table, array $ids, string $column): void {
    foreach (array_chunk($ids, 500) as $chunk) {
        DB::connection('reporting_admin')->table($table)->whereIn($column, $chunk)->delete();
    }
};

$capturePlan = static function (): array {
    $connection = DB::connection('reporting_admin');
    $pdo = $connection->getPdo();
    $readRowsets = static function (string $statement) use ($pdo): array {
        $cursor = $pdo->query($statement);
        $rows = [];
        do {
            if ($cursor->columnCount() > 0) {
                $rows = [...$rows, ...$cursor->fetchAll(PDO::FETCH_ASSOC)];
            }
        } while ($cursor->nextRowset());
        $cursor->closeCursor();

        return $rows;
    };
    $sql = <<<'SQL'
        SELECT a.assessment_id, v.version_id, COUNT(s.submission_id) AS started_attempts,
            AVG(CAST(r.normalized_percent AS decimal(19,4))) AS average_normalized_score
        FROM reporting_assessments AS a
        LEFT JOIN reporting_assessment_versions AS v ON v.assessment_id = a.assessment_id
        LEFT JOIN reporting_submissions AS s
            ON s.assessment_id = a.assessment_id AND s.assessment_version_id = v.version_id
        LEFT JOIN reporting_latest_results AS latest ON latest.submission_id = s.submission_id
        LEFT JOIN reporting_result_revisions AS r
            ON r.submission_id = latest.submission_id AND r.result_id = latest.result_id
        GROUP BY a.assessment_id, v.version_id
        SQL;
    $rows = $readRowsets("SET STATISTICS XML ON;\n{$sql};\nSET STATISTICS XML OFF;");
    $plan = '';
    foreach ($rows as $row) {
        foreach ($row as $value) {
            if (is_string($value) && str_contains($value, 'ShowPlanXML')) {
                $plan = $value;
                break 2;
            }
        }
    }
    preg_match_all('/PhysicalOp="([^"]+)"/', $plan, $matches);

    return [
        'plan_mode' => 'SQL Server actual STATISTICS XML for representative grouped report query',
        'plan_captured' => $plan !== '',
        'physical_operators' => array_values(array_unique($matches[1])),
    ];
};

$captureMysqlPlan = static function (): string {
    $rows = DB::connection('mysql')->select(<<<'SQL'
        EXPLAIN ANALYZE
        SELECT
            SUM(CASE WHEN status IN ('pending', 'claimed') THEN 1 ELSE 0 END) AS pending_count,
            SUM(CASE WHEN status = 'failed' THEN 1 ELSE 0 END) AS failed_count,
            SUM(CASE WHEN status = 'claimed' AND claimed_until <= UTC_TIMESTAMP(6) THEN 1 ELSE 0 END) AS expired_claim_count,
            MIN(occurred_at) AS oldest_unprocessed_at
        FROM reporting_outbox
        WHERE status IN ('pending', 'claimed', 'failed')
        SQL);

    return substr((string) (array_values((array) ($rows[0] ?? []))[0] ?? ''), 0, 1200);
};

$processes = [];
try {
    $seedDataset = static function () use (
        $assessmentCount,
        $submissionCount,
        $idBase,
        $runId,
        &$assessmentIds,
        &$versionIds,
        &$submissionIds,
        &$resultIds,
        $insertChunks,
    ): void {
        $now = now('UTC');
        $assessments = [];
        $versions = [];
        for ($index = 0; $index < $assessmentCount; $index++) {
            $assessmentId = $idBase + $index;
            $versionId = $idBase + 1_000_000 + $index;
            $assessmentIds[] = $assessmentId;
            $versionIds[] = $versionId;
            $assessments[] = [
                'assessment_id' => $assessmentId,
                'slug' => "benchmark-{$runId}-{$index}",
                'status' => 'published',
                'source_sequence' => 1,
                'source_updated_at' => $now,
            ];
            $versions[] = [
                'version_id' => $versionId,
                'assessment_id' => $assessmentId,
                'version_number' => 1,
                'title' => 'Synthetic reporting benchmark',
                'language_code' => 'en',
                'status' => 'published',
                'published_at' => $now,
                'source_sequence' => 1,
            ];
        }
        $insertChunks('reporting_assessments', $assessments);
        $insertChunks('reporting_assessment_versions', $versions);

        $submissions = [];
        $revisions = [];
        $latestResults = [];
        for ($index = 0; $index < $submissionCount; $index++) {
            $submissionId = $idBase + 2_000_000 + $index;
            $assessmentIndex = $index % $assessmentCount;
            $status = match ($index % 20) {
                0 => 'in_progress',
                1 => 'cancelled',
                2, 3 => 'awaiting_review',
                4 => 'grading_failed',
                default => 'graded',
            };
            $startedAt = $now->copy()->subDays($index % 90)->subSeconds($index % 86400);
            $submittedAt = in_array($status, ['in_progress', 'cancelled'], true)
                ? null
                : $startedAt->copy()->addMinutes(1);
            $submissions[] = [
                'submission_id' => $submissionId,
                'assessment_id' => $assessmentIds[$assessmentIndex],
                'assessment_version_id' => $versionIds[$assessmentIndex],
                'attempt_number' => 1,
                'status' => $status,
                'started_at' => $startedAt,
                'submitted_at' => $submittedAt,
                'cancelled_at' => $status === 'cancelled' ? $startedAt->copy()->addSeconds(30) : null,
                'awaiting_review_at' => $status === 'awaiting_review' ? $startedAt->copy()->addMinutes(2) : null,
                'completed_at' => $status === 'graded' ? $startedAt->copy()->addMinutes(3) : null,
                'grading_failure_code' => $status === 'grading_failed' ? 'synthetic_failure' : null,
                'source_sequence' => 1,
                'latest_result_revision' => $status === 'graded' ? 1 : null,
            ];
            $submissionIds[] = $submissionId;
            if ($status === 'graded') {
                $resultId = $idBase + 3_000_000 + $index;
                $resultIds[] = $resultId;
                $revisions[] = [
                    'result_id' => $resultId,
                    'submission_id' => $submissionId,
                    'revision' => 1,
                    'score' => '8.50',
                    'max_score' => '10.00',
                    'normalized_percent' => '85.0000',
                    'proficiency_level' => ['A2', 'B1', 'B2', 'C1'][$index % 4],
                    'grading_method' => 'automatic',
                    'grading_version' => 'benchmark-v1',
                    'algorithm_version' => 'synthetic',
                    'graded_at' => $startedAt->copy()->addMinutes(3),
                ];
                $latestResults[] = [
                    'submission_id' => $submissionId,
                    'result_id' => $resultId,
                    'revision' => 1,
                ];
            }
            if (count($submissions) === 100) {
                $insertChunks('reporting_submissions', $submissions);
                $insertChunks('reporting_result_revisions', $revisions);
                $insertChunks('reporting_latest_results', $latestResults);
                $submissions = $revisions = $latestResults = [];
            }
        }
        $insertChunks('reporting_submissions', $submissions);
        $insertChunks('reporting_result_revisions', $revisions);
        $insertChunks('reporting_latest_results', $latestResults);
    };
    $seedDataset();

    app(ReportingGenerationWriter::class)->increment(['global']);
    $namespace = 'reporting-benchmark:'.$runId;
    config(['reporting.cache.prefix' => $namespace]);
    $start = hrtime(true);
    config(['reporting.cache.enabled' => false]);
    $baseline = $runReports($requestCount);
    $results = ['optimized_uncached' => $summarize($baseline)];

    config(['reporting.cache.enabled' => true]);
    $cold = $runReports($requestCount, $namespace.':cold', true);
    $results['cold_cache'] = $summarize($cold);

    config(['reporting.cache.prefix' => $namespace.':warm']);
    $runReports($warmupCount);
    $warm = $runReports($requestCount);
    $results['warm_cache'] = $summarize($warm);

    foreach (['concurrent_cold_cache', 'concurrent_warm_cache'] as $scenario) {
        $scenarioPrefix = $namespace.':'.$scenario;
        config(['reporting.cache.prefix' => $scenarioPrefix]);
        if ($scenario === 'concurrent_warm_cache') {
            $runReports($warmupCount);
        }
        $workers = min($concurrency, $requestCount);
        $started = hrtime(true);
        for ($worker = 0; $worker < $workers; $worker++) {
            $workerRequests = intdiv($requestCount, $workers)
                + ($worker < ($requestCount % $workers) ? 1 : 0);
            $process = new Process([
                PHP_BINARY,
                __FILE__,
                '--worker=1',
                '--prefix='.$scenarioPrefix,
                '--requests='.$workerRequests,
            ], dirname(__DIR__), getenv() ?: []);
            $process->setTimeout(180);
            $process->start();
            $processes[] = $process;
        }
        $latencies = [];
        $queries = [];
        $databaseTimes = [];
        $statuses = [];
        foreach ($processes as $process) {
            $process->wait();
            if (! $process->isSuccessful()) {
                throw new RuntimeException($process->getErrorOutput().$process->getOutput());
            }
            $workerResult = json_decode(trim($process->getOutput()), true, flags: JSON_THROW_ON_ERROR);
            $latencies = [...$latencies, ...$workerResult['latency_ms']];
            $statuses = [...$statuses, ...$workerResult['cache_statuses']];
            foreach ($workerResult['queries'] as $connection => $count) {
                $queries[$connection] = ($queries[$connection] ?? 0) + $count;
            }
            foreach ($workerResult['database_ms'] as $connection => $duration) {
                $databaseTimes[$connection] = ($databaseTimes[$connection] ?? 0) + $duration;
            }
        }
        $processes = [];
        $duration = (hrtime(true) - $started) / 1_000_000_000;
        $results[$scenario] = [
            'requests' => count($latencies),
            'workers' => $workers,
            'p50_ms' => $percentile($latencies, 0.50),
            'p95_ms' => $percentile($latencies, 0.95),
            'p99_ms' => $percentile($latencies, 0.99),
            'throughput_requests_per_second' => $duration > 0
                ? round(count($latencies) / $duration, 2)
                : 0,
            'cache_statuses' => array_count_values($statuses),
            'queries_by_connection' => $queries,
            'database_execution_ms_by_connection' => array_map(
                static fn (float $duration): float => round($duration, 2),
                $databaseTimes,
            ),
        ];
    }

    config(['reporting.cache.prefix' => $namespace.':redis-outage']);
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
        $results['redis_outage_fallback'] = $summarize($runReports(1));
    } finally {
        config([
            'database.redis.reporting_cache.host' => $redisHost,
            'database.redis.reporting_cache.port' => $redisPort,
        ]);
        app()->forgetInstance('redis');
        Redis::clearResolvedInstance('redis');
        Cache::forgetDriver('reporting');
    }

    $started = hrtime(true);
    DB::connection('reporting_writer')->transaction(
        fn () => app(ReportingGenerationWriter::class)->increment(['global']),
    );
    $results['generation_invalidation'] = [
        'duration_ms' => round((hrtime(true) - $started) / 1_000_000, 2),
        'scope_count' => 1,
    ];
    $generationWorkers = min($concurrency, 8);
    $generationIterations = 25;
    $generationStarted = hrtime(true);
    for ($worker = 0; $worker < $generationWorkers; $worker++) {
        $process = new Process([
            PHP_BINARY,
            __FILE__,
            '--generation-worker=1',
            '--scope-key=global',
            '--iterations='.$generationIterations,
        ], dirname(__DIR__), getenv() ?: []);
        $process->setTimeout(180);
        $process->start();
        $processes[] = $process;
    }
    $generationCount = 0;
    foreach ($processes as $process) {
        $process->wait();
        if (! $process->isSuccessful()) {
            throw new RuntimeException($process->getErrorOutput().$process->getOutput());
        }
        $generationCount += (int) json_decode(
            trim($process->getOutput()),
            true,
            flags: JSON_THROW_ON_ERROR,
        )['iterations'];
    }
    $processes = [];
    $generationDuration = (hrtime(true) - $generationStarted) / 1_000_000_000;
    $results['concurrent_generation_updates'] = [
        'workers' => $generationWorkers,
        'updates' => $generationCount,
        'wall_time_seconds' => round($generationDuration, 3),
        'updates_per_second' => $generationDuration > 0
            ? round($generationCount / $generationDuration, 2)
            : 0,
    ];
    $results['sql_server_plan'] = $capturePlan();
    $results['mysql_freshness_plan'] = $captureMysqlPlan();
    $results['dataset'] = [
        'assessments' => $assessmentCount,
        'versions' => $assessmentCount,
        'submissions' => $submissionCount,
        'result_revisions' => count($resultIds),
        'benchmark_seconds' => round((hrtime(true) - $start) / 1_000_000_000, 2),
        'status_pattern_per_20_attempts' => [
            'in_progress' => 1,
            'cancelled' => 1,
            'awaiting_review' => 2,
            'grading_failed' => 1,
            'graded' => 15,
        ],
    ];
    echo json_encode($results, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR).PHP_EOL;
} finally {
    foreach ($processes as $process) {
        if ($process->isRunning()) {
            $process->stop(1);
        }
    }
    if ($assessmentIds !== []) {
        $deleteChunks('reporting_latest_results', $submissionIds, 'submission_id');
        $deleteChunks('reporting_result_revisions', $resultIds, 'result_id');
        $deleteChunks('reporting_submissions', $submissionIds, 'submission_id');
        $deleteChunks('reporting_assessment_versions', $versionIds, 'version_id');
        $deleteChunks('reporting_assessments', $assessmentIds, 'assessment_id');
        DB::connection('reporting_admin')->table('reporting_cache_generations')
            ->whereIn('scope_key', array_map(static fn (int $id): string => 'assessment:'.$id, $assessmentIds))
            ->delete();
    }
}
