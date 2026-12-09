<?php

namespace App\Services;

use App\DTOs\Grading\GradingCircuitPermit;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use RuntimeException;

class GradingCircuitBreaker
{
    private const STATE_KEY = 'grading:external-circuit:v1';

    public function acquirePermit(): GradingCircuitPermit
    {
        return $this->withLock(function (): GradingCircuitPermit {
            $state = $this->readState();
            $now = now()->timestamp;

            if ($state['mode'] === 'open' && $state['open_until'] > $now) {
                return new GradingCircuitPermit(
                    false,
                    'open',
                    $state['generation'],
                    retryAfterSeconds: max(1, $state['open_until'] - $now),
                );
            }

            if ($state['mode'] === 'open') {
                $state['mode'] = 'half_open';
                $state['generation']++;
                $state['probe_token'] = (string) Str::uuid();
                $state['probe_until'] = $now + (int) config('grading.circuit_breaker.probe_lease_seconds', 15);
                $this->writeState($state);

                return new GradingCircuitPermit(
                    true,
                    'half_open',
                    $state['generation'],
                    probeToken: $state['probe_token'],
                );
            }

            if ($state['mode'] === 'half_open') {
                if ($state['probe_until'] > $now) {
                    return new GradingCircuitPermit(
                        false,
                        'half_open',
                        $state['generation'],
                        retryAfterSeconds: max(1, $state['probe_until'] - $now),
                    );
                }

                $state['generation']++;
                $state['probe_token'] = (string) Str::uuid();
                $state['probe_until'] = $now + (int) config('grading.circuit_breaker.probe_lease_seconds', 15);
                $this->writeState($state);

                return new GradingCircuitPermit(
                    true,
                    'half_open',
                    $state['generation'],
                    probeToken: $state['probe_token'],
                );
            }

            $state['next_sequence']++;
            $this->writeState($state);

            return new GradingCircuitPermit(
                true,
                'closed',
                $state['generation'],
                sequence: $state['next_sequence'],
            );
        });
    }

    public function recordAvailabilityFailure(GradingCircuitPermit $permit): ?string
    {
        return $this->withLock(function () use ($permit): ?string {
            $state = $this->readState();
            if ($permit->generation !== $state['generation']) {
                return null;
            }

            if ($permit->state === 'half_open') {
                if (
                    $state['mode'] !== 'half_open'
                    || $permit->probeToken === null
                    || ! hash_equals((string) $state['probe_token'], $permit->probeToken)
                    || $state['probe_until'] <= now()->timestamp
                ) {
                    return null;
                }

                $state['mode'] = 'open';
                $state['generation']++;
                $state['open_until'] = now()->timestamp
                    + (int) config('grading.circuit_breaker.cooldown_seconds', 30);
                $state['probe_token'] = null;
                $state['probe_until'] = 0;
                $this->writeState($state);

                return 'open';
            }

            if (
                $permit->state !== 'closed'
                || $state['mode'] !== 'closed'
                || $permit->sequence <= $state['last_success_sequence']
                || in_array($permit->sequence, $state['failure_sequences'], true)
            ) {
                return null;
            }

            $state['failure_sequences'][] = $permit->sequence;
            $threshold = max(1, (int) config('grading.circuit_breaker.failure_threshold', 5));
            if (count($state['failure_sequences']) >= $threshold) {
                $state['mode'] = 'open';
                $state['generation']++;
                $state['open_until'] = now()->timestamp
                    + (int) config('grading.circuit_breaker.cooldown_seconds', 30);
                $state['probe_token'] = null;
                $state['probe_until'] = 0;
                $this->writeState($state);

                return 'open';
            }

            $this->writeState($state);

            return null;
        });
    }

    public function recordSuccess(GradingCircuitPermit $permit): ?string
    {
        return $this->withLock(function () use ($permit): ?string {
            $state = $this->readState();
            if ($permit->generation !== $state['generation']) {
                return null;
            }

            if ($permit->state === 'half_open') {
                if (
                    $state['mode'] !== 'half_open'
                    || $permit->probeToken === null
                    || ! hash_equals((string) $state['probe_token'], $permit->probeToken)
                    || $state['probe_until'] <= now()->timestamp
                ) {
                    return null;
                }

                $state['mode'] = 'closed';
                $state['generation']++;
                $state['failure_sequences'] = [];
                $state['last_success_sequence'] = $state['next_sequence'];
                $state['probe_token'] = null;
                $state['probe_until'] = 0;
                $state['open_until'] = 0;
                $this->writeState($state);

                return 'closed';
            }

            if (
                $permit->state !== 'closed'
                || $state['mode'] !== 'closed'
                || $permit->sequence <= $state['last_success_sequence']
            ) {
                return null;
            }

            $state['last_success_sequence'] = $permit->sequence;
            $state['failure_sequences'] = array_values(array_filter(
                $state['failure_sequences'],
                fn (int $sequence): bool => $sequence > $permit->sequence,
            ));
            $this->writeState($state);

            return null;
        });
    }

    public function cancelPermit(GradingCircuitPermit $permit): void
    {
        if ($permit->state !== 'half_open' || $permit->probeToken === null) {
            return;
        }

        $this->withLock(function () use ($permit): void {
            $state = $this->readState();
            if (
                $state['mode'] !== 'half_open'
                || $state['generation'] !== $permit->generation
                || ! hash_equals((string) $state['probe_token'], $permit->probeToken)
            ) {
                return;
            }

            $state['mode'] = 'open';
            $state['generation']++;
            $state['open_until'] = now()->timestamp;
            $state['probe_token'] = null;
            $state['probe_until'] = 0;
            $this->writeState($state);
        });
    }

    /**
     * @return array{state: string, failures: int, open_until: ?int}
     */
    public function snapshot(): array
    {
        return $this->withLock(function (): array {
            $state = $this->readState();

            return [
                'state' => $state['mode'],
                'failures' => count($state['failure_sequences']),
                'open_until' => $state['mode'] === 'open' ? $state['open_until'] : null,
            ];
        });
    }

    /**
     * @return array{mode: string, generation: int, next_sequence: int, last_success_sequence: int, failure_sequences: list<int>, open_until: int, probe_token: ?string, probe_until: int}
     */
    private function readState(): array
    {
        return Cache::store('database')->get(self::STATE_KEY, [
            'mode' => 'closed',
            'generation' => 1,
            'next_sequence' => 0,
            'last_success_sequence' => 0,
            'failure_sequences' => [],
            'open_until' => 0,
            'probe_token' => null,
            'probe_until' => 0,
        ]);
    }

    /**
     * @param  array<string, mixed>  $state
     */
    private function writeState(array $state): void
    {
        $ttl = max(3600, (int) config('grading.circuit_breaker.state_ttl_seconds', 86400));
        Cache::store('database')->put(self::STATE_KEY, $state, now()->addSeconds($ttl));
    }

    private function withLock(callable $callback): mixed
    {
        try {
            return Cache::store('database')
                ->lock(self::STATE_KEY.':lock', 10)
                ->block(2, $callback);
        } catch (LockTimeoutException $exception) {
            throw new RuntimeException('The grading circuit-breaker state is temporarily unavailable.', 0, $exception);
        }
    }
}
