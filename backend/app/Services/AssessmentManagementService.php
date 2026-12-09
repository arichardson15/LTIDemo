<?php

namespace App\Services;

use App\Enums\AssessmentStatus;
use App\Enums\AssessmentVersionStatus;
use App\Enums\QuestionType;
use App\Enums\ReportingEventType;
use App\Exceptions\AssessmentConflictException;
use App\Models\Assessment;
use App\Models\AssessmentVersion;
use App\Models\Question;
use App\Models\QuestionOption;
use App\Models\User;
use App\Rules\Bcp47LanguageCode;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class AssessmentManagementService
{
    public function __construct(
        private readonly ReportingEventRecorder $reportingEvents,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function createAssessment(User $creator, array $data): Assessment
    {
        return DB::transaction(function () use ($creator, $data): Assessment {
            $assessment = Assessment::query()->forceCreate([
                'created_by' => $creator->id,
                'slug' => Str::slug($data['title']).'-'.Str::lower(Str::random(8)),
                'status' => AssessmentStatus::Draft,
            ]);

            $version = AssessmentVersion::query()->forceCreate([
                'assessment_id' => $assessment->id,
                'version_number' => 1,
                'title' => $data['title'],
                'description' => $data['description'] ?? null,
                'instructions' => $data['instructions'] ?? null,
                'language_code' => $data['language_code'],
                'status' => AssessmentVersionStatus::Draft,
                'created_by' => $creator->id,
                'lock_version' => 1,
            ]);

            $this->createQuestions($version, $data['questions'] ?? []);
            $this->reportingEvents->assessment(
                $assessment,
                ReportingEventType::AssessmentCreated,
                (int) $version->id,
            );

            return $assessment->fresh();
        }, 3);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function updateDraft(
        Assessment $assessment,
        int $versionId,
        int $expectedLockVersion,
        array $data,
    ): AssessmentVersion {
        return DB::transaction(function () use (
            $assessment,
            $versionId,
            $expectedLockVersion,
            $data,
        ): AssessmentVersion {
            $lockedAssessment = $this->lockAssessment($assessment->id);
            $version = $this->lockVersion($lockedAssessment, $versionId);

            $this->assertExpectedLockVersion($version, $expectedLockVersion);
            $this->assertAssessmentNotArchived($lockedAssessment);
            $this->assertDraft($version);
            $this->assertHasNoSubmissions($version);

            $version->forceFill([
                'title' => $data['title'],
                'description' => $data['description'] ?? null,
                'instructions' => $data['instructions'] ?? null,
                'language_code' => $data['language_code'],
            ]);
            $version->questions()->delete();
            $this->createQuestions($version, $data['questions']);

            $version->lock_version++;
            $version->save();
            $this->reportingEvents->assessment(
                $lockedAssessment,
                ReportingEventType::AssessmentVersionUpdated,
                (int) $version->id,
            );

            return $version->fresh(['questions.options']);
        }, 3);
    }

    public function createDraftVersion(Assessment $assessment, User $actor): AssessmentVersion
    {
        return DB::transaction(function () use ($assessment, $actor): AssessmentVersion {
            $lockedAssessment = $this->lockAssessment($assessment->id);
            $this->assertAssessmentNotArchived($lockedAssessment);

            if ($lockedAssessment->status !== AssessmentStatus::Published) {
                throw new AssessmentConflictException(
                    'Only a published assessment can be revised.',
                    'assessment_not_published',
                );
            }

            if ($lockedAssessment->versions()
                ->where('status', AssessmentVersionStatus::Draft)
                ->whereNull('discarded_at')
                ->exists()) {
                throw new AssessmentConflictException(
                    'This assessment already has an active draft version.',
                    'active_draft_exists',
                );
            }

            $source = $lockedAssessment->latestPublishedVersion()
                ->with(['questions.options'])
                ->first();

            if (! $source instanceof AssessmentVersion) {
                throw new AssessmentConflictException(
                    'A published version is required before creating a revision.',
                    'published_version_missing',
                );
            }

            $versionNumber = (int) $lockedAssessment->versions()->max('version_number') + 1;
            if ($versionNumber > 65535) {
                throw new AssessmentConflictException(
                    'No further version numbers are available for this assessment.',
                    'version_number_exhausted',
                );
            }

            $draft = AssessmentVersion::query()->forceCreate([
                'assessment_id' => $lockedAssessment->id,
                'version_number' => $versionNumber,
                'title' => $source->title,
                'description' => $source->description,
                'instructions' => $source->instructions,
                'language_code' => $source->language_code,
                'status' => AssessmentVersionStatus::Draft,
                'created_by' => $actor->id,
                'lock_version' => 1,
            ]);

            foreach ($source->questions as $sourceQuestion) {
                $question = Question::query()->forceCreate([
                    'assessment_version_id' => $draft->id,
                    'type' => $sourceQuestion->type,
                    'prompt' => $sourceQuestion->prompt,
                    'grading_guide' => $sourceQuestion->grading_guide,
                    'points' => $sourceQuestion->points,
                    'position' => $sourceQuestion->position,
                    'is_required' => $sourceQuestion->is_required,
                ]);

                foreach ($sourceQuestion->options as $sourceOption) {
                    QuestionOption::query()->forceCreate([
                        'assessment_version_id' => $draft->id,
                        'question_id' => $question->id,
                        'option_text' => $sourceOption->option_text,
                        'position' => $sourceOption->position,
                        'is_correct' => $sourceOption->is_correct,
                    ]);
                }
            }
            $this->reportingEvents->assessment(
                $lockedAssessment,
                ReportingEventType::AssessmentVersionCreated,
                (int) $draft->id,
            );

            return $draft->fresh(['questions.options']);
        }, 3);
    }

    public function publishVersion(
        Assessment $assessment,
        int $versionId,
        int $expectedLockVersion,
    ): AssessmentVersion {
        return DB::transaction(function () use (
            $assessment,
            $versionId,
            $expectedLockVersion,
        ): AssessmentVersion {
            $lockedAssessment = $this->lockAssessment($assessment->id);
            $version = $this->lockVersion($lockedAssessment, $versionId);

            $this->assertExpectedLockVersion($version, $expectedLockVersion);
            $this->assertAssessmentNotArchived($lockedAssessment);
            $this->assertDraft($version);
            $this->validatePublishableContent($version);

            $version->status = AssessmentVersionStatus::Published;
            $version->published_at = now();
            $version->lock_version++;
            $version->save();

            $lockedAssessment->status = AssessmentStatus::Published;
            $lockedAssessment->save();
            $this->reportingEvents->assessment(
                $lockedAssessment,
                ReportingEventType::AssessmentVersionPublished,
                (int) $version->id,
            );

            return $version->fresh(['questions.options']);
        }, 3);
    }

    public function discardDraft(
        Assessment $assessment,
        int $versionId,
        int $expectedLockVersion,
    ): AssessmentVersion {
        return DB::transaction(function () use (
            $assessment,
            $versionId,
            $expectedLockVersion,
        ): AssessmentVersion {
            $lockedAssessment = $this->lockAssessment($assessment->id);
            $version = $this->lockVersion($lockedAssessment, $versionId);

            $this->assertExpectedLockVersion($version, $expectedLockVersion);
            $this->assertAssessmentNotArchived($lockedAssessment);
            $this->assertDraft($version);
            $this->assertHasNoSubmissions($version);

            $version->discarded_at = now();
            $version->lock_version++;
            $version->save();
            $this->reportingEvents->assessment(
                $lockedAssessment,
                ReportingEventType::AssessmentVersionDiscarded,
                (int) $version->id,
            );

            $hasPublishedVersion = $lockedAssessment->versions()
                ->where('status', AssessmentVersionStatus::Published)
                ->whereNull('discarded_at')
                ->exists();
            if (! $hasPublishedVersion) {
                $lockedAssessment->status = AssessmentStatus::Archived;
                $lockedAssessment->save();
                $this->reportingEvents->assessment(
                    $lockedAssessment,
                    ReportingEventType::AssessmentArchived,
                );
            }

            return $version->fresh(['questions.options']);
        }, 3);
    }

    public function archiveAssessment(Assessment $assessment): Assessment
    {
        return DB::transaction(function () use ($assessment): Assessment {
            $lockedAssessment = $this->lockAssessment($assessment->id);
            $this->assertAssessmentNotArchived($lockedAssessment);

            $drafts = $lockedAssessment->versions()
                ->where('status', AssessmentVersionStatus::Draft)
                ->whereNull('discarded_at')
                ->lockForUpdate()
                ->get();

            foreach ($drafts as $draft) {
                $this->assertHasNoSubmissions($draft);
                $draft->discarded_at = now();
                $draft->lock_version++;
                $draft->save();
            }

            $lockedAssessment->status = AssessmentStatus::Archived;
            $lockedAssessment->save();
            $this->reportingEvents->assessment(
                $lockedAssessment,
                ReportingEventType::AssessmentArchived,
            );

            return $lockedAssessment->fresh(['latestPublishedVersion', 'activeDraftVersion']);
        }, 3);
    }

    /**
     * @param  array<int, array<string, mixed>>  $questions
     */
    private function createQuestions(AssessmentVersion $version, array $questions): void
    {
        foreach ($questions as $questionData) {
            $question = Question::query()->forceCreate([
                'assessment_version_id' => $version->id,
                'type' => $questionData['type'],
                'prompt' => $questionData['prompt'] ?? '',
                'grading_guide' => $questionData['grading_guide'] ?? null,
                'points' => $questionData['points'],
                'position' => $questionData['position'],
                'is_required' => $questionData['is_required'],
            ]);

            foreach ($questionData['options'] ?? [] as $optionData) {
                QuestionOption::query()->forceCreate([
                    'assessment_version_id' => $version->id,
                    'question_id' => $question->id,
                    'option_text' => $optionData['option_text'] ?? '',
                    'position' => $optionData['position'],
                    'is_correct' => $optionData['is_correct'],
                ]);
            }
        }
    }

    private function lockAssessment(int $assessmentId): Assessment
    {
        return Assessment::query()
            ->whereKey($assessmentId)
            ->lockForUpdate()
            ->firstOrFail();
    }

    private function lockVersion(Assessment $assessment, int $versionId): AssessmentVersion
    {
        return $assessment->versions()
            ->whereKey($versionId)
            ->lockForUpdate()
            ->firstOrFail();
    }

    private function assertExpectedLockVersion(
        AssessmentVersion $version,
        int $expectedLockVersion,
    ): void {
        if ($version->lock_version !== $expectedLockVersion) {
            throw new AssessmentConflictException(
                'This draft has changed. Reload the latest version before continuing.',
                'stale_version',
                $version->lock_version,
            );
        }
    }

    private function assertAssessmentNotArchived(Assessment $assessment): void
    {
        if ($assessment->status === AssessmentStatus::Archived) {
            throw new AssessmentConflictException(
                'Archived assessments cannot be changed.',
                'assessment_archived',
            );
        }
    }

    private function assertDraft(AssessmentVersion $version): void
    {
        if ($version->isDiscarded() || $version->status !== AssessmentVersionStatus::Draft) {
            throw new AssessmentConflictException(
                'Only an active draft version can be changed.',
                'version_not_draft',
                $version->lock_version,
            );
        }
    }

    private function assertHasNoSubmissions(AssessmentVersion $version): void
    {
        if ($version->submissions()->exists()) {
            throw new AssessmentConflictException(
                'A version referenced by submissions cannot be changed or discarded.',
                'version_has_submissions',
            );
        }
    }

    private function validatePublishableContent(AssessmentVersion $version): void
    {
        $version->load(['questions.options']);

        $errors = [];
        $languageValidator = Validator::make(
            ['language_code' => $version->language_code],
            ['language_code' => [new Bcp47LanguageCode]],
        );
        if ($languageValidator->fails()) {
            $errors['language_code'] = $languageValidator->errors()->get('language_code');
        }

        if (trim($version->title) === '') {
            $errors['title'] = ['A title is required before publication.'];
        }

        if ($version->questions->isEmpty()) {
            $errors['questions'] = ['At least one question is required before publication.'];
        }

        $totalPoints = 0.0;
        foreach ($version->questions as $index => $question) {
            $totalPoints += (float) $question->points;

            if (trim($question->prompt) === '') {
                $errors["questions.{$index}.prompt"] = ['A question prompt is required.'];
            }

            if ((float) $question->points <= 0) {
                $errors["questions.{$index}.points"] = ['Question points must be greater than zero.'];
            }

            if ($question->type === QuestionType::MultipleChoice) {
                if ($question->options->count() < 2) {
                    $errors["questions.{$index}.options"] = [
                        'Multiple-choice questions require at least two options.',
                    ];
                }

                foreach ($question->options as $optionIndex => $option) {
                    if (trim($option->option_text) === '') {
                        $errors["questions.{$index}.options.{$optionIndex}.option_text"] = [
                            'Options cannot be empty.',
                        ];
                    }
                }

                if ($question->options->where('is_correct', true)->count() !== 1) {
                    $errors["questions.{$index}.options"] = [
                        'Multiple-choice questions require exactly one correct option.',
                    ];
                }
            } elseif ($question->options->isNotEmpty()) {
                $errors["questions.{$index}.options"] = [
                    'Free-text questions cannot contain multiple-choice options.',
                ];
            }
        }

        if ($totalPoints <= 0) {
            $errors['questions'] = ['The total available score must be greater than zero.'];
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }
}
