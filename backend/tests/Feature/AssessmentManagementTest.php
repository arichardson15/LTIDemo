<?php

namespace Tests\Feature;

use App\Enums\AssessmentStatus;
use App\Enums\AssessmentVersionStatus;
use App\Enums\QuestionType;
use App\Models\Assessment;
use App\Models\AssessmentVersion;
use App\Models\Question;
use App\Models\QuestionOption;
use App\Models\Submission;
use App\Models\User;
use App\Services\AssessmentManagementService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

class AssessmentManagementTest extends TestCase
{
    use RefreshDatabase;

    public function test_administrator_can_create_publish_revise_and_discard_a_draft(): void
    {
        $administrator = User::factory()->administrator()->create();
        $this->authenticateAs($administrator);

        $created = $this->postJson('/api/admin/assessments', $this->assessmentPayload())
            ->assertCreated()
            ->assertJsonPath('data.status', AssessmentStatus::Draft->value)
            ->assertJsonPath('data.active_draft_version.version_number', 1)
            ->assertJsonPath('data.active_draft_version.lock_version', 1)
            ->assertJsonPath('data.active_draft_version.questions.0.grading_guide', 'Accept the expected response.')
            ->assertJsonPath('data.active_draft_version.questions.0.options.0.is_correct', true);

        $assessmentId = $created->json('data.id');
        $firstVersionId = $created->json('data.active_draft_version.id');

        $this->postJson(
            "/api/admin/assessments/{$assessmentId}/versions/{$firstVersionId}/publish",
            ['lock_version' => 1],
        )->assertOk()
            ->assertJsonPath('data.status', AssessmentVersionStatus::Published->value)
            ->assertJsonPath('data.lock_version', 2);

        $this->postJson("/api/admin/assessments/{$assessmentId}/versions", [])
            ->assertCreated()
            ->assertJsonPath('data.version_number', 2)
            ->assertJsonPath('data.status', AssessmentVersionStatus::Draft->value)
            ->assertJsonPath('data.lock_version', 1);

        $draft = AssessmentVersion::query()
            ->where('assessment_id', $assessmentId)
            ->where('version_number', 2)
            ->firstOrFail();
        $originalQuestion = Question::query()
            ->where('assessment_version_id', $firstVersionId)
            ->firstOrFail();
        $copiedQuestion = $draft->questions()->firstOrFail();
        $this->assertNotSame($originalQuestion->id, $copiedQuestion->id);
        $this->assertSame($originalQuestion->grading_guide, $copiedQuestion->grading_guide);

        $originalOption = $originalQuestion->options()->firstOrFail();
        $copiedOption = $copiedQuestion->options()->firstOrFail();
        $this->assertNotSame($originalOption->id, $copiedOption->id);
        $this->assertSame($originalOption->is_correct, $copiedOption->is_correct);

        $updatedPayload = $this->assessmentPayload();
        $updatedPayload['title'] = 'Revised assessment';
        $updatedPayload['questions'][0]['prompt'] = 'What does hola mean?';
        $this->putJson(
            "/api/admin/assessments/{$assessmentId}/versions/{$draft->id}",
            ['lock_version' => 1] + $updatedPayload,
        )->assertOk()
            ->assertJsonPath('data.title', 'Revised assessment')
            ->assertJsonPath('data.lock_version', 2);

        $this->assertSame('What does hola mean?', $draft->questions()->firstOrFail()->prompt);
        $this->assertSame('What does hola mean?', $originalQuestion->fresh()->prompt);

        $this->postJson(
            "/api/admin/assessments/{$assessmentId}/versions/{$draft->id}/discard",
            ['lock_version' => 2],
        )->assertOk()
            ->assertJsonPath('data.status', 'discarded')
            ->assertJsonPath('data.lock_version', 3);

        $this->assertSame(AssessmentStatus::Published, Assessment::findOrFail($assessmentId)->status);
        $this->assertDatabaseHas('assessment_versions', [
            'id' => $draft->id,
            'version_number' => 2,
            'status' => AssessmentVersionStatus::Draft->value,
        ]);
        $this->assertNotNull($draft->fresh()->discarded_at);

        $this->postJson("/api/admin/assessments/{$assessmentId}/versions", [])
            ->assertCreated()
            ->assertJsonPath('data.version_number', 3);
    }

    public function test_students_evaluators_and_guests_cannot_manage_assessments(): void
    {
        $this->fromFrontend()
            ->getJson('/api/admin/assessments')
            ->assertUnauthorized();

        foreach ([
            User::factory()->student()->create(),
            User::factory()->evaluator()->create(),
        ] as $user) {
            $this->authenticateAs($user);
            $this->postJson('/api/admin/assessments', $this->assessmentPayload())
                ->assertForbidden();
            $this->getJson('/api/admin/assessments')->assertForbidden();
        }
    }

    public function test_clients_cannot_assign_protected_assessment_or_version_fields(): void
    {
        $administrator = User::factory()->administrator()->create();
        $this->authenticateAs($administrator);

        $this->postJson('/api/admin/assessments', $this->assessmentPayload() + [
            'created_by' => User::factory()->student()->create()->id,
            'status' => AssessmentStatus::Published->value,
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['created_by', 'status']);

        $created = $this->postJson('/api/admin/assessments', $this->assessmentPayload())
            ->assertCreated();
        $assessmentId = $created->json('data.id');
        $versionId = $created->json('data.active_draft_version.id');

        $payload = $this->assessmentPayload();
        $this->putJson("/api/admin/assessments/{$assessmentId}/versions/{$versionId}", [
            'lock_version' => 1,
            ...$payload,
            'version_number' => 99,
            'status' => AssessmentVersionStatus::Published->value,
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['version_number', 'status']);

        $this->assertSame(
            AssessmentVersionStatus::Draft,
            AssessmentVersion::findOrFail($versionId)->status,
        );
    }

    public function test_draft_validation_allows_incomplete_content_but_publication_does_not(): void
    {
        $administrator = User::factory()->administrator()->create();
        $this->authenticateAs($administrator);
        $payload = $this->assessmentPayload();
        $payload['questions'][0]['options'] = [];

        $created = $this->postJson('/api/admin/assessments', $payload)
            ->assertCreated()
            ->assertJsonPath('data.active_draft_version.questions.0.options', []);

        $assessmentId = $created->json('data.id');
        $versionId = $created->json('data.active_draft_version.id');
        $this->postJson(
            "/api/admin/assessments/{$assessmentId}/versions/{$versionId}/publish",
            ['lock_version' => 1],
        )->assertUnprocessable()
            ->assertJsonValidationErrors(['questions.0.options']);

        $this->assertDatabaseHas('assessment_versions', [
            'id' => $versionId,
            'status' => AssessmentVersionStatus::Draft->value,
            'lock_version' => 1,
            'published_at' => null,
        ]);
    }

    public function test_publication_requires_questions_and_a_positive_available_score(): void
    {
        $administrator = User::factory()->administrator()->create();
        $this->authenticateAs($administrator);

        $created = $this->postJson('/api/admin/assessments', [
            'title' => 'Empty draft',
            'language_code' => 'en',
        ])->assertCreated();
        $assessmentId = $created->json('data.id');
        $versionId = $created->json('data.active_draft_version.id');

        $this->postJson(
            "/api/admin/assessments/{$assessmentId}/versions/{$versionId}/publish",
            ['lock_version' => 1],
        )->assertUnprocessable()
            ->assertJsonValidationErrors(['questions']);
        $this->assertSame(AssessmentVersionStatus::Draft, AssessmentVersion::findOrFail($versionId)->status);
    }

    public function test_language_codes_and_question_shapes_are_validated_for_drafts(): void
    {
        $administrator = User::factory()->administrator()->create();
        $this->authenticateAs($administrator);

        $this->postJson('/api/admin/assessments', $this->assessmentPayload([
            'language_code' => 'en_US',
        ]))->assertUnprocessable()
            ->assertJsonValidationErrors(['language_code']);

        $payload = $this->assessmentPayload();
        $payload['questions'][0]['type'] = QuestionType::FreeText->value;
        $payload['questions'][0]['options'] = [
            ['option_text' => 'Not allowed', 'position' => 1, 'is_correct' => false],
        ];
        $this->postJson('/api/admin/assessments', $payload)
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['questions.0.options']);

        $this->postJson('/api/admin/assessments', $this->assessmentPayload([
            'language_code' => 'zh-Hans-CN',
        ]))->assertCreated();
    }

    public function test_stale_draft_updates_and_publication_return_conflict_without_overwriting_content(): void
    {
        $administratorOne = User::factory()->administrator()->create();
        $administratorTwo = User::factory()->administrator()->create();
        $this->authenticateAs($administratorOne);
        $created = $this->postJson('/api/admin/assessments', $this->assessmentPayload())
            ->assertCreated();
        $assessmentId = $created->json('data.id');
        $versionId = $created->json('data.active_draft_version.id');
        $loadedLockVersion = $created->json('data.active_draft_version.lock_version');

        $updatedPayload = $this->assessmentPayload();
        $updatedPayload['title'] = 'Saved by administrator one';
        $this->putJson(
            "/api/admin/assessments/{$assessmentId}/versions/{$versionId}",
            ['lock_version' => $loadedLockVersion] + $updatedPayload,
        )->assertOk()
            ->assertJsonPath('data.lock_version', 2);

        $this->authenticateAs($administratorTwo);
        $stalePayload = $this->assessmentPayload();
        $stalePayload['title'] = 'Stale administrator two edit';
        $this->putJson(
            "/api/admin/assessments/{$assessmentId}/versions/{$versionId}",
            ['lock_version' => $loadedLockVersion] + $stalePayload,
        )->assertStatus(409)
            ->assertJsonPath('code', 'stale_version')
            ->assertJsonPath('current_lock_version', 2);

        $this->postJson(
            "/api/admin/assessments/{$assessmentId}/versions/{$versionId}/publish",
            ['lock_version' => $loadedLockVersion],
        )->assertStatus(409)
            ->assertJsonPath('code', 'stale_version');

        $version = AssessmentVersion::findOrFail($versionId);
        $this->assertSame('Saved by administrator one', $version->title);
        $this->assertSame(AssessmentVersionStatus::Draft, $version->status);
        $this->assertSame(2, $version->lock_version);
    }

    public function test_published_versions_and_their_questions_cannot_be_changed_or_discarded(): void
    {
        [$administrator, $assessment, $version, $question] = $this->publishedAssessment();
        $this->authenticateAs($administrator);

        $payload = $this->assessmentPayload();
        $payload['questions'][0]['prompt'] = 'Attempted mutation';
        $this->putJson(
            "/api/admin/assessments/{$assessment->id}/versions/{$version->id}",
            ['lock_version' => $version->lock_version] + $payload,
        )->assertStatus(409);

        $this->postJson(
            "/api/admin/assessments/{$assessment->id}/versions/{$version->id}/discard",
            ['lock_version' => $version->lock_version],
        )->assertStatus(409);

        $this->assertSame('What does hola mean?', $question->fresh()->prompt);
        $this->assertSame(AssessmentVersionStatus::Published, $version->fresh()->status);
    }

    public function test_discarding_an_initial_draft_archives_the_unpublished_assessment(): void
    {
        $administrator = User::factory()->administrator()->create();
        $this->authenticateAs($administrator);
        $created = $this->postJson('/api/admin/assessments', $this->assessmentPayload())
            ->assertCreated();
        $assessmentId = $created->json('data.id');
        $versionId = $created->json('data.active_draft_version.id');

        $this->postJson(
            "/api/admin/assessments/{$assessmentId}/versions/{$versionId}/discard",
            ['lock_version' => 1],
        )->assertOk()
            ->assertJsonPath('data.status', 'discarded');

        $this->assertSame(AssessmentStatus::Archived, Assessment::findOrFail($assessmentId)->status);
        $this->postJson("/api/admin/assessments/{$assessmentId}/versions", [])
            ->assertStatus(409);
        $this->postJson(
            "/api/admin/assessments/{$assessmentId}/versions/{$versionId}/publish",
            ['lock_version' => 2],
        )->assertStatus(409);
    }

    public function test_discarding_a_revision_preserves_published_content_and_submissions(): void
    {
        [$administrator, $assessment, $publishedVersion, $publishedQuestion] = $this->publishedAssessment();
        $student = User::factory()->student()->create();
        Submission::factory()->create([
            'assessment_id' => $assessment->id,
            'assessment_version_id' => $publishedVersion->id,
            'student_id' => $student->id,
            'attempt_number' => 1,
        ]);
        $this->authenticateAs($administrator);

        $draftResponse = $this->postJson("/api/admin/assessments/{$assessment->id}/versions", [])
            ->assertCreated();
        $draftId = $draftResponse->json('data.id');

        $this->postJson(
            "/api/admin/assessments/{$assessment->id}/versions/{$draftId}/discard",
            ['lock_version' => 1],
        )->assertOk();

        $this->assertDatabaseHas('submissions', [
            'assessment_version_id' => $publishedVersion->id,
            'student_id' => $student->id,
        ]);
        $this->assertSame('What does hola mean?', $publishedQuestion->fresh()->prompt);
        $this->assertSame(AssessmentStatus::Published, $assessment->fresh()->status);

        $nextDraft = $this->postJson("/api/admin/assessments/{$assessment->id}/versions", [])
            ->assertCreated();
        $this->assertSame(3, $nextDraft->json('data.version_number'));
    }

    public function test_discard_is_rejected_if_a_version_is_referenced_by_submissions(): void
    {
        $administrator = User::factory()->administrator()->create();
        $assessment = Assessment::factory()->create([
            'status' => AssessmentStatus::Published,
        ]);
        $published = AssessmentVersion::factory()->create([
            'assessment_id' => $assessment->id,
            'status' => AssessmentVersionStatus::Published,
            'version_number' => 1,
        ]);
        $draft = AssessmentVersion::factory()->versionNumber(2)->create([
            'assessment_id' => $assessment->id,
        ]);
        $student = User::factory()->student()->create();
        Submission::factory()->create([
            'assessment_id' => $assessment->id,
            'assessment_version_id' => $draft->id,
            'student_id' => $student->id,
        ]);
        $this->authenticateAs($administrator);

        $this->postJson(
            "/api/admin/assessments/{$assessment->id}/versions/{$draft->id}/discard",
            ['lock_version' => $draft->lock_version],
        )->assertStatus(409)
            ->assertJsonPath('code', 'version_has_submissions');

        $this->assertNull($draft->fresh()->discarded_at);
        $this->assertSame(AssessmentVersionStatus::Published, $published->fresh()->status);
    }

    public function test_archiving_is_terminal_and_discards_an_active_draft_without_changing_published_versions(): void
    {
        [$administrator, $assessment, $publishedVersion] = $this->publishedAssessment();
        $this->authenticateAs($administrator);
        $draft = $this->postJson("/api/admin/assessments/{$assessment->id}/versions", [])
            ->assertCreated();
        $draftId = $draft->json('data.id');

        $this->postJson("/api/admin/assessments/{$assessment->id}/archive", [])
            ->assertOk()
            ->assertJsonPath('data.status', AssessmentStatus::Archived->value);

        $this->assertSame(AssessmentVersionStatus::Published, $publishedVersion->fresh()->status);
        $this->assertNotNull(AssessmentVersion::findOrFail($draftId)->discarded_at);
        $this->postJson("/api/admin/assessments/{$assessment->id}/versions", [])
            ->assertStatus(409);
        $this->postJson(
            "/api/admin/assessments/{$assessment->id}/versions/{$publishedVersion->id}/publish",
            ['lock_version' => $publishedVersion->lock_version],
        )->assertStatus(409);
    }

    public function test_failed_draft_copy_rolls_back_all_copied_content(): void
    {
        [$administrator, $assessment] = $this->publishedAssessment();
        $this->authenticateAs($administrator);
        $beforeVersions = AssessmentVersion::query()->where('assessment_id', $assessment->id)->count();
        $beforeQuestions = Question::query()->count();
        $beforeOptions = QuestionOption::query()->count();

        Event::listen('eloquent.creating: '.Question::class, function (): never {
            throw new \RuntimeException('Forced copy failure.');
        });

        try {
            try {
                app(AssessmentManagementService::class)->createDraftVersion(
                    $assessment,
                    $administrator,
                );
                $this->fail('The forced failure did not interrupt the copy.');
            } catch (\RuntimeException $exception) {
                $this->assertSame('Forced copy failure.', $exception->getMessage());
            }
        } finally {
            Event::forget('eloquent.creating: '.Question::class);
        }

        $this->assertSame(
            $beforeVersions,
            AssessmentVersion::query()->where('assessment_id', $assessment->id)->count(),
        );
        $this->assertSame($beforeQuestions, Question::query()->count());
        $this->assertSame($beforeOptions, QuestionOption::query()->count());
    }

    public function test_nested_version_identifiers_cannot_cross_assessment_boundaries(): void
    {
        $administrator = User::factory()->administrator()->create();
        $first = Assessment::factory()->create();
        $firstVersion = AssessmentVersion::factory()->create(['assessment_id' => $first->id]);
        $second = Assessment::factory()->create();
        $secondVersion = AssessmentVersion::factory()->create(['assessment_id' => $second->id]);
        $this->authenticateAs($administrator);

        $this->getJson("/api/admin/assessments/{$first->id}/versions/{$secondVersion->id}")
            ->assertNotFound();
        $this->putJson(
            "/api/admin/assessments/{$first->id}/versions/{$secondVersion->id}",
            ['lock_version' => $secondVersion->lock_version] + $this->assessmentPayload(),
        )->assertNotFound();

        $this->assertSame(AssessmentVersionStatus::Draft, $firstVersion->fresh()->status);
        $this->assertSame(AssessmentVersionStatus::Draft, $secondVersion->fresh()->status);
    }

    public function test_assessment_list_supports_search_status_filtering_and_pagination(): void
    {
        $administrator = User::factory()->administrator()->create();
        $assessment = Assessment::factory()->create(['status' => AssessmentStatus::Draft]);
        AssessmentVersion::factory()->create([
            'assessment_id' => $assessment->id,
            'title' => 'Searchable writing assessment',
        ]);
        Assessment::factory()->create(['status' => AssessmentStatus::Archived]);
        $this->authenticateAs($administrator);

        $response = $this->getJson('/api/admin/assessments?search=writing&status=draft&per_page=1')
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('meta.per_page', 1)
            ->assertJsonPath('data.0.id', $assessment->id);
        $this->assertSame(1, count($response->json('data')));
    }

    private function assessmentPayload(array $overrides = []): array
    {
        return array_replace_recursive([
            'title' => 'Spanish vocabulary',
            'description' => 'A short demonstration assessment.',
            'instructions' => 'Choose the best answer.',
            'language_code' => 'es',
            'questions' => [
                [
                    'type' => QuestionType::MultipleChoice->value,
                    'prompt' => 'What does hola mean?',
                    'grading_guide' => 'Accept the expected response.',
                    'points' => 2.5,
                    'position' => 1,
                    'is_required' => true,
                    'options' => [
                        ['option_text' => 'Hello', 'position' => 1, 'is_correct' => true],
                        ['option_text' => 'Goodbye', 'position' => 2, 'is_correct' => false],
                    ],
                ],
            ],
        ], $overrides);
    }

    /**
     * @return array{User, Assessment, AssessmentVersion, Question, QuestionOption}
     */
    private function publishedAssessment(): array
    {
        $administrator = User::factory()->administrator()->create();
        $assessment = Assessment::factory()->create([
            'created_by' => $administrator->id,
            'status' => AssessmentStatus::Published,
        ]);
        $version = AssessmentVersion::factory()->create([
            'assessment_id' => $assessment->id,
            'created_by' => $administrator->id,
            'status' => AssessmentVersionStatus::Published,
            'published_at' => now(),
            'version_number' => 1,
        ]);
        $question = Question::factory()->create([
            'assessment_version_id' => $version->id,
            'type' => QuestionType::MultipleChoice,
            'prompt' => 'What does hola mean?',
            'grading_guide' => 'Accept the expected response.',
            'position' => 1,
        ]);
        $option = QuestionOption::factory()->correct()->create([
            'assessment_version_id' => $version->id,
            'question_id' => $question->id,
            'position' => 1,
            'option_text' => 'Hello',
        ]);
        QuestionOption::factory()->create([
            'assessment_version_id' => $version->id,
            'question_id' => $question->id,
            'position' => 2,
            'option_text' => 'Goodbye',
        ]);

        return [$administrator, $assessment, $version, $question, $option];
    }

    private function authenticateAs(User $user): void
    {
        $this->actingAs($user, 'web')
            ->withHeader('Origin', 'http://localhost:4200');
    }

    private function fromFrontend(): static
    {
        return $this->withHeader('Origin', 'http://localhost:4200');
    }
}
