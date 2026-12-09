<?php

namespace App\Http\Resources\Student;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class StudentAssessmentResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $version = $this->resource->relationLoaded('latestPublishedVersion')
            ? $this->resource->getRelation('latestPublishedVersion')
            : null;

        return [
            'id' => $this->id,
            'slug' => $this->slug,
            'title' => $version?->title,
            'description' => $version?->description,
            'instructions' => $version?->instructions,
            'language_code' => $version?->language_code,
            'version_id' => $version?->id,
            'version_number' => $version?->version_number,
            'questions_count' => $version?->questions_count,
        ];
    }
}
