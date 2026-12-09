<?php

namespace App\DTOs\Grading;

final readonly class GradingQuestionOutcome
{
    public function __construct(
        public int $questionId,
        public string $status,
        public ?string $score,
        public string $maxScore,
        public ?bool $isCorrect,
    ) {}
}
