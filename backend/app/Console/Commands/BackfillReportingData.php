<?php

namespace App\Console\Commands;

use App\Services\ReportingBackfillService;
use Illuminate\Console\Command;

class BackfillReportingData extends Command
{
    protected $signature = 'reporting:backfill
        {--type=all : One of all, assessments, submissions, or results}
        {--batch=100 : Maximum source records per type}
        {--dry-run : Inspect the next bounded page without enqueueing events}';

    protected $description = 'Queue resumable authoritative snapshots through the reporting outbox';

    public function handle(ReportingBackfillService $backfill): int
    {
        $type = (string) $this->option('type');
        $batch = filter_var($this->option('batch'), FILTER_VALIDATE_INT);
        if (
            ! in_array($type, ['all', 'assessments', 'submissions', 'results'], true)
            || $batch === false
            || $batch < 1
            || $batch > 500
        ) {
            $this->error('Type must be all/assessments/submissions/results and batch must be 1-500.');

            return self::INVALID;
        }

        $summary = $backfill->run($type, $batch, (bool) $this->option('dry-run'));
        foreach ($summary as $sourceType => $row) {
            $this->line(sprintf(
                '%s: processed=%d last_id=%d complete=%s',
                $sourceType,
                $row['processed'],
                $row['last_id'],
                $row['complete'] ? 'yes' : 'no',
            ));
        }
        if ($this->option('dry-run')) {
            $this->comment('Dry run only; rerun without --dry-run to enqueue these snapshots.');
        } elseif (collect($summary)->contains(fn (array $row): bool => ! $row['complete'])) {
            $this->comment('Run this command again to continue from the saved keyset cursors.');
        }

        return self::SUCCESS;
    }
}
