<?php

use App\Enums\AssessmentStatus;
use App\Enums\AssessmentVersionStatus;
use App\Enums\QuestionType;
use App\Models\Answer;
use App\Models\Assessment;
use App\Models\AssessmentVersion;
use App\Models\Question;
use App\Models\QuestionOption;
use App\Models\Submission;
use App\Services\StudentAssessmentService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

require __DIR__.'/../vendor/autoload.php';

$application = require __DIR__.'/../bootstrap/app.php';
$application->make(Kernel::class)->bootstrap();

if (
    ! app()->environment('testing')
    || DB::connection()->getDriverName() !== 'mysql'
    || config('database.connections.mysql.database') !== 'ltidemo_grading_test'
    || DB::table('jobs')->where('queue', 'grading')->exists()
) {
    fwrite(STDERR, "Requires an empty grading queue on the isolated ltidemo_grading_test MySQL database.\n");
    exit(2);
}

$assessment = Assessment::factory()->create(['status' => AssessmentStatus::Published]);
$version = AssessmentVersion::factory()->create([
    'assessment_id' => $assessment->id,
    'version_number' => 1,
    'status' => AssessmentVersionStatus::Published,
    'published_at' => now(),
]);
$question = Question::factory()->create([
    'assessment_version_id' => $version->id,
    'type' => QuestionType::MultipleChoice,
    'position' => 1,
    'points' => '1.00',
    'is_required' => true,
]);
$correctOption = QuestionOption::factory()->create([
    'assessment_version_id' => $version->id,
    'question_id' => $question->id,
    'position' => 1,
    'is_correct' => true,
]);
QuestionOption::factory()->create([
    'assessment_version_id' => $version->id,
    'question_id' => $question->id,
    'position' => 2,
    'is_correct' => false,
]);
$submission = Submission::factory()->create([
    'assessment_id' => $assessment->id,
    'assessment_version_id' => $version->id,
]);
Answer::factory()->create([
    'submission_id' => $submission->id,
    'assessment_version_id' => $version->id,
    'question_id' => $question->id,
    'question_type' => QuestionType::MultipleChoice,
    'selected_option_id' => $correctOption->id,
    'response_text' => null,
]);

app(StudentAssessmentService::class)->submit((int) $submission->id, (int) $submission->student_id);
fwrite(STDOUT, (string) $submission->id.PHP_EOL);
