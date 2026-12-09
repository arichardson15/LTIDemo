<?php

namespace App\Http\Resources\Student;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class StudentSubmissionSummaryResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'assessment_id' => $this->assessment_id,
            'assessment_title' => $this->assessmentVersion?->title,
            'assessment_version_id' => $this->assessment_version_id,
            'version_number' => $this->assessmentVersion?->version_number,
            'attempt_number' => $this->attempt_number,
            'status' => $this->status->value,
            'started_at' => $this->started_at?->toISOString(),
            'submitted_at' => $this->submitted_at?->toISOString(),
            'result' => $this->status->value === 'graded' && $this->latestResult !== null
                ? [
                    'score' => $this->latestResult->score,
                    'max_score' => $this->latestResult->max_score,
                    'proficiency_level' => $this->latestResult->proficiency_level->value,
                    'graded_at' => $this->latestResult->graded_at?->toISOString(),
                    'rubric_disclaimer' => $this->latestResult->rubric_definition['disclaimer']
                        ?? 'Illustrative demonstration labels only; this rubric is not a validated language proficiency measurement.',
                ]
                : null,
        ];
    }
}
