<?php

use App\Enums\SubmissionStatus;
use App\Models\QuestionGradingOutcome;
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
    $submission->status !== SubmissionStatus::Graded
    || Result::query()->where('submission_id', $submissionId)->count() !== 1
    || QuestionGradingOutcome::query()->where('submission_id', $submissionId)->count() !== 1
) {
    fwrite(STDERR, "The outage simulation submission did not finish grading exactly once.\n");
    exit(1);
}

fwrite(STDOUT, "Submission {$submissionId} recovered and graded exactly once.\n");
