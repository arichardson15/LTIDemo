<?php

namespace Tests\Feature;

use App\Enums\AssessmentStatus;
use App\Enums\AssessmentVersionStatus;
use App\Enums\GradingMethod;
use App\Enums\ProficiencyLevel;
use App\Enums\QuestionType;
use App\Enums\SubmissionStatus;
use App\Enums\UserRole;
use App\Models\Answer;
use App\Models\Assessment;
use App\Models\AssessmentVersion;
use App\Models\Question;
use App\Models\QuestionOption;
use App\Models\Result;
use App\Models\Submission;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;
use ValueError;

class AssessmentDatabaseTest extends TestCase
{
    use RefreshDatabase;

    public function test_user_role_defaults_to_student_and_invalid_enum_values_are_rejected(): void
    {
        DB::table('users')->insert([
            'name' => 'Default Role User',
            'email' => 'default-role@example.com',
            'password' => 'password',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $user = User::query()->where('email', 'default-role@example.com')->firstOrFail();
        $this->assertSame(UserRole::Student, $user->role);

        $this->expectException(ValueError::class);
        $user->role = 'invalid-role';
    }

    public function test_database_rejects_roles_outside_the_backed_enum_on_mysql(): void
    {
        $this->requireMySqlChecks();

        $this->expectException(QueryException::class);
        DB::table('users')->insert([
            'name' => 'Invalid Role User',
            'email' => 'invalid-role@example.com',
            'password' => 'password',
            'role' => 'invalid-role',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function test_assessment_supports_multiple_versions_with_distinct_content(): void
    {
        $assessment = Assessment::factory()->create();
        $first = AssessmentVersion::factory()->create([
            'assessment_id' => $assessment->id,
            'version_number' => 1,
            'title' => 'Original',
            'status' => AssessmentVersionStatus::Published,
        ]);
        $second = AssessmentVersion::factory()->versionNumber(2)->create([
            'assessment_id' => $assessment->id,
            'title' => 'Revised',
        ]);

        $this->assertCount(2, $assessment->versions);
        $this->assertSame('Original', $first->fresh()->title);
        $this->assertSame('Revised', $second->title);
    }

    public function test_student_can_have_multiple_attempts_without_overwriting_history(): void
    {
        $assessment = Assessment::factory()->create();
        $version = AssessmentVersion::factory()->create(['assessment_id' => $assessment->id]);
        $student = User::factory()->student()->create();

        $first = $this->createSubmission($assessment, $version, $student, 1);
        $second = $this->createSubmission($assessment, $version, $student, 2);

        $this->assertCount(2, $student->submissions);
        $this->assertNotSame($first->id, $second->id);
    }

    public function test_duplicate_attempt_numbers_are_rejected(): void
    {
        $assessment = Assessment::factory()->create();
        $version = AssessmentVersion::factory()->create(['assessment_id' => $assessment->id]);
        $student = User::factory()->student()->create();

        $this->createSubmission($assessment, $version, $student, 1);

        $this->expectException(QueryException::class);
        $this->createSubmission($assessment, $version, $student, 1);
    }

    public function test_duplicate_answers_for_a_question_in_one_submission_are_rejected(): void
    {
        [$assessment, $version, $student, $submission, $question] = $this->assessmentQuestionSubmission();
        Answer::factory()->create([
            'submission_id' => $submission->id,
            'assessment_version_id' => $version->id,
            'question_id' => $question->id,
        ]);

        $this->expectException(QueryException::class);
        Answer::factory()->create([
            'submission_id' => $submission->id,
            'assessment_version_id' => $version->id,
            'question_id' => $question->id,
        ]);
    }

    public function test_answer_cannot_reference_a_question_from_another_assessment_version(): void
    {
        [$assessment, $version, $student, $submission] = $this->assessmentQuestionSubmission();
        $otherAssessment = Assessment::factory()->create();
        $otherVersion = AssessmentVersion::factory()->create(['assessment_id' => $otherAssessment->id]);
        $otherQuestion = Question::factory()->create(['assessment_version_id' => $otherVersion->id]);

        $this->expectException(QueryException::class);
        Answer::factory()->create([
            'submission_id' => $submission->id,
            'assessment_version_id' => $otherVersion->id,
            'question_id' => $otherQuestion->id,
        ]);
    }

    public function test_selected_option_must_belong_to_the_answered_question(): void
    {
        [$assessment, $version, $student, $submission, $question] = $this->assessmentQuestionSubmission(
            QuestionType::MultipleChoice,
        );
        $otherQuestion = Question::factory()->create([
            'assessment_version_id' => $version->id,
            'position' => 2,
        ]);
        $otherOption = QuestionOption::factory()->create([
            'assessment_version_id' => $version->id,
            'question_id' => $otherQuestion->id,
        ]);

        $this->expectException(QueryException::class);
        Answer::factory()->create([
            'submission_id' => $submission->id,
            'assessment_version_id' => $version->id,
            'question_id' => $question->id,
            'selected_option_id' => $otherOption->id,
            'response_text' => null,
        ]);
    }

    public function test_database_rejects_invalid_answer_field_combinations_on_mysql(): void
    {
        $this->requireMySqlChecks();
        [$assessment, $version, $student, $submission, $question] = $this->assessmentQuestionSubmission();

        $option = QuestionOption::factory()->create([
            'assessment_version_id' => $version->id,
            'question_id' => $question->id,
        ]);
        foreach ([
            ['selected_option_id' => null, 'response_text' => null],
            ['selected_option_id' => $option->id, 'response_text' => 'Text'],
            [
                'selected_option_id' => $option->id,
                'response_text' => null,
                'question_type' => QuestionType::FreeText->value,
            ],
        ] as $invalidAnswer) {
            $attributes = [
                'submission_id' => $submission->id,
                'assessment_version_id' => $version->id,
                'question_id' => $question->id,
                'selected_option_id' => $invalidAnswer['selected_option_id'],
                'response_text' => $invalidAnswer['response_text'],
            ];
            if (isset($invalidAnswer['question_type'])) {
                $attributes['question_type'] = $invalidAnswer['question_type'];
            }

            try {
                Answer::query()->create($attributes);
                $this->fail('MySQL accepted an invalid answer shape.');
            } catch (QueryException) {
                $this->assertTrue(true);
            }
        }
    }

    public function test_database_rejects_invalid_score_ranges_on_mysql(): void
    {
        $this->requireMySqlChecks();
        $submission = Submission::factory()->create();

        foreach ([
            ['score' => 1.00, 'max_score' => 0.00],
            ['score' => 2.00, 'max_score' => 1.00],
            ['score' => -1.00, 'max_score' => 1.00],
        ] as $score) {
            try {
                $this->createResult($submission, $score);
                $this->fail('MySQL accepted an invalid score range.');
            } catch (QueryException) {
                $this->assertTrue(true);
            }
        }
    }

    public function test_multiple_result_revisions_are_preserved(): void
    {
        $submission = Submission::factory()->create();
        $first = $this->createResult($submission, ['revision' => 1]);
        $second = $this->createResult($submission, [
            'revision' => 2,
            'score' => 0.75,
            'max_score' => 1.00,
        ]);

        $this->assertCount(2, $submission->results);
        $this->assertSame(1, $first->fresh()->revision);
        $this->assertSame(2, $second->revision);
    }

    public function test_evaluator_deletion_is_restricted_when_attributed_to_a_result(): void
    {
        $evaluator = User::factory()->evaluator()->create();
        $submission = Submission::factory()->create();
        $this->createResult($submission, [
            'graded_by' => $evaluator->id,
            'grading_method' => GradingMethod::Manual,
        ]);

        $this->expectException(QueryException::class);
        $evaluator->delete();
    }

    public function test_published_assessment_edits_use_a_new_version_and_preserve_old_content(): void
    {
        $assessment = Assessment::factory()->create([
            'status' => AssessmentStatus::Published,
        ]);
        $firstVersion = AssessmentVersion::factory()->create([
            'assessment_id' => $assessment->id,
            'version_number' => 1,
            'status' => AssessmentVersionStatus::Published,
        ]);
        $originalQuestion = Question::factory()->create([
            'assessment_version_id' => $firstVersion->id,
            'prompt' => 'Original published prompt',
        ]);
        $secondVersion = AssessmentVersion::factory()->versionNumber(2)->create([
            'assessment_id' => $assessment->id,
        ]);
        Question::factory()->create([
            'assessment_version_id' => $secondVersion->id,
            'prompt' => 'Updated prompt',
        ]);

        $this->assertSame('Original published prompt', $originalQuestion->fresh()->prompt);
        $this->assertDatabaseHas('questions', [
            'assessment_version_id' => $firstVersion->id,
            'prompt' => 'Original published prompt',
        ]);
    }

    public function test_correct_answers_and_grading_guides_are_hidden_from_serialization(): void
    {
        [$assessment, $version, $student, $submission, $question] = $this->assessmentQuestionSubmission(
            QuestionType::MultipleChoice,
        );
        $question->grading_guide = 'Secret grading guide';
        $question->save();
        $option = QuestionOption::factory()->correct()->create([
            'assessment_version_id' => $version->id,
            'question_id' => $question->id,
        ]);

        $this->assertArrayNotHasKey('grading_guide', $question->fresh()->toArray());
        $this->assertArrayNotHasKey('is_correct', $option->toArray());
    }

    public function test_assessment_submission_answer_and_result_relationships_are_available(): void
    {
        $admin = User::factory()->administrator()->create();
        $evaluator = User::factory()->evaluator()->create();
        $assessment = Assessment::factory()->create(['created_by' => $admin->id]);
        $version = AssessmentVersion::factory()->create([
            'assessment_id' => $assessment->id,
            'created_by' => $admin->id,
        ]);
        $question = Question::factory()->create([
            'assessment_version_id' => $version->id,
            'type' => QuestionType::MultipleChoice,
        ]);
        $option = QuestionOption::factory()->correct()->create([
            'assessment_version_id' => $version->id,
            'question_id' => $question->id,
        ]);
        $student = User::factory()->student()->create();
        $submission = $this->createSubmission($assessment, $version, $student, 1);
        $answer = Answer::factory()->create([
            'submission_id' => $submission->id,
            'assessment_version_id' => $version->id,
            'question_id' => $question->id,
            'selected_option_id' => $option->id,
            'response_text' => null,
        ]);
        $result = $this->createResult($submission, [
            'grading_method' => GradingMethod::Manual,
            'graded_by' => $evaluator->id,
        ]);

        $this->assertTrue($assessment->creator->is($admin));
        $this->assertTrue($version->assessment->is($assessment));
        $this->assertTrue($version->creator->is($admin));
        $this->assertTrue($question->assessmentVersion->is($version));
        $this->assertTrue($option->question->is($question));
        $this->assertTrue($option->assessmentVersion->is($version));
        $this->assertTrue($submission->assessment->is($assessment));
        $this->assertTrue($submission->assessmentVersion->is($version));
        $this->assertTrue($submission->student->is($student));
        $this->assertTrue($answer->submission->is($submission));
        $this->assertTrue($answer->question->is($question));
        $this->assertTrue($answer->assessmentVersion->is($version));
        $this->assertTrue($answer->selectedOption->is($option));
        $this->assertTrue($result->submission->is($submission));
        $this->assertTrue($result->grader->is($evaluator));
        $this->assertTrue($admin->createdAssessments->contains($assessment));
        $this->assertTrue($student->submissions->contains($submission));
        $this->assertTrue($evaluator->gradedResults->contains($result));
    }

    public function test_demo_seeder_is_deterministic_and_idempotent(): void
    {
        $this->seed();
        $countsAfterFirstRun = $this->demoDataCounts();
        $this->seed();

        $this->assertSame($countsAfterFirstRun, $this->demoDataCounts());
    }

    private function assessmentQuestionSubmission(QuestionType $type = QuestionType::FreeText): array
    {
        $assessment = Assessment::factory()->create();
        $version = AssessmentVersion::factory()->create(['assessment_id' => $assessment->id]);
        $student = User::factory()->student()->create();
        $submission = $this->createSubmission($assessment, $version, $student, 1);
        $question = Question::factory()->create([
            'assessment_version_id' => $version->id,
            'type' => $type,
        ]);

        return [$assessment, $version, $student, $submission, $question];
    }

    private function createSubmission(
        Assessment $assessment,
        AssessmentVersion $version,
        User $student,
        int $attemptNumber,
    ): Submission {
        return Submission::factory()->create([
            'assessment_id' => $assessment->id,
            'assessment_version_id' => $version->id,
            'student_id' => $student->id,
            'attempt_number' => $attemptNumber,
            'status' => SubmissionStatus::Submitted,
            'submitted_at' => now(),
        ]);
    }

    private function createResult(Submission $submission, array $overrides = []): Result
    {
        return Result::factory()->create(array_merge([
            'submission_id' => $submission->id,
            'revision' => 1,
            'score' => 1.00,
            'max_score' => 1.00,
            'proficiency_level' => ProficiencyLevel::A1,
            'grading_method' => GradingMethod::Automated,
            'grading_version' => 'test-rubric-v1',
            'graded_by' => null,
            'graded_at' => now(),
        ], $overrides));
    }

    private function requireMySqlChecks(): void
    {
        if (DB::connection()->getDriverName() !== 'mysql') {
            $this->markTestSkipped('MySQL CHECK constraints are verified in the isolated MySQL suite.');
        }
    }

    private function demoDataCounts(): array
    {
        return [
            User::query()->count(),
            Assessment::query()->count(),
            AssessmentVersion::query()->count(),
            Question::query()->count(),
            QuestionOption::query()->count(),
            Submission::query()->count(),
            Answer::query()->count(),
            Result::query()->count(),
        ];
    }
}
