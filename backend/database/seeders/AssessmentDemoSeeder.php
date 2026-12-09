<?php

namespace Database\Seeders;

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
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;
use RuntimeException;

class AssessmentDemoSeeder extends Seeder
{
    public function run(): void
    {
        if (! app()->environment(['local', 'testing'])) {
            return;
        }

        $password = config('auth.demo_account_password');

        if (! is_string($password) || $password === '') {
            throw new RuntimeException('DEMO_ACCOUNT_PASSWORD must be set in local and testing environments.');
        }

        $admin = $this->upsertUser('admin@example.com', 'Demo Administrator', UserRole::Administrator, $password);
        $evaluator = $this->upsertUser('evaluator@example.com', 'Demo Evaluator', UserRole::Evaluator, $password);
        $student = $this->upsertUser('test@example.com', 'Demo Student', UserRole::Student, $password);

        $assessment = Assessment::query()->firstOrCreate(
            ['slug' => 'english-foundations'],
            [
                'created_by' => $admin->id,
                'status' => AssessmentStatus::Published,
            ],
        );

        $version = AssessmentVersion::query()->firstOrCreate(
            ['assessment_id' => $assessment->id, 'version_number' => 1],
            [
                'title' => 'English Foundations',
                'description' => 'A short demonstration of English proficiency assessment.',
                'instructions' => 'Answer each question to the best of your ability.',
                'language_code' => 'en',
                'status' => AssessmentVersionStatus::Published,
                'published_at' => '2026-01-01 00:00:00',
                'created_by' => $admin->id,
            ],
        );

        $choiceQuestion = Question::query()->firstOrCreate(
            ['assessment_version_id' => $version->id, 'position' => 1],
            [
                'type' => QuestionType::MultipleChoice,
                'prompt' => 'Choose the correct past-tense form: "Yesterday, I ___ to school."',
                'grading_guide' => 'The answer is "went".',
                'points' => 2.00,
                'is_required' => true,
            ],
        );
        if ($choiceQuestion->wasRecentlyCreated) {
            $choiceQuestion->forceFill([
                'grading_guide' => 'The answer is "went".',
            ])->save();
        }
        $correctOption = QuestionOption::query()->firstOrCreate(
            ['assessment_version_id' => $version->id, 'question_id' => $choiceQuestion->id, 'position' => 1],
            ['option_text' => 'went', 'is_correct' => true],
        );
        if ($correctOption->wasRecentlyCreated) {
            $correctOption->forceFill(['is_correct' => true])->save();
        }
        QuestionOption::query()->firstOrCreate(
            ['assessment_version_id' => $version->id, 'question_id' => $choiceQuestion->id, 'position' => 2],
            ['option_text' => 'go', 'is_correct' => false],
        );

        $textQuestion = Question::query()->firstOrCreate(
            ['assessment_version_id' => $version->id, 'position' => 2],
            [
                'type' => QuestionType::FreeText,
                'prompt' => 'Write one sentence describing a memorable journey.',
                'grading_guide' => 'Evaluate clarity, grammar, and vocabulary using the configured rubric.',
                'points' => 3.00,
                'is_required' => true,
            ],
        );
        if ($textQuestion->wasRecentlyCreated) {
            $textQuestion->forceFill([
                'grading_guide' => 'Evaluate clarity, grammar, and vocabulary using the configured rubric.',
            ])->save();
        }

        $completedSubmission = Submission::query()->firstOrCreate(
            [
                'student_id' => $student->id,
                'assessment_id' => $assessment->id,
                'attempt_number' => 1,
            ],
            [
                'assessment_version_id' => $version->id,
                'status' => SubmissionStatus::Graded,
                'started_at' => '2026-01-01 09:00:00',
                'submitted_at' => '2026-01-01 09:15:00',
            ],
        );
        Answer::query()->firstOrCreate(
            ['submission_id' => $completedSubmission->id, 'question_id' => $choiceQuestion->id],
            [
                'assessment_version_id' => $version->id,
                'question_type' => QuestionType::MultipleChoice,
                'selected_option_id' => $correctOption->id,
                'response_text' => null,
            ],
        );
        Answer::query()->firstOrCreate(
            ['submission_id' => $completedSubmission->id, 'question_id' => $textQuestion->id],
            [
                'assessment_version_id' => $version->id,
                'question_type' => QuestionType::FreeText,
                'selected_option_id' => null,
                'response_text' => 'I travelled to the coast with my family last summer.',
            ],
        );
        Result::query()->firstOrCreate(
            ['submission_id' => $completedSubmission->id, 'revision' => 1],
            [
                'score' => 4.00,
                'max_score' => 5.00,
                'proficiency_level' => ProficiencyLevel::B1,
                'grading_method' => GradingMethod::Manual,
                'grading_version' => 'demo-rubric-v1',
                'graded_by' => $evaluator->id,
                'graded_at' => '2026-01-01 09:20:00',
            ],
        );

        Submission::query()->firstOrCreate(
            [
                'student_id' => $student->id,
                'assessment_id' => $assessment->id,
                'attempt_number' => 2,
            ],
            [
                'assessment_version_id' => $version->id,
                'status' => SubmissionStatus::InProgress,
                'active_student_id' => $student->id,
                'active_assessment_id' => $assessment->id,
                'started_at' => '2026-01-02 09:00:00',
                'submitted_at' => null,
            ],
        );
    }

    private function upsertUser(string $email, string $name, UserRole $role, string $password): User
    {
        $user = User::query()->firstOrNew(['email' => $email]);
        $attributes = [
            'name' => $name,
            'role' => $role,
        ];
        if (! $user->exists || ! Hash::check($password, (string) $user->getAuthPassword())) {
            $attributes['password'] = Hash::make(
                $password,
            );
        }
        $user->forceFill($attributes)->save();

        return $user;
    }
}
