<?php

namespace App\Console\Commands;

use App\Services\ReportingReconciliationService;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

class ReconcileReportingData extends Command
{
    protected $signature = 'reporting:reconcile
        {--type=all : One of all, assessments, versions, submissions, or results}
        {--after-id=0 : Keyset cursor for this bounded page}
        {--limit=100 : Maximum source/projection IDs to compare}
        {--repair : Enqueue repair snapshots; without this option the command is read-only}
        {--run-id= : Stable UUID to make repeated repair pages idempotent}';

    protected $description = 'Compare bounded MySQL source pages with SQL Server reporting projections';

    public function handle(ReportingReconciliationService $reconciliation): int
    {
        $type = (string) $this->option('type');
        $afterId = filter_var($this->option('after-id'), FILTER_VALIDATE_INT);
        $limit = filter_var($this->option('limit'), FILTER_VALIDATE_INT);
        $types = $type === 'all' ? ['assessments', 'versions', 'submissions', 'results'] : [$type];
        if (
            ! in_array($type, ['all', 'assessments', 'versions', 'submissions', 'results'], true)
            || $afterId === false
            || $afterId < 0
            || $limit === false
            || $limit < 1
            || $limit > 500
        ) {
            $this->error('Type, after-id, or limit is invalid.');

            return self::INVALID;
        }
        $runId = (string) ($this->option('run-id') ?? Str::uuid());
        if (! Str::isUuid($runId)) {
            $this->error('The run-id option must be a UUID.');

            return self::INVALID;
        }

        foreach ($types as $currentType) {
            $result = $reconciliation->inspect(
                $currentType,
                $afterId,
                $limit,
                (bool) $this->option('repair'),
                $runId,
            );
            $this->line(json_encode($result, JSON_THROW_ON_ERROR));
        }
        if (! $this->option('repair')) {
            $this->comment('Read-only reconciliation; unexpected projection rows are reported but never deleted.');
        } else {
            $this->comment("Use --run-id={$runId} to make retries of this repair batch idempotent.");
        }

        return self::SUCCESS;
    }
}
