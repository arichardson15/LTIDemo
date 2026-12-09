<?php

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

class ArchiveAssessmentRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return $this->user()?->can('archive', $this->route('assessment')) ?? false;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'created_by' => ['prohibited'],
            'slug' => ['prohibited'],
            'status' => ['prohibited'],
            'assessment_id' => ['prohibited'],
            'version_number' => ['prohibited'],
            'published_at' => ['prohibited'],
            'lock_version' => ['prohibited'],
        ];
    }
}
