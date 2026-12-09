<?php

namespace App\DTOs\Grading;

final readonly class GradingCalculation
{
    /**
     * @param  list<GradingQuestionOutcome>  $outcomes
     */
    public function __construct(
        public array $outcomes,
        public string $score,
        public string $maxScore,
        public bool $hasFreeText,
    ) {}
}
