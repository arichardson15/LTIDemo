<?php

namespace App\Console\Commands;

use App\Services\GradingService;
use Illuminate\Console\Command;

class RetryFailedGrading extends Command
{
    protected $signature = 'grading:retry {submission : Submission ID}';

    protected $description = 'Reset and enqueue one grading_failed submission using its captured grading policy';

    public function handle(GradingService $service): int
    {
        $submissionId = filter_var($this->argument('submission'), FILTER_VALIDATE_INT);
        if ($submissionId === false || $submissionId < 1) {
            $this->error('The submission ID must be a positive integer.');

            return self::INVALID;
        }

        if (! $service->retryFailedSubmission($submissionId)) {
            $this->error('The submission does not exist or is not in grading_failed state.');

            return self::FAILURE;
        }

        $this->info("Submission {$submissionId} was queued for grading using its captured policy.");

        return self::SUCCESS;
    }
}
