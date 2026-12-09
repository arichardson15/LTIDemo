<?php

namespace App\Http\Resources\Admin;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ReportingResultRevisionResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'result_id' => $this->resource['result_id'],
            'submission_id' => $this->resource['submission_id'],
            'assessment_id' => $this->resource['assessment_id'],
            'assessment_version_id' => $this->resource['assessment_version_id'],
            'revision' => $this->resource['revision'],
            'score' => $this->resource['score'],
            'max_score' => $this->resource['max_score'],
            'normalized_percent' => $this->resource['normalized_percent'],
            'proficiency_level' => $this->resource['proficiency_level'],
            'grading_method' => $this->resource['grading_method'],
            'grading_version' => $this->resource['grading_version'],
            'algorithm_version' => $this->resource['algorithm_version'],
            'graded_at' => $this->resource['graded_at'],
            'is_latest' => $this->resource['is_latest'],
        ];
    }
}
