<?php

namespace App\Services;

use App\Enums\AssessmentStatus;
use App\Enums\AssessmentVersionStatus;
use App\Enums\QuestionType;
use App\Enums\ReportingEventType;
use App\Enums\SubmissionStatus;
use App\Exceptions\SubmissionConflictException;
use App\Models\Answer;
use App\Models\Assessment;
use App\Models\AssessmentVersion;
use App\Models\Question;
use App\Models\QuestionOption;
use App\Models\Submission;
use App\Models\SubmissionAnswerMutation;
use App\Models\SubmissionAnswerState;
use App\Models\User;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use JsonException;

class StudentAssessmentService
{
    public function __construct(
        private readonly GradingConfigurationService $gradingConfiguration,
        private readonly GradingQueueDispatcher $gradingDispatcher,
        private readonly GradingTelemetry $gradingTelemetry,
        private readonly ReportingEventRecorder $reportingEvents,
    ) {}

    /**
     * @param  array<string, mixed>  $filters
     */
    public function discover(array $filters): LengthAwarePaginator
    {
        $query = Assessment::query()
            ->where('status', AssessmentStatus::Published)
            ->whereHas('latestPublishedVersion')
            ->with([
                'latestPublishedVersion' => fn (HasOne $version) => $version
                    ->withCount('questions'),
            ]);

        if (isset($filters['search'])) {
            $search = '%'.$filters['search'].'%';
            $query->where(function (Builder $assessments) use ($search): void {
                $assessments->where('slug', 'like', $search)
                    ->orWhereHas('latestPublishedVersion', function (Builder $version) use ($search): void {
                        $version->where('title', 'like', $search)
                            ->orWhere('description', 'like', $search);
                    });
            });
        }

        if (isset($filters['language_code'])) {
            $query->whereHas(
                'latestPublishedVersion',
                fn (Builder $version) => $version->where('language_code', $filters['language_code']),
            );
        }

        return $query
            ->orderByDesc('updated_at')
            ->orderByDesc('id')
            ->paginate($filters['per_page'] ?? 15)
            ->withQueryString();
    }

    public function findAvailableAssessment(int $assessmentId): Assessment
    {
        return Assessment::query()
            ->whereKey($assessmentId)
            ->where('status', AssessmentStatus::Published)
            ->with([
                'latestPublishedVersion' => fn (HasOne $version) => $version
                    ->with(['questions.options'])
                    ->withCount('questions'),
            ])
            ->whereHas('latestPublishedVersion')
            ->firstOrFail();
    }

    /**
     * @return array{submission: Submission, resumed: bool, replayed: bool}
     */
    public function startOrResume(
        Assessment $requestedAssessment,
        User $student,
        string $requestUuid,
    ): array {
        return DB::transaction(function () use ($requestedAssessment, $student, $requestUuid): array {
            $assessment = Assessment::query()
                ->whereKey($requestedAssessment->id)
                ->lockForUpdate()
                ->firstOrFail();
            $requestUuid = Str::lower($requestUuid);

            $priorRequest = DB::table('submission_start_requests')
                ->where('student_id', $student->id)
                ->where('assessment_id', $assessment->id)
                ->where('request_uuid', $requestUuid)
                ->first();

            if ($priorRequest !== null) {
                $priorSubmission = Submission::query()
                    ->whereKey($priorRequest->submission_id)
                    ->where('student_id', $student->id)
                    ->where('assessment_id', $assessment->id)
                    ->firstOrFail();
                $priorSubmission->assessmentVersion()
                    ->lockForUpdate()
                    ->firstOrFail();
                $priorSubmission = Submission::query()
                    ->whereKey($priorSubmission->id)
                    ->where('student_id', $student->id)
                    ->lockForUpdate()
                    ->firstOrFail();

                return [
                    'submission' => $this->loadSubmission($priorSubmission->id, $student->id),
                    'resumed' => $priorSubmission->status === SubmissionStatus::InProgress,
                    'replayed' => true,
                ];
            }

            $active = Submission::query()
                ->where('active_student_id', $student->id)
                ->where('active_assessment_id', $assessment->id)
                ->where('status', SubmissionStatus::InProgress)
                ->first();

            if ($active !== null) {
                $active->assessmentVersion()
                    ->lockForUpdate()
                    ->firstOrFail();
                $submission = Submission::query()
                    ->whereKey($active->id)
                    ->where('student_id', $student->id)
                    ->lockForUpdate()
                    ->firstOrFail();

                if ($submission->status === SubmissionStatus::InProgress) {
                    $this->rememberStartRequest(
                        $student->id,
                        $assessment->id,
                        $submission->id,
                        $requestUuid,
                    );
                    $this->reportingEvents->submission(
                        $submission,
                        ReportingEventType::SubmissionStarted,
                    );

                    return [
                        'submission' => $this->loadSubmission($submission->id, $student->id),
                        'resumed' => true,
                        'replayed' => false,
                    ];
                }
            }

            if ($assessment->status !== AssessmentStatus::Published) {
                throw new SubmissionConflictException(
                    'This assessment is not accepting new attempts.',
                    'assessment_unavailable',
                );
            }

            $version = AssessmentVersion::query()
                ->where('assessment_id', $assessment->id)
                ->where('status', AssessmentVersionStatus::Published)
                ->whereNull('discarded_at')
                ->orderByDesc('version_number')
                ->lockForUpdate()
                ->first();

            if ($version === null) {
                throw new SubmissionConflictException(
                    'This assessment has no published version available.',
                    'assessment_unavailable',
                );
            }

            $attemptNumber = (int) Submission::query()
                ->where('student_id', $student->id)
                ->where('assessment_id', $assessment->id)
                ->max('attempt_number') + 1;

            $submission = Submission::query()->forceCreate([
                'assessment_id' => $assessment->id,
                'assessment_version_id' => $version->id,
                'student_id' => $student->id,
                'attempt_number' => $attemptNumber,
                'status' => SubmissionStatus::InProgress,
                'active_student_id' => $student->id,
                'active_assessment_id' => $assessment->id,
                'started_at' => now(),
            ]);
            $this->rememberStartRequest(
                $student->id,
                $assessment->id,
                $submission->id,
                $requestUuid,
            );
            $this->reportingEvents->submission(
                $submission,
                ReportingEventType::SubmissionStarted,
            );

            return [
                'submission' => $this->loadSubmission($submission->id, $student->id),
                'resumed' => false,
                'replayed' => false,
            ];
        }, 3);
    }

    public function findOwnedSubmission(int $submissionId, int $studentId): Submission
    {
        return $this->loadSubmission($submissionId, $studentId);
    }

    public function findOwnedSubmissionForAuthorization(int $submissionId, int $studentId): Submission
    {
        return Submission::query()
            ->whereKey($submissionId)
            ->where('student_id', $studentId)
            ->firstOrFail();
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     *
     * @throws JsonException
     */
    public function saveAnswer(
        int $submissionId,
        int $studentId,
        int $questionId,
        array $data,
    ): array {
        return DB::transaction(function () use (
            $submissionId,
            $studentId,
            $questionId,
            $data,
        ): array {
            $submission = $this->lockOwnedSubmission($submissionId, $studentId);
            $this->assertInProgress($submission);

            $question = Question::query()
                ->where('assessment_version_id', $submission->assessment_version_id)
                ->whereKey($questionId)
                ->firstOrFail();

            $answerInput = $this->validateAnswerForQuestion($question, $submission, $data);
            $expectedRevision = (int) $data['revision'];
            $mutationUuid = Str::lower((string) $data['mutation_uuid']);
            $payloadHash = hash('sha256', json_encode([
                'revision' => $expectedRevision,
                'selected_option_id' => $answerInput['selected_option_id'],
                'response_text' => $answerInput['response_text'],
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));

            $state = SubmissionAnswerState::query()
                ->where('submission_id', $submission->id)
                ->where('question_id', $question->id)
                ->lockForUpdate()
                ->first();

            $currentRevision = $state?->revision ?? 0;
            $mutation = SubmissionAnswerMutation::query()
                ->where('submission_id', $submission->id)
                ->where('question_id', $question->id)
                ->where('mutation_uuid', $mutationUuid)
                ->first();

            if ($mutation !== null) {
                if (! hash_equals($mutation->payload_hash, $payloadHash)) {
                    throw new SubmissionConflictException(
                        'This mutation identifier was already used with different answer content.',
                        'mutation_uuid_reused',
                        $this->currentAnswer($submission, $question, $state),
                    );
                }

                if ($mutation->applied_revision !== $currentRevision) {
                    throw new SubmissionConflictException(
                        'This answer was changed again after the mutation was applied. Review the current response before continuing.',
                        'mutation_superseded',
                        $this->currentAnswer($submission, $question, $state),
                    );
                }

                return $this->currentAnswer($submission, $question, $state) + [
                    'mutation_uuid' => $mutationUuid,
                    'replayed' => true,
                ];
            }

            if ($expectedRevision !== $currentRevision) {
                throw new SubmissionConflictException(
                    'This answer changed elsewhere. Review the current response before saving again.',
                    'stale_answer_revision',
                    $this->currentAnswer($submission, $question, $state),
                );
            }

            $nextRevision = $currentRevision + 1;
            if ($state === null) {
                $state = SubmissionAnswerState::query()->create([
                    'submission_id' => $submission->id,
                    'assessment_version_id' => $submission->assessment_version_id,
                    'question_id' => $question->id,
                    'revision' => $nextRevision,
                ]);
            } else {
                $state->revision = $nextRevision;
                $state->save();
            }

            $answer = Answer::query()
                ->where('submission_id', $submission->id)
                ->where('question_id', $question->id)
                ->first();

            if (
                $answerInput['selected_option_id'] === null
                && $answerInput['response_text'] === null
            ) {
                $answer?->delete();
            } elseif ($answer === null) {
                Answer::query()->create([
                    'submission_id' => $submission->id,
                    'assessment_version_id' => $submission->assessment_version_id,
                    'question_id' => $question->id,
                    'question_type' => $question->type->value,
                    ...$answerInput,
                ]);
            } else {
                $answer->forceFill([
                    'question_type' => $question->type->value,
                    ...$answerInput,
                ])->save();
            }

            SubmissionAnswerMutation::query()->create([
                'submission_id' => $submission->id,
                'assessment_version_id' => $submission->assessment_version_id,
                'question_id' => $question->id,
                'mutation_uuid' => $mutationUuid,
                'payload_hash' => $payloadHash,
                'applied_revision' => $nextRevision,
            ]);

            return $this->currentAnswer($submission, $question, $state) + [
                'mutation_uuid' => $mutationUuid,
                'replayed' => false,
            ];
        }, 3);
    }

    public function submit(int $submissionId, int $studentId): Submission
    {
        return DB::transaction(function () use ($submissionId, $studentId): Submission {
            $this->gradingDispatcher->lockConfiguredTransport();
            $submission = $this->lockOwnedSubmission($submissionId, $studentId);

            if ($submission->status === SubmissionStatus::Submitted) {
                return $submission;
            }

            $this->assertInProgress($submission);
            $this->validateRequiredAnswers($submission);

            $submission->status = SubmissionStatus::Submitted;
            $submission->submitted_at = now();
            $submission->active_student_id = null;
            $submission->active_assessment_id = null;
            $submission->forceFill([
                ...$this->gradingConfiguration->snapshot(),
                'grading_last_dispatched_at' => now(),
            ]);
            $submission->save();
            $this->gradingDispatcher->dispatch($submission);
            $this->reportingEvents->submission(
                $submission,
                ReportingEventType::SubmissionSubmitted,
            );
            $this->gradingTelemetry->record((int) $submission->id, 'submission_queued');

            return $this->loadSubmission($submission->id, $studentId);
        }, 3);
    }

    public function cancel(int $submissionId, int $studentId): Submission
    {
        return DB::transaction(function () use ($submissionId, $studentId): Submission {
            $submission = $this->lockOwnedSubmission($submissionId, $studentId);

            if ($submission->status === SubmissionStatus::Cancelled) {
                return $submission;
            }

            $this->assertInProgress($submission);
            $submission->status = SubmissionStatus::Cancelled;
            $submission->active_student_id = null;
            $submission->active_assessment_id = null;
            $submission->save();
            $this->reportingEvents->submission(
                $submission,
                ReportingEventType::SubmissionCancelled,
            );

            return $this->loadSubmission($submission->id, $studentId);
        }, 3);
    }

    /**
     * @return array<string, mixed>
     */
    private function validateAnswerForQuestion(
        Question $question,
        Submission $submission,
        array $data,
    ): array {
        $selectedOptionId = $data['selected_option_id'] === null
            ? null
            : (int) $data['selected_option_id'];
        $responseText = $data['response_text'];

        if ($question->type === QuestionType::MultipleChoice) {
            if ($responseText !== null) {
                throw ValidationException::withMessages([
                    'response_text' => ['Multiple-choice answers cannot contain text.'],
                ]);
            }

            if ($selectedOptionId !== null && ! QuestionOption::query()
                ->where('assessment_version_id', $submission->assessment_version_id)
                ->where('question_id', $question->id)
                ->whereKey($selectedOptionId)
                ->exists()) {
                throw ValidationException::withMessages([
                    'selected_option_id' => ['Choose an option belonging to this question.'],
                ]);
            }
        } elseif ($selectedOptionId !== null) {
            throw ValidationException::withMessages([
                'selected_option_id' => ['Free-text answers cannot select an option.'],
            ]);
        }

        return [
            'selected_option_id' => $selectedOptionId,
            'response_text' => $responseText,
        ];
    }

    private function validateRequiredAnswers(Submission $submission): void
    {
        $requiredQuestions = Question::query()
            ->where('assessment_version_id', $submission->assessment_version_id)
            ->where('is_required', true)
            ->orderBy('position')
            ->get(['id', 'type']);
        $answers = Answer::query()
            ->where('submission_id', $submission->id)
            ->whereIn('question_id', $requiredQuestions->modelKeys())
            ->get(['question_id', 'selected_option_id', 'response_text'])
            ->keyBy('question_id');

        $missingQuestionIds = [];
        foreach ($requiredQuestions as $question) {
            $answer = $answers->get($question->id);
            $isAnswered = $answer !== null
                && ($question->type === QuestionType::MultipleChoice
                    ? $answer->selected_option_id !== null
                    : is_string($answer->response_text)
                        && trim($answer->response_text) !== '');

            if (! $isAnswered) {
                $missingQuestionIds[] = (int) $question->id;
            }
        }

        if ($missingQuestionIds !== []) {
            $errors = [];
            foreach ($missingQuestionIds as $questionId) {
                $errors["questions.{$questionId}"] = ['This required question must be answered.'];
            }

            throw ValidationException::withMessages($errors);
        }
    }

    private function assertInProgress(Submission $submission): void
    {
        if ($submission->status !== SubmissionStatus::InProgress) {
            throw new SubmissionConflictException(
                'Answers can only be changed while an attempt is in progress.',
                'submission_not_in_progress',
            );
        }
    }

    private function lockOwnedSubmission(int $submissionId, int $studentId): Submission
    {
        return Submission::query()
            ->whereKey($submissionId)
            ->where('student_id', $studentId)
            ->lockForUpdate()
            ->firstOrFail();
    }

    private function loadSubmission(int $submissionId, int $studentId): Submission
    {
        return Submission::query()
            ->whereKey($submissionId)
            ->where('student_id', $studentId)
            ->with([
                'assessmentVersion.questions.options',
                'answers',
                'answerStates',
                'latestResult',
            ])
            ->firstOrFail();
    }

    private function rememberStartRequest(
        int $studentId,
        int $assessmentId,
        int $submissionId,
        string $requestUuid,
    ): void {
        DB::table('submission_start_requests')->insert([
            'student_id' => $studentId,
            'assessment_id' => $assessmentId,
            'submission_id' => $submissionId,
            'request_uuid' => $requestUuid,
            'created_at' => now(),
        ]);
    }

    /**
     * @return array{question_id: int, revision: int, selected_option_id: int|null, response_text: string|null}
     */
    private function currentAnswer(
        Submission $submission,
        Question $question,
        ?SubmissionAnswerState $state,
    ): array {
        $answer = Answer::query()
            ->where('submission_id', $submission->id)
            ->where('question_id', $question->id)
            ->first();

        return [
            'question_id' => (int) $question->id,
            'revision' => $state?->revision ?? 0,
            'selected_option_id' => $answer?->selected_option_id === null
                ? null
                : (int) $answer->selected_option_id,
            'response_text' => $answer?->response_text,
        ];
    }
}
