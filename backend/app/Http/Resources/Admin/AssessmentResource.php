<?php

namespace App\Http\Resources\Admin;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class AssessmentResource extends JsonResource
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
            'slug' => $this->slug,
            'status' => $this->status->value,
            'versions_count' => $this->whenCounted('versions'),
            'latest_published_version' => $this->whenLoaded(
                'latestPublishedVersion',
                fn () => new AssessmentVersionResource($this->latestPublishedVersion),
            ),
            'active_draft_version' => $this->whenLoaded(
                'activeDraftVersion',
                fn () => new AssessmentVersionResource($this->activeDraftVersion),
            ),
            'created_at' => $this->created_at?->toISOString(),
            'updated_at' => $this->updated_at?->toISOString(),
        ];
    }
}
