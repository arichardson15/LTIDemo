<?php

namespace App\Http\Resources\Admin;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class QuestionResource extends JsonResource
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
            'type' => $this->type->value,
            'prompt' => $this->prompt,
            'grading_guide' => $this->grading_guide,
            'points' => (float) $this->points,
            'position' => $this->position,
            'is_required' => $this->is_required,
            'options' => QuestionOptionResource::collection($this->whenLoaded('options')),
        ];
    }
}
