<?php

namespace App\Services;

use App\Exceptions\ReportingBusyException;
use Illuminate\Cache\Repository;
use Illuminate\Redis\Connections\ConnectionException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use RedisException;

class ReportingCacheService
{
    public function __construct(
        private readonly ReportingGenerationReader $generations,
    ) {}

    /**
     * @param  array<string, mixed>  $filters
     * @param  \Closure(): array<string, mixed>  $query
     * @return array{data: array<string, mixed>, cache: array{status: string, cached_at: ?string, age_seconds: ?int}}
     */
    public function remember(string $report, array $filters, \Closure $query, bool $cacheable = true): array
    {
        $generations = $this->generations->generations($filters);
        if (! config('reporting.cache.enabled') || ! $cacheable) {
            return $this->computed($query, 'bypassed');
        }

        $key = $this->key($report, $filters, $generations);
        try {
            $store = Cache::store('reporting');
            $cached = $this->read($store, $key);
            if ($cached !== null) {
                $this->metric('hit');

                return $this->cachedResponse($cached);
            }
            $this->metric('miss');

            return $this->populateOrWait($store, $key, $query);
        } catch (RedisException|ConnectionException $exception) {
            $this->metric('error', ['failure_type' => $exception::class]);

            return $this->computed($query, 'bypassed');
        }
    }

    private function populateOrWait(Repository $store, string $key, \Closure $query): array
    {
        $lock = $store->lock($key.':populate', max(1, (int) config('reporting.cache.lock_seconds', 15)));
        if ($lock->get()) {
            return $this->populateUnderLock($store, $key, $lock, $query);
        }

        $this->metric('lock_contention');
        $deadline = microtime(true) + max(0, (int) config('reporting.cache.wait_milliseconds', 750)) / 1000;
        while (microtime(true) < $deadline) {
            usleep(50_000);
            $cached = $this->read($store, $key);
            if ($cached !== null) {
                $this->metric('hit_after_wait');

                return $this->cachedResponse($cached);
            }
        }

        $retryLock = $store->lock($key.':populate', max(1, (int) config('reporting.cache.lock_seconds', 15)));
        if ($retryLock->get()) {
            return $this->populateUnderLock($store, $key, $retryLock, $query);
        }

        $fallbackLock = $store->lock(
            $key.':fallback',
            max(1, (int) config('reporting.cache.fallback_lock_seconds', 7)),
        );
        if (! $fallbackLock->get()) {
            throw new ReportingBusyException;
        }

        $this->metric('controlled_fallback');
        try {
            return $this->computed($query, 'bypassed');
        } finally {
            $this->release($fallbackLock);
        }
    }

    private function populateUnderLock(
        Repository $store,
        string $key,
        object $lock,
        \Closure $query,
    ): array {
        try {
            $cached = $this->read($store, $key);
            if ($cached !== null) {
                $this->metric('hit_after_lock');

                return $this->cachedResponse($cached);
            }

            $startedAt = microtime(true);
            $data = $query();
            $cachedAt = now('UTC')->toISOString();
            $duration = (int) round((microtime(true) - $startedAt) * 1000);
            $this->recordSlowQuery($duration);
            $ttl = max(1, (int) config('reporting.cache.ttl_seconds', 60));
            $jitter = max(0, (int) config('reporting.cache.ttl_jitter_seconds', 15));

            try {
                $store->put($key, ['data' => $data, 'cached_at' => $cachedAt], $ttl + random_int(0, $jitter));
                $this->metric('population', ['duration_ms' => $duration]);

                return [
                    'data' => $data,
                    'cache' => ['status' => 'miss', 'cached_at' => $cachedAt, 'age_seconds' => 0],
                ];
            } catch (RedisException|ConnectionException $exception) {
                $this->metric('error', ['failure_type' => $exception::class]);

                return [
                    'data' => $data,
                    'cache' => ['status' => 'bypassed', 'cached_at' => null, 'age_seconds' => null],
                ];
            }
        } finally {
            $this->release($lock);
        }
    }

    /**
     * @return array{data: array<string, mixed>, cached_at: string}|null
     */
    private function read(Repository $store, string $key): ?array
    {
        $value = $store->get($key);
        if (
            ! is_array($value)
            || ! is_array($value['data'] ?? null)
            || ! is_string($value['cached_at'] ?? null)
        ) {
            return null;
        }

        return ['data' => $value['data'], 'cached_at' => $value['cached_at']];
    }

    /**
     * @param  array{data: array<string, mixed>, cached_at: string}  $cached
     * @return array{data: array<string, mixed>, cache: array{status: string, cached_at: ?string, age_seconds: ?int}}
     */
    private function cachedResponse(array $cached): array
    {
        return [
            'data' => $cached['data'],
            'cache' => [
                'status' => 'hit',
                'cached_at' => $cached['cached_at'],
                'age_seconds' => max(
                    0,
                    (int) Carbon::parse($cached['cached_at'], 'UTC')->diffInSeconds(now('UTC')),
                ),
            ],
        ];
    }

    /**
     * @param  \Closure(): array<string, mixed>  $query
     * @return array{data: array<string, mixed>, cache: array{status: string, cached_at: ?string, age_seconds: ?int}}
     */
    private function computed(\Closure $query, string $status): array
    {
        $startedAt = microtime(true);
        $data = $query();
        $duration = (int) round((microtime(true) - $startedAt) * 1000);
        $this->metric('query', [
            'duration_ms' => $duration,
            'cache_status' => $status,
        ]);
        $this->recordSlowQuery($duration);

        return [
            'data' => $data,
            'cache' => ['status' => $status, 'cached_at' => null, 'age_seconds' => null],
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @param  array<string, int>  $generations
     */
    private function key(string $report, array $filters, array $generations): string
    {
        ksort($filters);
        ksort($generations);

        return 'reports:'.hash('sha256', json_encode([
            'namespace' => (string) config('reporting.cache.prefix', 'reporting:v1'),
            'report' => $report,
            'filters' => $filters,
            'generations' => $generations,
        ], JSON_THROW_ON_ERROR));
    }

    private function release(object $lock): void
    {
        try {
            $lock->release();
        } catch (RedisException|ConnectionException $exception) {
            $this->metric('error', ['failure_type' => $exception::class]);
        }
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function metric(string $name, array $context = []): void
    {
        Log::info('Reporting cache metric.', [
            'metric' => 'reporting.cache.'.$name,
            ...$context,
        ]);
    }

    private function recordSlowQuery(int $duration): void
    {
        if ($duration >= max(1, (int) config('reporting.cache.slow_query_milliseconds', 500))) {
            Log::warning('Slow reporting query.', [
                'metric' => 'reporting.query.slow',
                'duration_ms' => $duration,
            ]);
        }
    }
}
