<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class RetryReportingEvent extends Command
{
    protected $signature = 'reporting:retry {event-id : Failed outbox event UUID}';

    protected $description = 'Requeue a failed reporting event within its bounded manual retry budget';

    public function handle(): int
    {
        $eventId = (string) $this->argument('event-id');
        if (! Str::isUuid($eventId)) {
            $this->error('The event-id must be a UUID.');

            return self::INVALID;
        }

        $result = DB::transaction(function () use ($eventId): string {
            $event = DB::table('reporting_outbox')
                ->where('event_id', $eventId)
                ->lockForUpdate()
                ->first();
            if ($event === null || $event->status !== 'failed') {
                return 'not_failed';
            }
            if ((int) $event->manual_retries >= (int) config('reporting.outbox.max_manual_retries', 3)) {
                return 'retry_budget_exhausted';
            }

            DB::table('reporting_outbox')->where('id', $event->id)->update([
                'status' => 'pending',
                'attempts' => 0,
                'manual_retries' => (int) $event->manual_retries + 1,
                'available_at' => now('UTC'),
                'claim_token' => null,
                'claimed_until' => null,
                'last_failure_code' => null,
                'updated_at' => now('UTC'),
            ]);

            return 'requeued';
        }, 3);

        if ($result === 'not_failed') {
            $this->error('The event does not exist in the failed state.');

            return self::FAILURE;
        }
        if ($result === 'retry_budget_exhausted') {
            $this->error('The event has exhausted its manual retry budget.');

            return self::FAILURE;
        }

        $this->info('Failed reporting event requeued.');

        return self::SUCCESS;
    }
}
