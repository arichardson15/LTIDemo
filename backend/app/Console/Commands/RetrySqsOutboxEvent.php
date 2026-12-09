<?php

namespace App\Console\Commands;

use App\Services\SqsOutboxPublisher;
use Illuminate\Console\Command;

class RetrySqsOutboxEvent extends Command
{
    protected $signature = 'sqs:outbox:retry {type : grading or completion} {event_id : Stable outbox event UUID}';

    protected $description = 'Manually retry one exhausted SQS outbox event within its configured retry budget';

    public function handle(SqsOutboxPublisher $publisher): int
    {
        try {
            $result = $publisher->retryExhausted(
                (string) $this->argument('type'),
                (string) $this->argument('event_id'),
            );
        } catch (\LogicException $exception) {
            $this->error($exception->getMessage());

            return self::INVALID;
        }

        if (! $result['retried']) {
            $this->error('Event was not retried: '.$result['status'].'.');

            return self::FAILURE;
        }

        $this->info('Outbox event returned to pending publication.');

        return self::SUCCESS;
    }
}
