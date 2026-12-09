<?php

namespace App\Http\Resources\Student;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class StudentSubmissionResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $version = $this->assessmentVersion;
        $states = $this->answerStates->keyBy('question_id');

        return [
            'id' => $this->id,
            'assessment_id' => $this->assessment_id,
            'attempt_number' => $this->attempt_number,
            'status' => $this->status->value,
            'started_at' => $this->started_at?->toISOString(),
            'submitted_at' => $this->submitted_at?->toISOString(),
            'result' => $this->studentResult(),
            'version' => [
                'id' => $version->id,
                'version_number' => $version->version_number,
                'title' => $version->title,
                'description' => $version->description,
                'instructions' => $version->instructions,
                'language_code' => $version->language_code,
                'questions' => StudentQuestionResource::collection($version->questions),
            ],
            'answers' => $this->answers->map(fn ($answer): array => [
                'question_id' => $answer->question_id,
                'selected_option_id' => $answer->selected_option_id,
                'response_text' => $answer->response_text,
                'revision' => $states->get($answer->question_id)?->revision ?? 0,
            ])->values(),
            'answer_revisions' => $this->answerStates->map(fn ($state): array => [
                'question_id' => $state->question_id,
                'revision' => $state->revision,
            ])->values(),
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function studentResult(): ?array
    {
        if ($this->status->value !== 'graded' || $this->latestResult === null) {
            return null;
        }

        return [
            'score' => $this->latestResult->score,
            'max_score' => $this->latestResult->max_score,
            'proficiency_level' => $this->latestResult->proficiency_level->value,
            'graded_at' => $this->latestResult->graded_at?->toISOString(),
            'rubric_disclaimer' => $this->latestResult->rubric_definition['disclaimer']
                ?? 'Illustrative demonstration labels only; this rubric is not a validated language proficiency measurement.',
        ];
    }
}
