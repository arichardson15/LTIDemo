<?php

namespace App\Services;

use App\Contracts\GradingProvider;
use App\DTOs\Grading\GradingCalculation;
use App\DTOs\Grading\GradingCircuitPermit;
use App\DTOs\Grading\GradingQuestionOutcome;
use App\Models\Submission;

class LocalGradingProvider implements GradingProvider
{
    public function __construct(private readonly AutomatedGradingService $automatedGrading) {}

    public function acquirePermit(): GradingCircuitPermit
    {
        return new GradingCircuitPermit(true, 'closed', 0);
    }

    public function calculate(
        Submission $submission,
        GradingCircuitPermit $permit,
    ): GradingCalculation {
        $calculation = $this->automatedGrading->calculate($submission);
        $outcomes = array_map(
            fn (array $outcome): GradingQuestionOutcome => new GradingQuestionOutcome(
                (int) $outcome['question_id'],
                (string) $outcome['status'],
                $outcome['score'] === null ? null : (string) $outcome['score'],
                (string) $outcome['max_score'],
                $outcome['is_correct'] === null ? null : (bool) $outcome['is_correct'],
            ),
            $calculation['outcomes'],
        );

        return new GradingCalculation(
            $outcomes,
            $calculation['score'],
            $calculation['max_score'],
            $calculation['has_free_text'],
        );
    }

    public function cancelPermit(GradingCircuitPermit $permit): void {}

    public function circuitSnapshot(): array
    {
        return ['state' => 'disabled', 'failures' => 0, 'open_until' => null];
    }
}
