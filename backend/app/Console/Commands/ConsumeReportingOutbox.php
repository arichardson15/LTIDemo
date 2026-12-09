<?php

namespace App\Console\Commands;

use App\Services\ReportingOutboxConsumer;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use PDOException;

class ConsumeReportingOutbox extends Command
{
    protected $signature = 'reporting:consume
        {--sleep=2 : Seconds to wait when no events are available}
        {--batch=50 : Maximum events to claim per batch}
        {--once : Process one batch and exit}';

    protected $description = 'Project bounded MySQL reporting outbox batches into SQL Server';

    public function handle(ReportingOutboxConsumer $consumer): int
    {
        $sleep = filter_var($this->option('sleep'), FILTER_VALIDATE_INT);
        $batch = filter_var($this->option('batch'), FILTER_VALIDATE_INT);
        if ($sleep === false || $sleep < 1 || $sleep > 60 || $batch === false || $batch < 1 || $batch > 500) {
            $this->error('Sleep must be 1-60 seconds and batch must be 1-500 events.');

            return self::INVALID;
        }

        do {
            try {
                $counts = $consumer->processBatch($batch);
                if (array_sum($counts) > 0) {
                    $this->line(json_encode($counts, JSON_THROW_ON_ERROR));
                } elseif (! $this->option('once')) {
                    sleep($sleep);
                }
            } catch (PDOException $exception) {
                DB::purge('reporting_writer');
                Log::warning('Reporting consumer could not reach SQL Server or its schema.', [
                    'failure_type' => $exception::class,
                    'sql_state' => (string) ($exception->errorInfo[0] ?? $exception->getCode()),
                ]);
                if (! $this->option('once')) {
                    sleep($sleep);
                } else {
                    $this->error('Reporting store is unavailable or not migrated.');

                    return self::FAILURE;
                }
            } catch (\RuntimeException $exception) {
                if (! str_contains($exception->getMessage(), 'schema is not ready')) {
                    throw $exception;
                }
                if (! $this->option('once')) {
                    sleep($sleep);
                } else {
                    $this->error('Reporting projection schema is not ready.');

                    return self::FAILURE;
                }
            }
        } while (! $this->option('once'));

        return self::SUCCESS;
    }
}
