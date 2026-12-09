<?php

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

class CreateAssessmentVersionRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return $this->user()?->can('createVersion', $this->route('assessment')) ?? false;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'assessment_id' => ['prohibited'],
            'version_number' => ['prohibited'],
            'status' => ['prohibited'],
            'published_at' => ['prohibited'],
            'discarded_at' => ['prohibited'],
            'created_by' => ['prohibited'],
            'lock_version' => ['prohibited'],
            'questions' => ['prohibited'],
        ];
    }
}
