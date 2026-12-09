<?php

namespace App\Http\Resources\Student;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class StudentQuestionResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'type' => $this->type->value,
            'prompt' => $this->prompt,
            'points' => $this->points,
            'position' => $this->position,
            'is_required' => $this->is_required,
            'options' => StudentQuestionOptionResource::collection(
                $this->whenLoaded('options'),
            ),
        ];
    }
}
