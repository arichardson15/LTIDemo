<?php

namespace App\Console\Commands;

use App\Contracts\GradingProvider;
use App\Enums\SubmissionStatus;
use App\Services\GradingSqsConfiguration;
use App\Services\GradingTransportState;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Queue\SqsQueue;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Throwable;

class GradingStatusReport extends Command
{
    protected $signature = 'grading:status {--hours=24 : Lookback window for retry and latency metrics}';

    protected $description = 'Report grading queue, submission, recovery, and latency health';

    public function handle(): int
    {
        $hours = filter_var($this->option('hours'), FILTER_VALIDATE_INT);
        if ($hours === false || $hours < 1 || $hours > 8760) {
            $this->error('The hours option must be an integer from 1 to 8760.');

            return self::INVALID;
        }

        $transport = app(GradingTransportState::class)->current()['transport'];
        $queueMetrics = $transport === 'database'
            ? $this->databaseQueueMetrics()
            : $this->sqsQueueMetrics();

        $submissionCounts = DB::table('submissions')
            ->select('status', DB::raw('COUNT(*) AS total'))
            ->groupBy('status')
            ->pluck('total', 'status');
        $expiredClaims = DB::table('submissions')
            ->where('status', SubmissionStatus::Grading->value)
            ->where('grading_claimed_at', '<=', now()->subSeconds((int) config('grading.lease_seconds', 60)))
            ->count();

        $since = CarbonImmutable::now()->subHours($hours);
        $events = DB::table('grading_events')
            ->leftJoin('submissions', 'submissions.id', '=', 'grading_events.submission_id')
            ->where('grading_events.created_at', '>=', $since)
            ->orderBy('grading_events.id')
            ->get([
                'grading_events.submission_id',
                'grading_events.event_type',
                'grading_events.logical_attempt',
                'grading_events.created_at',
                'grading_events.occurred_at_us',
            ]);
        $latencies = $this->latencies($events);
        $eventCounts = $events->countBy('event_type');
        $circuit = app(GradingProvider::class)->circuitSnapshot();
        $dispatchOutbox = DB::table('grading_dispatch_outbox')
            ->select('status', DB::raw('COUNT(*) AS total'))
            ->groupBy('status')
            ->pluck('total', 'status');
        $completionOutbox = DB::table('assessment_completion_outbox')
            ->select('status', DB::raw('COUNT(*) AS total'))
            ->groupBy('status')
            ->pluck('total', 'status');

        $this->table(['Queue metric', 'Count / value'], [
            ['Transport', $transport],
            ...$queueMetrics,
            ['Expired grading claims', $expiredClaims],
            ['External grading circuit state', $circuit['state']],
            [
                'External grading circuit open until',
                $circuit['open_until'] === null ? 'not open' : CarbonImmutable::createFromTimestamp($circuit['open_until'])->toIso8601String(),
            ],
        ]);
        $this->table(['Submission status', 'Count'], collect(SubmissionStatus::cases())
            ->map(fn (SubmissionStatus $status): array => [
                $status->value,
                (int) ($submissionCounts[$status->value] ?? 0),
            ])->all());
        $this->table(['Grading metric', 'Value'], [
            ["Processing latency p50/p95 seconds ({$hours}h)", $this->percentiles($latencies['processing'])],
            ["End-to-end latency p50/p95 seconds ({$hours}h)", $this->percentiles($latencies['end_to_end'])],
            ['Queue deliveries', (int) ($eventCounts['job_delivered'] ?? 0)],
            ['Duplicate deliveries', (int) ($eventCounts['duplicate_delivery'] ?? 0)],
            ['Retryable failures', (int) ($eventCounts['retryable_failure'] ?? 0)],
            ['Permanent failures', (int) ($eventCounts['permanent_failure'] ?? 0)],
            ['Recovery dispatches', (int) ($eventCounts['recovery_dispatched'] ?? 0)],
            ['Recovery exhaustion events', (int) ($eventCounts['recovery_exhausted'] ?? 0)],
            ['Circuit short-circuit deferrals', (int) ($eventCounts['circuit_short_circuit'] ?? 0)],
            ['Circuit state transitions', (int) ($eventCounts['circuit_state_transition'] ?? 0)],
            ['Grading outbox pending/claimed/published/failed', $this->outboxSummary($dispatchOutbox)],
            ['Grading outbox total publish attempts', (int) DB::table('grading_dispatch_outbox')->sum('attempts')],
            ['Completion outbox pending/claimed/published/failed', $this->outboxSummary($completionOutbox)],
            ['Completion outbox total publish attempts', (int) DB::table('assessment_completion_outbox')->sum('attempts')],
        ]);

        return self::SUCCESS;
    }

    /**
     * @return list<array{0: string, 1: int|string}>
     */
    private function databaseQueueMetrics(): array
    {
        $queueConfig = config('queue.connections.database');
        $connection = (string) ($queueConfig['connection'] ?? DB::getDefaultConnection());
        $table = (string) ($queueConfig['table'] ?? 'jobs');
        $queue = DB::connection($connection)->table($table)
            ->where('queue', config('grading.queue', 'grading'));
        $now = now()->timestamp;
        $ready = (clone $queue)->whereNull('reserved_at')->where('available_at', '<=', $now);
        $oldest = (clone $ready)->min('created_at');
        $failedConfig = config('queue.failed');
        $failedCount = DB::connection((string) ($failedConfig['database'] ?? DB::getDefaultConnection()))
            ->table((string) ($failedConfig['table'] ?? 'failed_jobs'))
            ->where('queue', config('grading.queue', 'grading'))
            ->count();

        return [
            ['Ready pending (exact)', (clone $ready)->count()],
            ['Reserved (exact)', (clone $queue)->whereNotNull('reserved_at')->count()],
            ['Delayed (exact)', (clone $queue)->whereNull('reserved_at')->where('available_at', '>', $now)->count()],
            ['Failed Laravel queue records (exact)', $failedCount],
            ['Oldest ready job age (seconds, exact)', $oldest === null ? 'none' : max(0, $now - (int) $oldest)],
            ['SQS queue/DLQ metrics', 'not applicable'],
        ];
    }

    /**
     * @return list<array{0: string, 1: int|string}>
     */
    private function sqsQueueMetrics(): array
    {
        try {
            app(GradingSqsConfiguration::class)->assertSafe();
            $queue = Queue::connection('grading_sqs');
            if (! $queue instanceof SqsQueue) {
                throw new \LogicException('The grading SQS connection did not resolve to Laravel SqsQueue.');
            }

            $readAttributes = function (string $name) use ($queue): array {
                $response = $queue->getSqs()->getQueueAttributes([
                    'QueueUrl' => $queue->getQueue($name),
                    'AttributeNames' => [
                        'ApproximateNumberOfMessages',
                        'ApproximateNumberOfMessagesDelayed',
                        'ApproximateNumberOfMessagesNotVisible',
                        'ApproximateAgeOfOldestMessage',
                    ],
                ]);

                return $response['Attributes'] ?? [];
            };
            $active = $readAttributes((string) config('grading.sqs.queue'));
            $dead = $readAttributes((string) config('grading.sqs.dead_letter_queue'));

            return [
                ['Visible messages (SQS approximate)', (int) ($active['ApproximateNumberOfMessages'] ?? 0)],
                ['Delayed messages (SQS approximate)', (int) ($active['ApproximateNumberOfMessagesDelayed'] ?? 0)],
                ['In-flight messages (SQS approximate)', (int) ($active['ApproximateNumberOfMessagesNotVisible'] ?? 0)],
                ['Oldest message age seconds (SQS approximate)', $active['ApproximateAgeOfOldestMessage'] ?? 'not reported'],
                ['Dead-letter messages (SQS approximate)', (int) ($dead['ApproximateNumberOfMessages'] ?? 0)],
                ['Dead-letter oldest age seconds (SQS approximate)', $dead['ApproximateAgeOfOldestMessage'] ?? 'not reported'],
                ['Database queue metrics', 'not applicable'],
            ];
        } catch (Throwable $exception) {
            Log::warning('SQS operational metrics are unavailable.', ['failure_type' => $exception::class]);

            return [
                ['SQS queue/DLQ metrics', 'unavailable; see sanitized application logs'],
                ['Database queue metrics', 'not applicable'],
            ];
        }
    }

    /**
     * @param  Collection<string, int|string>  $counts
     */
    private function outboxSummary(Collection $counts): string
    {
        return collect(['pending', 'claimed', 'published', 'failed', 'processed'])
            ->map(fn (string $status): string => $status.'='.(int) ($counts[$status] ?? 0))
            ->implode(', ');
    }

    /**
     * @param  Collection<int, object>  $events
     * @return array{processing: list<float>, end_to_end: list<float>}
     */
    private function latencies($events): array
    {
        $starts = [];
        $endToEndStarts = [];
        $processing = [];
        $endToEnd = [];

        foreach ($events as $event) {
            if ($event->event_type === 'submission_queued') {
                $endToEndStarts[$event->submission_id] = (int) $event->occurred_at_us;
            } elseif ($event->event_type === 'claim_acquired' && $event->logical_attempt !== null) {
                $starts[$event->submission_id.':'.$event->logical_attempt] = (int) $event->occurred_at_us;
            } elseif ($event->event_type === 'grading_completed' && $event->logical_attempt !== null) {
                $key = $event->submission_id.':'.$event->logical_attempt;
                $completedAtUs = (int) $event->occurred_at_us;
                if (isset($starts[$key])) {
                    $processing[] = max(0, $completedAtUs - $starts[$key]) / 1_000_000;
                }
                if (isset($endToEndStarts[$event->submission_id])) {
                    $endToEnd[] = max(0, $completedAtUs - $endToEndStarts[$event->submission_id]) / 1_000_000;
                }
            }
        }

        return ['processing' => $processing, 'end_to_end' => $endToEnd];
    }

    /**
     * @param  list<float>  $values
     */
    private function percentiles(array $values): string
    {
        if ($values === []) {
            return 'no completed samples';
        }

        sort($values);
        $p50 = $values[(int) floor((count($values) - 1) * 0.50)];
        $p95 = $values[(int) floor((count($values) - 1) * 0.95)];

        return number_format($p50, 3).' / '.number_format($p95, 3);
    }
}
