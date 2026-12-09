<?php

namespace App\Console\Commands;

use App\Services\GradingTransportState;
use App\Services\SqsOutboxPublisher;
use Illuminate\Console\Command;

class PublishSqsOutbox extends Command
{
    protected $signature = 'sqs:outbox:publish
        {--type=all : Outbox type: all, grading, or completion}
        {--sleep= : Seconds to wait when no events are available}
        {--batch= : Maximum events to claim per outbox batch}
        {--once : Process one batch and exit}';

    protected $description = 'Publish committed grading and completion outbox events to SQS';

    public function handle(SqsOutboxPublisher $publisher, GradingTransportState $transportState): int
    {
        $type = (string) $this->option('type');
        $sleepOption = $this->option('sleep');
        $sleep = $sleepOption === null
            ? (int) config('grading.sqs.outbox_publisher_sleep_seconds', 2)
            : filter_var($sleepOption, FILTER_VALIDATE_INT);
        $batchOption = $this->option('batch');
        $batch = $batchOption === null
            ? null
            : filter_var($batchOption, FILTER_VALIDATE_INT);
        if (
            ! in_array($type, ['all', 'grading', 'completion'], true)
            || $sleep === false
            || $sleep < 1
            || $sleep > 60
            || ($batch !== null && ($batch === false || $batch < 1 || $batch > 500))
        ) {
            $this->error('Use type all|grading|completion, sleep 1-60, and batch 1-500.');

            return self::INVALID;
        }

        do {
            $counts = ['grading' => null, 'completion' => null];
            if ($type !== 'completion' && $transportState->current()['transport'] === 'sqs') {
                $counts['grading'] = $publisher->publishGradingBatch(
                    $batch ?? (int) config('grading.dispatch_outbox.batch_size', 50),
                );
            } elseif ($type === 'grading') {
                $this->error('The persisted grading transport is not SQS.');

                return self::FAILURE;
            }

            if (
                $type !== 'grading'
                && config('grading.completion_events.enabled', false)
            ) {
                $counts['completion'] = $publisher->publishCompletionBatch(
                    $batch ?? (int) config('grading.completion_outbox.batch_size', 50),
                );
            } elseif ($type === 'completion') {
                $this->error('Assessment completion event publishing is disabled.');

                return self::FAILURE;
            }

            $hasWork = false;
            foreach ($counts as $outboxCounts) {
                if ($outboxCounts !== null) {
                    $hasWork = $hasWork || array_sum($outboxCounts) > 0;
                }
            }
            if ($hasWork) {
                $this->line(json_encode($counts, JSON_THROW_ON_ERROR));
            } elseif (! $this->option('once')) {
                sleep($sleep);
            }
        } while (! $this->option('once'));

        return self::SUCCESS;
    }
}
