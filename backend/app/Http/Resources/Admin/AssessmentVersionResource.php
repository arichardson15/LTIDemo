<?php

namespace App\Http\Resources\Admin;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class AssessmentVersionResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'version_number' => $this->version_number,
            'title' => $this->title,
            'description' => $this->description,
            'instructions' => $this->instructions,
            'language_code' => $this->language_code,
            'status' => $this->isDiscarded() ? 'discarded' : $this->status->value,
            'published_at' => $this->published_at?->toISOString(),
            'discarded_at' => $this->discarded_at?->toISOString(),
            'lock_version' => $this->lock_version,
            'questions_count' => $this->whenCounted('questions'),
            'questions' => QuestionResource::collection($this->whenLoaded('questions')),
            'created_at' => $this->created_at?->toISOString(),
            'updated_at' => $this->updated_at?->toISOString(),
        ];
    }
}
