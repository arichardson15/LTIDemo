<?php

namespace App\Services;

use App\Enums\ProficiencyLevel;
use App\Exceptions\PermanentGradingException;

class GradingConfigurationService
{
    /**
     * @return array{grading_algorithm_version: string, grading_rubric_version: string, grading_rubric_snapshot: array{thresholds: array<string, int>, disclaimer: string}}
     */
    public function snapshot(): array
    {
        $algorithmVersion = (string) config('grading.algorithm_version');
        $rubricVersion = (string) config('grading.active_rubric_version');
        $rubric = config("grading.rubrics.{$rubricVersion}");

        if (
            $algorithmVersion !== 'multiple-choice-v1'
            || ! is_array($rubric)
            || ! is_array($rubric['thresholds'] ?? null)
            || ! is_string($rubric['disclaimer'] ?? null)
            || trim($rubric['disclaimer']) === ''
        ) {
            throw new PermanentGradingException('grading_policy_unavailable');
        }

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
            $previousThreshold = $threshold;
        }

        return [
            'grading_algorithm_version' => $algorithmVersion,
            'grading_rubric_version' => $rubricVersion,
            'grading_rubric_snapshot' => [
                'thresholds' => $rubric['thresholds'],
                'disclaimer' => $rubric['disclaimer'],
            ],
        ];
    }
}
