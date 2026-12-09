<?php

namespace App\Services;

use App\Enums\ProficiencyLevel;
use App\Exceptions\PermanentGradingException;

class DemonstrationRubric
{
    /**
     * @param  array{thresholds: array<string, int>, disclaimer: string}  $rubric
     */
    public function proficiencyLevel(string $score, string $maxScore, array $rubric): ProficiencyLevel
    {
        if (bccomp($maxScore, '0.00', 2) <= 0) {
            throw new PermanentGradingException('grading_data_invalid');
        }

        $configuredThresholds = [];
        $previousThreshold = -1;
        foreach (ProficiencyLevel::cases() as $level) {
            $threshold = $rubric['thresholds'][$level->value] ?? null;
            if (
                ! is_int($threshold)
                || $threshold < $previousThreshold
                || $threshold > 100
                || ($level === ProficiencyLevel::A1 && $threshold !== 0)
            ) {
                throw new PermanentGradingException('grading_policy_unavailable');
            }
            $configuredThresholds[$level->value] = $threshold;
            $previousThreshold = $threshold;
        }

        $levels = array_reverse(ProficiencyLevel::cases());
        foreach ($levels as $level) {
            $threshold = $configuredThresholds[$level->value];
            if (bccomp(
                bcmul($score, '100', 0),
                bcmul($maxScore, (string) $threshold, 0),
                0,
            ) >= 0) {
                return $level;
            }
        }

        return ProficiencyLevel::A1;
    }
}
