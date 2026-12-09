<?php

namespace App\Console\Commands;

use App\Services\GradingService;
use Illuminate\Console\Command;

class RecoverSubmissionGrading extends Command
{
    protected $signature = 'grading:recover {--limit=100}';

    protected $description = 'Requeue submitted assessments with missing work and expired grading claims';

    public function handle(GradingService $service): int
    {
        $limit = filter_var($this->option('limit'), FILTER_VALIDATE_INT);
        if ($limit === false || $limit < 1 || $limit > 1000) {
            $this->error('The limit must be an integer from 1 to 1000.');

            return self::INVALID;
        }

        $result = $service->recover($limit);
        $this->info(
            "Recovered {$result['recovered']} grading tasks; skipped {$result['skipped']} changed tasks; exhausted {$result['exhausted']} recovery budgets.",
        );

        return self::SUCCESS;
    }
}
