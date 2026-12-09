<?php

namespace App\Http\Resources\Admin;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ReportingAssessmentResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'assessment_id' => $this->resource['assessment_id'],
            'assessment_slug' => $this->resource['assessment_slug'],
            'assessment_status' => $this->resource['assessment_status'],
            'assessment_version_id' => $this->resource['assessment_version_id'],
            'version_number' => $this->resource['version_number'],
            'version_title' => $this->resource['version_title'],
            'language_code' => $this->resource['language_code'],
            'started_attempts' => $this->resource['started_attempts'],
            'submitted_attempts' => $this->resource['submitted_attempts'],
            'cancelled_attempts' => $this->resource['cancelled_attempts'],
            'awaiting_manual_review' => $this->resource['awaiting_manual_review'],
            'successfully_graded_attempts' => $this->resource['successfully_graded_attempts'],
            'currently_failed_attempts' => $this->resource['currently_failed_attempts'],
            'failed_grading_attempts' => $this->resource['failed_grading_attempts'],
            'completion_rate_percent' => $this->resource['completion_rate_percent'],
            'average_normalized_score_percent' => $this->resource['average_normalized_score_percent'],
            'average_grading_turnaround_seconds' => $this->resource['average_grading_turnaround_seconds'],
            'proficiency_distribution' => $this->resource['proficiency_distribution'],
        ];
    }
}
