<?php

namespace App\Services;

use App\Contracts\GradingProvider;
use App\DTOs\Grading\GradingCalculation;
use App\DTOs\Grading\GradingCircuitPermit;
use App\DTOs\Grading\GradingQuestionOutcome;
use App\Enums\QuestionType;
use App\Exceptions\PermanentGradingException;
use App\Models\Answer;
use App\Models\Submission;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

class HttpGradingProvider implements GradingProvider
{
    public function __construct(
        private readonly GradingCircuitBreaker $circuitBreaker,
        private readonly GradingTelemetry $telemetry,
    ) {}

    public function acquirePermit(): GradingCircuitPermit
    {
        return $this->circuitBreaker->acquirePermit();
    }

    public function calculate(
        Submission $submission,
        GradingCircuitPermit $permit,
    ): GradingCalculation {
        if (! $permit->allowed) {
            throw new RuntimeException('The external grading service circuit is open.');
        }

        [$request, $expected] = $this->buildRequest($submission);
        $correlationId = (string) Str::uuid();
        $url = rtrim((string) config('grading.external.base_url'), '/').'/api/v1/grades';
        $requestBody = json_encode($request, JSON_THROW_ON_ERROR);
        if (strlen($requestBody) > (int) config('grading.external.max_request_bytes', 131072)) {
            throw new PermanentGradingException('grading_request_too_large');
        }

        try {
            $response = Http::acceptJson()
                ->asJson()
                ->withToken((string) config('grading.external.bearer_token'))
                ->withHeaders(['X-Correlation-ID' => $correlationId])
                ->connectTimeout((int) config('grading.external.connect_timeout_seconds', 2))
                ->timeout((int) config('grading.external.request_timeout_seconds', 8))
                ->withBody($requestBody, 'application/json')
                ->post($url);
        } catch (ConnectionException $exception) {
            $this->recordAvailabilityFailure($submission, $permit);
            throw new RuntimeException('The external grading service is unavailable.', 0, $exception);
        }

        if ($this->isAvailabilityFailure($response)) {
            $this->recordAvailabilityFailure($submission, $permit);
            throw new RuntimeException('The external grading service is temporarily unavailable.');
        }

        if ($response->status() === 401 || $response->status() === 403) {
            throw new PermanentGradingException('grading_service_auth_failed');
        }

        if (! $response->successful()) {
            throw new PermanentGradingException('grading_service_rejected_request');
        }

        if (
            strlen($response->body()) > (int) config('grading.external.max_response_bytes', 131072)
            || ! str_starts_with(strtolower((string) $response->header('Content-Type')), 'application/json')
        ) {
            throw new PermanentGradingException('grading_service_invalid_response');
        }

        try {
            $payload = $response->json();
            $calculation = $this->validateResponse($payload, $request['gradingRequestId'], $expected);
        } catch (PermanentGradingException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            throw new PermanentGradingException('grading_service_invalid_response');
        }

        $transition = $this->circuitBreaker->recordSuccess($permit);
        if ($transition !== null) {
            $this->telemetry->record(
                (int) $submission->id,
                'circuit_state_transition',
                outcome: $transition,
            );
        }

        return $calculation;
    }

    public function cancelPermit(GradingCircuitPermit $permit): void
    {
        $this->circuitBreaker->cancelPermit($permit);
    }

    public function circuitSnapshot(): array
    {
        return $this->circuitBreaker->snapshot();
    }

    /**
     * @return array{0: array{gradingRequestId: string, algorithmVersion: string, questions: list<array<string, int|string|null>>}, 1: array<int, array{type: string, max_points: string}>}
     */
    private function buildRequest(Submission $submission): array
    {
        $algorithmVersion = (string) $submission->grading_algorithm_version;
        $requestId = 'grade-v1-'.hash('sha256', implode(':', [
            (string) $submission->id,
            (string) $submission->assessment_version_id,
            $algorithmVersion,
        ]));
        $answers = $submission->answers->keyBy('question_id');
        $questions = [];
        $expected = [];

        foreach ($submission->assessmentVersion->questions->sortBy('position') as $question) {
            $type = $question->type->value;
            $maxPoints = (string) $question->points;
            $correctOptionId = null;
            $selectedOptionId = null;

            if ($question->type === QuestionType::MultipleChoice) {
                $correctOption = $question->options->firstWhere('is_correct', true);
                if ($correctOption === null) {
                    throw new PermanentGradingException('grading_data_invalid');
                }
                $correctOptionId = (int) $correctOption->id;

                /** @var Answer|null $answer */
                $answer = $answers->get($question->id);
                $selectedOptionId = $answer?->selected_option_id === null
                    ? null
                    : (int) $answer->selected_option_id;
            } elseif ($question->type !== QuestionType::FreeText) {
                throw new PermanentGradingException('grading_data_invalid');
            }

            $questions[] = [
                'questionId' => (int) $question->id,
                'type' => $type,
                'maxPoints' => $maxPoints,
                'correctOptionId' => $correctOptionId,
                'selectedOptionId' => $selectedOptionId,
            ];
            $expected[(int) $question->id] = [
                'type' => $type,
                'max_points' => $maxPoints,
            ];
        }

        return [[
            'gradingRequestId' => $requestId,
            'algorithmVersion' => $algorithmVersion,
            'questions' => $questions,
        ], $expected];
    }

    /**
     * @param  array<int, array{type: string, max_points: string}>  $expected
     */
    private function validateResponse(mixed $payload, string $requestId, array $expected): GradingCalculation
    {
        if (
            ! is_array($payload)
            || ($payload['gradingRequestId'] ?? null) !== $requestId
            || ($payload['algorithmVersion'] ?? null) !== 'multiple-choice-v1'
            || ! is_bool($payload['requiresManualReview'] ?? null)
            || ! is_array($payload['outcomes'] ?? null)
            || count($payload['outcomes']) !== count($expected)
        ) {
            throw new PermanentGradingException('grading_service_invalid_response');
        }

        $hasFreeText = in_array(
            QuestionType::FreeText->value,
            array_column($expected, 'type'),
            true,
        );
        if ($payload['requiresManualReview'] !== $hasFreeText) {
            throw new PermanentGradingException('grading_service_invalid_response');
        }

        $outcomes = [];
        $seen = [];
        $earnedPoints = '0.00';
        $availablePoints = '0.00';
        foreach ($payload['outcomes'] as $outcome) {
            if (! is_array($outcome) || ! is_int($outcome['questionId'] ?? null)) {
                throw new PermanentGradingException('grading_service_invalid_response');
            }

            $questionId = $outcome['questionId'];
            $question = $expected[$questionId] ?? null;
            if ($question === null || isset($seen[$questionId])) {
                throw new PermanentGradingException('grading_service_invalid_response');
            }
            $seen[$questionId] = true;

            $maxScore = $this->validatedDecimal($outcome['maxScore'] ?? null);
            if (bccomp($maxScore, $question['max_points'], 2) !== 0) {
                throw new PermanentGradingException('grading_service_invalid_response');
            }
            $availablePoints = bcadd($availablePoints, $maxScore, 2);

            if ($question['type'] === QuestionType::FreeText->value) {
                if (
                    ($outcome['questionType'] ?? null) !== QuestionType::FreeText->value
                    || ($outcome['status'] ?? null) !== 'pending_review'
                    || ($outcome['score'] ?? null) !== null
                    || ($outcome['isCorrect'] ?? null) !== null
                ) {
                    throw new PermanentGradingException('grading_service_invalid_response');
                }
                $score = null;
                $isCorrect = null;
                $status = 'pending_review';
            } else {
                if (
                    ($outcome['questionType'] ?? null) !== QuestionType::MultipleChoice->value
                    || ($outcome['status'] ?? null) !== 'automated'
                    || ! is_bool($outcome['isCorrect'] ?? null)
                ) {
                    throw new PermanentGradingException('grading_service_invalid_response');
                }
                $score = $this->validatedDecimal($outcome['score'] ?? null);
                if (
                    bccomp($score, '0.00', 2) < 0
                    || bccomp($score, $maxScore, 2) > 0
                    || ($outcome['isCorrect'] && bccomp($score, $maxScore, 2) !== 0)
                    || (! $outcome['isCorrect'] && bccomp($score, '0.00', 2) !== 0)
                ) {
                    throw new PermanentGradingException('grading_service_invalid_response');
                }
                $earnedPoints = bcadd($earnedPoints, $score, 2);
                $isCorrect = $outcome['isCorrect'];
                $status = 'automated';
            }

            $outcomes[] = new GradingQuestionOutcome(
                $questionId,
                $status,
                $score,
                $maxScore,
                $isCorrect,
            );
        }

        $responseEarned = $this->validatedDecimal($payload['earnedPoints'] ?? null);
        $responseAvailable = $this->validatedDecimal($payload['availablePoints'] ?? null);
        if (
            count($seen) !== count($expected)
            || bccomp($responseEarned, $earnedPoints, 2) !== 0
            || bccomp($responseAvailable, $availablePoints, 2) !== 0
        ) {
            throw new PermanentGradingException('grading_service_invalid_response');
        }

        return new GradingCalculation($outcomes, $earnedPoints, $availablePoints, $hasFreeText);
    }

    private function validatedDecimal(mixed $value): string
    {
        if (
            ! is_string($value)
            || ! preg_match('/^(?:0|[1-9][0-9]{0,5})\.[0-9]{2}$/D', $value)
        ) {
            throw new PermanentGradingException('grading_service_invalid_response');
        }

        return $value;
    }

    private function isAvailabilityFailure(Response $response): bool
    {
        return in_array($response->status(), [408, 429], true)
            || $response->serverError();
    }

    private function recordAvailabilityFailure(
        Submission $submission,
        GradingCircuitPermit $permit,
    ): void {
        $transition = $this->circuitBreaker->recordAvailabilityFailure($permit);
        if ($transition !== null) {
            $this->telemetry->record(
                (int) $submission->id,
                'circuit_state_transition',
                outcome: $transition,
            );
        }
    }
}
