<?php

namespace Tests\Feature;

use App\Enums\AssessmentStatus;
use App\Enums\AssessmentVersionStatus;
use App\Enums\QuestionType;
use App\Enums\SubmissionStatus;
use App\Models\Answer;
use App\Models\Assessment;
use App\Models\AssessmentVersion;
use App\Models\Question;
use App\Models\QuestionOption;
use App\Models\Submission;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class StudentAssessmentWorkflowTest extends TestCase
{
    use RefreshDatabase;

    public function test_student_discovery_and_details_never_expose_grading_data(): void
    {
        [$assessment, , $questions, $options] = $this->publishedAssessment();
        $this->actingAs(User::factory()->student()->create(), 'web')
            ->withHeader('Origin', 'http://localhost:4200');

        $this->getJson('/api/student/assessments?language_code=es')
            ->assertOk()
            ->assertJsonPath('data.0.id', $assessment->id)
            ->assertJsonPath('data.0.title', 'Spanish vocabulary')
            ->assertJsonMissingPath('data.0.is_correct')
            ->assertJsonMissingPath('data.0.grading_guide');

        $this->getJson("/api/student/assessments/{$assessment->id}")
            ->assertOk()
            ->assertJsonPath('data.instructions', 'Answer each question.')
            ->assertJsonMissingPath('data.questions');

        $started = $this->postJson(
            "/api/student/assessments/{$assessment->id}/submissions",
            $this->startPayload(),
        )->assertCreated()
            ->assertJsonPath('data.version.questions.0.prompt', 'What does hola mean?')
            ->assertJsonMissingPath('data.version.questions.0.grading_guide')
            ->assertJsonMissingPath('data.version.questions.0.options.0.is_correct');

        $this->assertNotEmpty($questions);
        $this->assertNotEmpty($options);
    }

    public function test_only_students_can_start_a_published_assessment(): void
    {
        [$assessment] = $this->publishedAssessment();
        $this->getJson('/api/student/assessments')->assertUnauthorized();

        $this->app['auth']->forgetGuards();
        $this->actingAs(User::factory()->evaluator()->create(), 'web')
            ->postJson("/api/student/assessments/{$assessment->id}/submissions", $this->startPayload())
            ->assertForbidden();

        $this->app['auth']->forgetGuards();
        $this->actingAs(User::factory()->student()->create(), 'web')
            ->postJson("/api/student/assessments/{$assessment->id}/submissions", $this->startPayload())
            ->assertCreated()
            ->assertJsonPath('data.status', SubmissionStatus::InProgress->value);
    }

    public function test_start_is_idempotent_for_an_active_attempt_and_pins_the_version(): void
    {
        [$assessment, $version, $questions] = $this->publishedAssessment();
        $student = User::factory()->student()->create();
        $this->actingAs($student, 'web');
        $requestUuid = (string) Str::uuid();

        $first = $this->postJson(
            "/api/student/assessments/{$assessment->id}/submissions",
            $this->startPayload($requestUuid),
        )
            ->assertCreated()
            ->assertJsonPath('data.version.id', $version->id)
            ->assertJsonPath('resumed', false);
        $submissionId = $first->json('data.id');

        $newVersion = AssessmentVersion::factory()->create([
            'assessment_id' => $assessment->id,
            'version_number' => 2,
            'status' => AssessmentVersionStatus::Published,
            'published_at' => now(),
        ]);
        Question::factory()->create([
            'assessment_version_id' => $newVersion->id,
            'type' => QuestionType::FreeText,
            'position' => 1,
        ]);

        $this->postJson(
            "/api/student/assessments/{$assessment->id}/submissions",
            $this->startPayload(),
        )
            ->assertOk()
            ->assertJsonPath('data.id', $submissionId)
            ->assertJsonPath('data.version.id', $version->id)
            ->assertJsonPath('resumed', true);

        $this->postJson(
            "/api/student/assessments/{$assessment->id}/submissions",
            $this->startPayload($requestUuid),
        )->assertOk()
            ->assertJsonPath('data.id', $submissionId)
            ->assertJsonPath('replayed', true);

        $this->assertDatabaseCount('submissions', 1);
        $this->assertSame($version->id, Submission::findOrFail($submissionId)->assessment_version_id);
        $this->assertCount(2, $questions);
    }

    public function test_draft_and_archived_assessments_reject_new_attempts(): void
    {
        $administrator = User::factory()->administrator()->create();
        $student = User::factory()->student()->create();
        $draft = Assessment::factory()->create(['created_by' => $administrator->id]);
        $archived = Assessment::factory()->create([
            'created_by' => $administrator->id,
            'status' => AssessmentStatus::Archived,
        ]);
        $this->actingAs($student, 'web');

        $this->postJson("/api/student/assessments/{$draft->id}/submissions", $this->startPayload())
            ->assertConflict()
            ->assertJsonPath('code', 'assessment_unavailable');
        $this->postJson("/api/student/assessments/{$archived->id}/submissions", $this->startPayload())
            ->assertConflict()
            ->assertJsonPath('code', 'assessment_unavailable');

        $this->assertDatabaseCount('submissions', 0);
    }

    public function test_existing_attempt_can_resume_and_finish_after_archiving(): void
    {
        [$assessment, , $questions, $options] = $this->publishedAssessment();
        $student = User::factory()->student()->create();
        $this->actingAs($student, 'web');
        $requestUuid = (string) Str::uuid();

        $started = $this->postJson(
            "/api/student/assessments/{$assessment->id}/submissions",
            $this->startPayload($requestUuid),
        )
            ->assertCreated();
        $submissionId = $started->json('data.id');
        $assessment->status = AssessmentStatus::Archived;
        $assessment->save();

        $this->postJson(
            "/api/student/assessments/{$assessment->id}/submissions",
            $this->startPayload(),
        )
            ->assertOk()
            ->assertJsonPath('data.id', $submissionId)
            ->assertJsonPath('resumed', true);

        $this->saveMultipleChoiceAnswer(
            $submissionId,
            $questions[0]->id,
            $options[0]->id,
            0,
            (string) Str::uuid(),
        )->assertOk();
        $this->postJson("/api/student/submissions/{$submissionId}/submit", [])
            ->assertOk()
            ->assertJsonPath('data.status', SubmissionStatus::Submitted->value);

        $this->postJson(
            "/api/student/assessments/{$assessment->id}/submissions",
            $this->startPayload($requestUuid),
        )->assertOk()
            ->assertJsonPath('data.status', SubmissionStatus::Submitted->value)
            ->assertJsonPath('replayed', true);
        $this->postJson(
            "/api/student/assessments/{$assessment->id}/submissions",
            $this->startPayload(),
        )->assertConflict();
    }

    public function test_submission_resources_are_owned_and_not_accessible_by_other_students(): void
    {
        [$assessment, , $questions] = $this->publishedAssessment();
        $owner = User::factory()->student()->create();
        $otherStudent = User::factory()->student()->create();

        $this->actingAs($owner, 'web');
        $submission = $this->postJson(
            "/api/student/assessments/{$assessment->id}/submissions",
            $this->startPayload(),
        )
            ->assertCreated();
        $submissionId = $submission->json('data.id');

        $this->app['auth']->forgetGuards();
        $this->actingAs($otherStudent, 'web');
        $this->getJson("/api/student/submissions/{$submissionId}")->assertNotFound();
        $this->putJson(
            "/api/student/submissions/{$submissionId}/answers/{$questions[0]->id}",
            $this->multipleChoicePayload(0, $this->optionId($questions[0]), (string) Str::uuid()),
        )->assertNotFound();
        $this->postJson("/api/student/submissions/{$submissionId}/submit", [])->assertNotFound();
    }

    public function test_answer_saves_are_idempotent_and_reject_mutation_uuid_reuse(): void
    {
        [$assessment, , $questions, $options] = $this->publishedAssessment();
        $student = User::factory()->student()->create();
        $this->actingAs($student, 'web');
        $submissionId = $this->startSubmission($assessment);
        $mutationUuid = (string) Str::uuid();
        $payload = $this->multipleChoicePayload(0, $options[0]->id, $mutationUuid);
        $endpoint = "/api/student/submissions/{$submissionId}/answers/{$questions[0]->id}";

        $this->putJson($endpoint, $payload)
            ->assertOk()
            ->assertJsonPath('data.revision', 1)
            ->assertJsonPath('data.replayed', false);
        $this->putJson($endpoint, $payload)
            ->assertOk()
            ->assertJsonPath('data.revision', 1)
            ->assertJsonPath('data.replayed', true);

        $this->putJson($endpoint, $this->multipleChoicePayload(1, $options[1]->id, $mutationUuid))
            ->assertConflict()
            ->assertJsonPath('code', 'mutation_uuid_reused');

        $this->assertDatabaseCount('answers', 1);
        $this->assertSame($options[0]->id, Answer::query()->value('selected_option_id'));
    }

    public function test_cleared_answers_keep_revision_history_and_stale_mutations_cannot_restore_them(): void
    {
        [$assessment, , $questions, $options] = $this->publishedAssessment();
        $this->actingAs(User::factory()->student()->create(), 'web');
        $submissionId = $this->startSubmission($assessment);
        $endpoint = "/api/student/submissions/{$submissionId}/answers/{$questions[0]->id}";
        $originalMutation = (string) Str::uuid();
        $this->putJson(
            $endpoint,
            $this->multipleChoicePayload(0, $options[0]->id, $originalMutation),
        )->assertOk();
        $this->putJson(
            $endpoint,
            $this->multipleChoicePayload(1, null, (string) Str::uuid()),
        )->assertOk()->assertJsonPath('data.revision', 2);

        $this->putJson(
            $endpoint,
            $this->multipleChoicePayload(0, $options[0]->id, $originalMutation),
        )->assertConflict()
            ->assertJsonPath('code', 'mutation_superseded')
            ->assertJsonPath('current.revision', 2)
            ->assertJsonPath('current.selected_option_id', null);

        $this->assertDatabaseCount('answers', 0);
        $this->assertDatabaseHas('submission_answer_states', [
            'submission_id' => $submissionId,
            'question_id' => $questions[0]->id,
            'revision' => 2,
        ]);
    }

    public function test_retrying_an_older_mutation_after_a_newer_save_does_not_overwrite_it(): void
    {
        [$assessment, , $questions, $options] = $this->publishedAssessment();
        $this->actingAs(User::factory()->student()->create(), 'web');
        $submissionId = $this->startSubmission($assessment);
        $endpoint = "/api/student/submissions/{$submissionId}/answers/{$questions[0]->id}";
        $oldMutation = (string) Str::uuid();
        $this->putJson(
            $endpoint,
            $this->multipleChoicePayload(0, $options[0]->id, $oldMutation),
        )->assertOk();
        $this->putJson(
            $endpoint,
            $this->multipleChoicePayload(1, $options[1]->id, (string) Str::uuid()),
        )->assertOk()->assertJsonPath('data.revision', 2);

        $this->putJson(
            $endpoint,
            $this->multipleChoicePayload(0, $options[0]->id, $oldMutation),
        )->assertConflict()->assertJsonPath('code', 'mutation_superseded');

        $this->assertSame($options[1]->id, (int) Answer::query()->value('selected_option_id'));
        $this->assertDatabaseCount('submission_answer_mutations', 2);
    }

    public function test_cross_version_questions_and_other_question_options_are_rejected(): void
    {
        [$assessment, $version, $questions, $options] = $this->publishedAssessment();
        $otherAssessment = Assessment::factory()->create([
            'created_by' => $assessment->created_by,
            'status' => AssessmentStatus::Published,
        ]);
        $otherVersion = AssessmentVersion::factory()->create([
            'assessment_id' => $otherAssessment->id,
            'version_number' => 1,
            'status' => AssessmentVersionStatus::Published,
        ]);
        $otherQuestion = Question::factory()->create([
            'assessment_version_id' => $otherVersion->id,
            'position' => 1,
        ]);
        $otherOption = QuestionOption::factory()->create([
            'assessment_version_id' => $version->id,
            'question_id' => $questions[1]->id,
        ]);
        $this->actingAs(User::factory()->student()->create(), 'web');
        $submissionId = $this->startSubmission($assessment);

        $this->putJson(
            "/api/student/submissions/{$submissionId}/answers/{$otherQuestion->id}",
            $this->multipleChoicePayload(0, $options[0]->id, (string) Str::uuid()),
        )->assertNotFound();
        $this->putJson(
            "/api/student/submissions/{$submissionId}/answers/{$questions[0]->id}",
            $this->multipleChoicePayload(0, $otherOption->id, (string) Str::uuid()),
        )->assertUnprocessable()
            ->assertJsonValidationErrors(['selected_option_id']);
    }

    public function test_whitespace_only_required_text_does_not_allow_submission(): void
    {
        [$assessment, , $questions] = $this->publishedAssessment(includeRequiredFreeText: true);
        $this->actingAs(User::factory()->student()->create(), 'web');
        $submissionId = $this->startSubmission($assessment);
        $textQuestion = $questions[1];
        $this->putJson(
            "/api/student/submissions/{$submissionId}/answers/{$textQuestion->id}",
            [
                'revision' => 0,
                'mutation_uuid' => (string) Str::uuid(),
                'selected_option_id' => null,
                'response_text' => " \t\n ",
            ],
        )->assertOk();

        $this->postJson("/api/student/submissions/{$submissionId}/submit", [])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(["questions.{$textQuestion->id}"]);
        $this->assertDatabaseHas('submissions', [
            'id' => $submissionId,
            'status' => SubmissionStatus::InProgress->value,
        ]);
    }

    public function test_submission_is_idempotent_and_preserves_its_original_timestamp(): void
    {
        [$assessment, , $questions, $options] = $this->publishedAssessment();
        $this->actingAs(User::factory()->student()->create(), 'web');
        $submissionId = $this->startSubmission($assessment);
        $this->saveMultipleChoiceAnswer(
            $submissionId,
            $questions[0]->id,
            $options[0]->id,
            0,
            (string) Str::uuid(),
        )->assertOk();

        try {
            Carbon::setTestNow('2026-11-28 12:00:00');
            $first = $this->postJson("/api/student/submissions/{$submissionId}/submit", [])
                ->assertOk()
                ->assertJsonPath('data.status', SubmissionStatus::Submitted->value);
            $submittedAt = $first->json('data.submitted_at');
            $this->assertDatabaseHas('submissions', [
                'id' => $submissionId,
                'active_student_id' => null,
                'active_assessment_id' => null,
            ]);

            Carbon::setTestNow('2026-11-28 12:05:00');
            $second = $this->postJson("/api/student/submissions/{$submissionId}/submit", [])
                ->assertOk()
                ->assertJsonPath('data.submitted_at', $submittedAt);
            $this->assertSame($submittedAt, $second->json('data.submitted_at'));
        } finally {
            Carbon::setTestNow();
        }

        $this->putJson(
            "/api/student/submissions/{$submissionId}/answers/{$questions[0]->id}",
            $this->multipleChoicePayload(1, $options[1]->id, (string) Str::uuid()),
        )->assertConflict();
    }

    public function test_cancellation_releases_the_active_key_and_creates_a_new_attempt_number(): void
    {
        [$assessment] = $this->publishedAssessment();
        $this->actingAs(User::factory()->student()->create(), 'web');
        $requestUuid = (string) Str::uuid();
        $first = (int) $this->postJson(
            "/api/student/assessments/{$assessment->id}/submissions",
            $this->startPayload($requestUuid),
        )->assertCreated()->json('data.id');

        $this->postJson("/api/student/submissions/{$first}/cancel", [])
            ->assertOk()
            ->assertJsonPath('data.status', SubmissionStatus::Cancelled->value);
        $this->postJson(
            "/api/student/assessments/{$assessment->id}/submissions",
            $this->startPayload($requestUuid),
        )->assertOk()
            ->assertJsonPath('data.id', $first)
            ->assertJsonPath('data.status', SubmissionStatus::Cancelled->value)
            ->assertJsonPath('replayed', true);
        $this->assertDatabaseHas('submissions', [
            'id' => $first,
            'active_student_id' => null,
            'active_assessment_id' => null,
        ]);

        $second = $this->postJson(
            "/api/student/assessments/{$assessment->id}/submissions",
            $this->startPayload(),
        )
            ->assertCreated()
            ->assertJsonPath('data.attempt_number', 2)
            ->json('data.id');
        $this->postJson("/api/student/submissions/{$first}/cancel", [])
            ->assertOk()
            ->assertJsonPath('data.status', SubmissionStatus::Cancelled->value);

        $this->assertDatabaseHas('submissions', [
            'id' => $second,
            'attempt_number' => 2,
            'active_student_id' => $this->app['auth']->user()->id,
            'active_assessment_id' => $assessment->id,
        ]);
    }

    public function test_students_can_clear_answers_and_reject_mutation_after_cancellation(): void
    {
        [$assessment, , $questions, $options] = $this->publishedAssessment();
        $this->actingAs(User::factory()->student()->create(), 'web');
        $submissionId = $this->startSubmission($assessment);
        $this->saveMultipleChoiceAnswer(
            $submissionId,
            $questions[0]->id,
            $options[0]->id,
            0,
            (string) Str::uuid(),
        )->assertOk();
        $this->postJson("/api/student/submissions/{$submissionId}/cancel", [])
            ->assertOk();

        $this->putJson(
            "/api/student/submissions/{$submissionId}/answers/{$questions[0]->id}",
            $this->multipleChoicePayload(1, null, (string) Str::uuid()),
        )->assertConflict()
            ->assertJsonPath('code', 'submission_not_in_progress');
    }

    public function test_submission_history_is_scoped_and_paginated(): void
    {
        [$assessment] = $this->publishedAssessment();
        $student = User::factory()->student()->create();
        $otherStudent = User::factory()->student()->create();
        $this->actingAs($student, 'web');
        $this->startSubmission($assessment);
        $this->app['auth']->forgetGuards();
        $this->actingAs($otherStudent, 'web');
        $this->startSubmission($assessment);

        $this->app['auth']->forgetGuards();
        $this->actingAs($student, 'web')
            ->getJson('/api/student/submissions?per_page=1')
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.assessment_id', $assessment->id)
            ->assertJsonMissingPath('data.0.results');
    }

    /**
     * @return array{Assessment, AssessmentVersion, array<int, Question>, array<int, QuestionOption>}
     */
    private function publishedAssessment(bool $includeRequiredFreeText = false): array
    {
        $administrator = User::factory()->administrator()->create();
        $assessment = Assessment::factory()->create([
            'created_by' => $administrator->id,
            'status' => AssessmentStatus::Published,
        ]);
        $version = AssessmentVersion::factory()->create([
            'assessment_id' => $assessment->id,
            'version_number' => 1,
            'title' => 'Spanish vocabulary',
            'description' => 'A language practice assessment.',
            'instructions' => 'Answer each question.',
            'language_code' => 'es',
            'status' => AssessmentVersionStatus::Published,
            'published_at' => now(),
        ]);
        $multipleChoice = Question::factory()->create([
            'assessment_version_id' => $version->id,
            'type' => QuestionType::MultipleChoice,
            'prompt' => 'What does hola mean?',
            'grading_guide' => 'Internal grading guidance.',
            'position' => 1,
            'is_required' => true,
        ]);
        $options = [
            QuestionOption::factory()->correct()->create([
                'assessment_version_id' => $version->id,
                'question_id' => $multipleChoice->id,
                'option_text' => 'Hello',
                'position' => 1,
            ]),
            QuestionOption::factory()->create([
                'assessment_version_id' => $version->id,
                'question_id' => $multipleChoice->id,
                'option_text' => 'Goodbye',
                'position' => 2,
            ]),
        ];
        $questions = [$multipleChoice];

        if ($includeRequiredFreeText) {
            $questions[] = Question::factory()->create([
                'assessment_version_id' => $version->id,
                'type' => QuestionType::FreeText,
                'prompt' => 'Write a greeting.',
                'position' => 2,
                'is_required' => true,
            ]);
        } else {
            $questions[] = Question::factory()->create([
                'assessment_version_id' => $version->id,
                'type' => QuestionType::FreeText,
                'prompt' => 'Optional writing practice.',
                'position' => 2,
                'is_required' => false,
            ]);
        }

        return [$assessment, $version, $questions, $options];
    }

    private function startSubmission(Assessment $assessment): int
    {
        return (int) $this->postJson(
            "/api/student/assessments/{$assessment->id}/submissions",
            $this->startPayload(),
        )->assertCreated()->json('data.id');
    }

    /**
     * @return array{request_uuid: string}
     */
    private function startPayload(?string $requestUuid = null): array
    {
        return ['request_uuid' => $requestUuid ?? (string) Str::uuid()];
    }

    private function saveMultipleChoiceAnswer(
        int $submissionId,
        int $questionId,
        ?int $optionId,
        int $revision,
        string $mutationUuid,
    ): TestResponse {
        return $this->putJson(
            "/api/student/submissions/{$submissionId}/answers/{$questionId}",
            $this->multipleChoicePayload($revision, $optionId, $mutationUuid),
        );
    }

    /**
     * @return array{revision: int, mutation_uuid: string, selected_option_id: int|null, response_text: null}
     */
    private function multipleChoicePayload(
        int $revision,
        ?int $optionId,
        string $mutationUuid,
    ): array {
        return [
            'revision' => $revision,
            'mutation_uuid' => $mutationUuid,
            'selected_option_id' => $optionId,
            'response_text' => null,
        ];
    }

    private function optionId(Question $question): int
    {
        return (int) $question->options()->value('id');
    }
}
