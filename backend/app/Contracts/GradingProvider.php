<?php

namespace App\Contracts;

use App\DTOs\Grading\GradingCalculation;
use App\DTOs\Grading\GradingCircuitPermit;
use App\Models\Submission;

interface GradingProvider
{
    public function acquirePermit(): GradingCircuitPermit;

    public function calculate(
        Submission $submission,
        GradingCircuitPermit $permit,
    ): GradingCalculation;

    public function cancelPermit(GradingCircuitPermit $permit): void;

    /**
     * @return array{state: string, failures: int, open_until: ?int}
     */
    public function circuitSnapshot(): array;
}
