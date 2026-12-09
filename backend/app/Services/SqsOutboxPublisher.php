<?php

namespace App\Services;

use App\Jobs\GradeSubmissionJob;
use Illuminate\Queue\SqsQueue;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use JsonException;
use LogicException;
use Throwable;

class SqsOutboxPublisher
{
    public function __construct(
        private readonly GradingTransportState $transportState,
        private readonly GradingSqsConfiguration $sqsConfiguration,
    ) {}

    /**
     * @return array{published: int, retried: int, failed: int}
     */
    public function publishGradingBatch(int $limit): array
    {
        return $this->publish('grading_dispatch_outbox', $limit, true);
    }

    /**
     * @return array{published: int, retried: int, failed: int}
     */
    public function publishCompletionBatch(int $limit): array
    {
        return $this->publish('assessment_completion_outbox', $limit, false);
    }

    /**
     * @return array{retried: bool, status: string}
     */
    public function retryExhausted(string $type, string $eventId): array
    {
        [$table, $idColumn] = $this->tableFor($type);
        $config = config(
            $type === 'grading'
                ? 'grading.dispatch_outbox'
                : 'grading.completion_outbox',
        );

        return DB::transaction(function () use ($table, $idColumn, $eventId, $config): array {
            $event = DB::table($table)->where($idColumn, $eventId)->lockForUpdate()->first();
            if ($event === null || $event->status !== 'failed') {
                return ['retried' => false, 'status' => $event === null ? 'not_found' : 'unchanged'];
            }
            if ((int) $event->manual_retries >= (int) $config['max_manual_retries']) {
                return ['retried' => false, 'status' => 'manual_retry_limit_reached'];
            }

            DB::table($table)->where('id', $event->id)->update([
                'status' => 'pending',
                'attempts' => 0,
                'retry_attempts' => 0,
                'manual_retries' => (int) $event->manual_retries + 1,
                'available_at' => now('UTC'),
                'claim_token' => null,
                'claimed_until' => null,
                'last_failure_code' => null,
                'updated_at' => now('UTC'),
            ]);

            return ['retried' => true, 'status' => 'pending'];
        }, 3);
    }

    /**
     * @return array{published: int, retried: int, failed: int}
     */
    private function publish(string $table, int $limit, bool $grading): array
    {
        $this->sqsConfiguration->assertSafe();
        if ($grading) {
            $state = $this->transportState->current();
            if ($state['transport'] !== 'sqs') {
                throw new LogicException('Grading outbox publishing requires the persisted SQS transport.');
            }
        } elseif (! config('grading.completion_events.enabled', false)) {
            throw new LogicException('Assessment completion event publishing is disabled.');
        }

        $events = $this->claim($table, $limit, $grading);
        $counts = ['published' => 0, 'retried' => 0, 'failed' => 0];

        foreach ($events as $event) {
            try {
                if ($grading) {
                    $this->publishGradingEvent($event);
                } else {
                    $this->publishCompletionEvent($event);
                }

                $this->acknowledge($table, $event);
                $counts['published']++;
            } catch (JsonException|LogicException $exception) {
                $this->fail($table, $event);
                $counts['failed']++;
                Log::error('An invalid SQS outbox event was rejected.', [
                    'outbox' => $table,
                    'event_id' => $this->eventId($event, $grading),
                    'failure_type' => $exception::class,
                    'failure_reason' => $exception->getMessage(),
                ]);
            } catch (Throwable $exception) {
                report($exception);
                $failed = $this->defer($table, $event);
                $counts[$failed ? 'failed' : 'retried']++;
                Log::warning('SQS outbox publication failed.', [
                    'outbox' => $table,
                    'event_id' => $this->eventId($event, $grading),
                    'failure_type' => $exception::class,
                ]);
            }
        }

        return $counts;
    }

    /**
     * @return list<object>
     */
    private function claim(string $table, int $limit, bool $grading): array
    {
        $config = config($grading ? 'grading.dispatch_outbox' : 'grading.completion_outbox');
        $now = now('UTC');

        return DB::transaction(function () use ($table, $limit, $grading, $config, $now): array {
            $transportGeneration = null;
            if ($grading) {
                $state = $this->transportState->lockConfigured();
                if ($state['transport'] !== 'sqs') {
                    throw new LogicException('The persisted grading transport is not SQS.');
                }
                $transportGeneration = $state['generation'];
            }

            $events = DB::table($table)
                ->when($grading, fn ($query) => $query->where('transport_generation', $transportGeneration))
                ->where(function ($query) use ($now): void {
                    $query->where(function ($pending) use ($now): void {
                        $pending->where('status', 'pending')->where('available_at', '<=', $now);
                    })->orWhere(function ($expired): void {
                        $expired->where('status', 'claimed')->where('claimed_until', '<=', now('UTC'));
                    });
                })
                ->orderBy('id')
                ->limit($limit)
                ->lock('FOR UPDATE SKIP LOCKED')
                ->get();

            $claimed = [];
            foreach ($events as $event) {
                if ((int) $event->attempts >= (int) $config['max_attempts']) {
                    DB::table($table)->where('id', $event->id)->update([
                        'status' => 'failed',
                        'claim_token' => null,
                        'claimed_until' => null,
                        'last_failure_code' => 'publication_attempts_exhausted',
                        'updated_at' => $now,
                    ]);

                    continue;
                }

                $token = (string) Str::uuid();
                DB::table($table)->where('id', $event->id)->update([
                    'status' => 'claimed',
                    'attempts' => (int) $event->attempts + 1,
                    'claim_token' => $token,
                    'claimed_until' => $now->copy()->addSeconds((int) $config['lease_seconds']),
                    'updated_at' => $now,
                ]);
                $event->claim_token = $token;
                $event->attempts = (int) $event->attempts + 1;
                $claimed[] = $event;
            }

            return $claimed;
        }, 3);
    }

    private function publishGradingEvent(object $event): void
    {
        $payload = $this->decodePayload($event->payload);
        $expected = [
            'event_id' => (string) $event->dispatch_id,
            'event_type' => 'grading.requested',
            'schema_version' => 1,
            'submission_id' => (int) $event->submission_id,
            'grading_cycle_id' => (string) $event->grading_cycle_id,
            'dispatch_generation' => (int) $event->dispatch_generation,
            'transport_generation' => (int) $event->transport_generation,
        ];
        ksort($payload);
        ksort($expected);
        if ($payload !== $expected || (int) $event->schema_version !== 1) {
            throw new LogicException('The grading outbox event does not match the supported schema.');
        }
        $timeout = (int) config('queue.connections.grading_sqs.http.timeout', 25);
        if ((int) config('grading.dispatch_outbox.lease_seconds', 60) <= $timeout) {
            throw new LogicException('The grading outbox lease must exceed the SQS HTTP timeout.');
        }

        Queue::connection('grading_sqs')->pushOn(
            (string) config('grading.sqs.queue'),
            new GradeSubmissionJob(
                (int) $event->submission_id,
                (string) $event->dispatch_id,
                (string) $event->grading_cycle_id,
                'sqs',
                (int) $event->transport_generation,
                (int) $event->schema_version,
                $event->correlation_id === null ? null : (string) $event->correlation_id,
            ),
        );
    }

    private function publishCompletionEvent(object $event): void
    {
        $payload = $this->decodePayload($event->payload);
        $expectedKeys = [
            'assessment_id',
            'assessment_version_id',
            'completed_at',
            'completion_type',
            'event_id',
            'event_type',
            'result_revision',
            'schema_version',
            'submission_id',
        ];
        $payloadKeys = array_keys($payload);
        sort($expectedKeys);
        sort($payloadKeys);
        if (
            $payloadKeys !== $expectedKeys
            || (int) $event->schema_version !== 1
            || ($payload['event_id'] ?? null) !== (string) $event->event_id
            || ($payload['event_type'] ?? null) !== 'assessment.completed'
            || ($payload['schema_version'] ?? null) !== 1
            || ! in_array($payload['completion_type'] ?? null, ['automated', 'manual_review'], true)
            || ! is_string($payload['completed_at'] ?? null)
            || strtotime((string) $payload['completed_at']) === false
            || (int) ($payload['submission_id'] ?? 0) !== (int) $event->submission_id
            || (int) ($payload['assessment_id'] ?? 0) !== (int) $event->assessment_id
            || (int) ($payload['assessment_version_id'] ?? 0) !== (int) $event->assessment_version_id
            || (int) ($payload['result_revision'] ?? 0) !== (int) $event->result_revision
        ) {
            throw new LogicException('The completion outbox event does not match the supported schema.');
        }

        if ($event->correlation_id === null) {
            Queue::connection('grading_sqs')->pushRaw(
                json_encode($payload, JSON_THROW_ON_ERROR),
                (string) config('grading.completion_events.queue', 'assessment-completions'),
            );

            return;
        }

        $queue = Queue::connection('grading_sqs');
        if (! $queue instanceof SqsQueue) {
            throw new LogicException('The completion SQS connection did not resolve to Laravel SqsQueue.');
        }
        $queue->getSqs()->sendMessage([
            'QueueUrl' => $queue->getQueue((string) config('grading.completion_events.queue', 'assessment-completions')),
            'MessageBody' => json_encode($payload, JSON_THROW_ON_ERROR),
            'MessageAttributes' => $event->correlation_id === null ? [] : [
                'correlation_id' => [
                    'DataType' => 'String',
                    'StringValue' => (string) $event->correlation_id,
                ],
            ],
        ]);
    }

    /**
     * @return array<string, mixed>
     *
     * @throws JsonException
     */
    private function decodePayload(mixed $payload): array
    {
        $decoded = json_decode((string) $payload, true, 32, JSON_THROW_ON_ERROR);
        if (! is_array($decoded)) {
            throw new LogicException('The SQS outbox payload must be a JSON object.');
        }

        return $decoded;
    }

    private function acknowledge(string $table, object $event): void
    {
        DB::table($table)
            ->where('id', $event->id)
            ->where('status', 'claimed')
            ->where('claim_token', $event->claim_token)
            ->update([
                'status' => 'published',
                'claim_token' => null,
                'claimed_until' => null,
                'published_at' => now('UTC'),
                'last_failure_code' => null,
                'updated_at' => now('UTC'),
            ]);
    }

    private function defer(string $table, object $event): bool
    {
        $config = config(
            $table === 'grading_dispatch_outbox'
                ? 'grading.dispatch_outbox'
                : 'grading.completion_outbox',
        );
        $attempt = (int) $event->attempts;
        $exhausted = $attempt >= (int) $config['max_attempts'];
        $base = (int) $config['retry_base_seconds'];
        $cap = (int) $config['retry_cap_seconds'];
        $ceiling = min($cap, $base * (2 ** min(max(0, $attempt - 1), 16)));
        $delay = random_int(max(1, intdiv($ceiling, 2)), max(1, $ceiling));

        DB::table($table)
            ->where('id', $event->id)
            ->where('status', 'claimed')
            ->where('claim_token', $event->claim_token)
            ->update([
                'status' => $exhausted ? 'failed' : 'pending',
                'retry_attempts' => (int) $event->retry_attempts + 1,
                'available_at' => now('UTC')->addSeconds($delay),
                'claim_token' => null,
                'claimed_until' => null,
                'last_failure_code' => $exhausted ? 'publication_attempts_exhausted' : 'sqs_publish_failed',
                'updated_at' => now('UTC'),
            ]);

        return $exhausted;
    }

    private function fail(string $table, object $event): void
    {
        DB::table($table)
            ->where('id', $event->id)
            ->where('status', 'claimed')
            ->where('claim_token', $event->claim_token)
            ->update([
                'status' => 'failed',
                'claim_token' => null,
                'claimed_until' => null,
                'last_failure_code' => 'invalid_outbox_event',
                'updated_at' => now('UTC'),
            ]);
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function tableFor(string $type): array
    {
        return match ($type) {
            'grading' => ['grading_dispatch_outbox', 'dispatch_id'],
            'completion' => ['assessment_completion_outbox', 'event_id'],
            default => throw new LogicException('The requested outbox type is unsupported.'),
        };
    }

    private function eventId(object $event, bool $grading): string
    {
        return (string) ($grading ? $event->dispatch_id : $event->event_id);
    }
}
