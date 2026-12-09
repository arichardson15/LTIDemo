<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use LogicException;

class SwitchGradingTransport extends Command
{
    protected $signature = 'grading:transport:switch {transport : database or sqs} {--confirm : Confirm the operator-controlled transport transition}';

    protected $description = 'Switch grading transports only after all unresolved work has drained';

    public function handle(): int
    {
        $target = (string) $this->argument('transport');
        if (! in_array($target, ['database', 'sqs'], true)) {
            $this->error('Transport must be database or sqs.');

            return self::INVALID;
        }
        if (! $this->option('confirm')) {
            $this->error('Use --confirm after setting GRADING_TRANSPORT to the target transport.');

            return self::INVALID;
        }
        if (config('grading.transport') !== $target) {
            $this->error('Set GRADING_TRANSPORT to the target and restart the command process first.');

            return self::INVALID;
        }

        try {
            $generation = DB::transaction(function () use ($target): int {
                $state = DB::table('grading_transport_state')
                    ->where('id', 1)
                    ->lockForUpdate()
                    ->first();
                if ($state === null) {
                    throw new LogicException('Grading transport state is not initialized.');
                }
                if ($state->transport === $target) {
                    return (int) $state->generation;
                }

                $activeSubmissions = DB::table('submissions')
                    ->whereIn('status', ['submitted', 'grading'])
                    ->count();
                $pendingOutbox = DB::table('grading_dispatch_outbox')
                    ->where('status', '!=', 'processed')
                    ->count();
                $databaseQueue = config('queue.connections.database');
                $databaseJobs = 0;
                if (($databaseQueue['driver'] ?? null) === 'database') {
                    $connection = (string) ($databaseQueue['connection'] ?? DB::getDefaultConnection());
                    $table = (string) ($databaseQueue['table'] ?? 'jobs');
                    if (Schema::connection($connection)->hasTable($table)) {
                        $databaseJobs = DB::connection($connection)->table($table)
                            ->where('queue', (string) config('grading.queue', 'grading'))
                            ->count();
                    }
                }

                if ($activeSubmissions > 0 || $pendingOutbox > 0 || $databaseJobs > 0) {
                    throw new LogicException(
                        "Transport switch blocked: {$activeSubmissions} active submissions, {$pendingOutbox} unresolved grading outbox events, and {$databaseJobs} database queue records remain.",
                    );
                }

                DB::table('grading_transport_state')
                    ->where('id', 1)
                    ->increment('generation', 1, [
                        'transport' => $target,
                        'updated_at' => now('UTC'),
                    ]);

                return (int) $state->generation + 1;
            }, 3);
        } catch (LogicException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->info("Grading transport is now {$target} (generation {$generation}).");

        return self::SUCCESS;
    }
}
