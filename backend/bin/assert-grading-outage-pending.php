<?php

use App\Enums\SubmissionStatus;
use App\Models\Result;
use App\Models\Submission;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

require __DIR__.'/../vendor/autoload.php';

$application = require __DIR__.'/../bootstrap/app.php';
$application->make(Kernel::class)->bootstrap();

$submissionId = filter_var($argv[1] ?? null, FILTER_VALIDATE_INT);
if (
    ! app()->environment('testing')
    || DB::connection()->getDriverName() !== 'mysql'
    || config('database.connections.mysql.database') !== 'ltidemo_grading_test'
    || $submissionId === false
    || $submissionId === null
    || $submissionId < 1
) {
    fwrite(STDERR, "Requires a submission ID and the isolated ltidemo_grading_test MySQL database.\n");
    exit(2);
}

$submission = Submission::query()->findOrFail($submissionId);
if (
    $submission->status !== SubmissionStatus::Submitted
    || $submission->grading_claim_token !== null
    || $submission->grading_attempts !== 1
    || Result::query()->where('submission_id', $submissionId)->exists()
) {
    fwrite(STDERR, json_encode([
        'status' => $submission->status->value,
        'claim_token_present' => $submission->grading_claim_token !== null,
        'logical_attempts' => $submission->grading_attempts,
        'result_exists' => Result::query()->where('submission_id', $submissionId)->exists(),
        'grading_job_id' => $submission->grading_job_id,
        'queue_jobs' => DB::table('jobs')->where('queue', 'grading')->count(),
    ], JSON_THROW_ON_ERROR).PHP_EOL);
    exit(1);
}

fwrite(STDOUT, "Submission {$submissionId} remains pending with its queue job after the outage.\n");
