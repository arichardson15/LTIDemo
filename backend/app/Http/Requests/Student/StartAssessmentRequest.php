<?php

namespace App\Http\Requests\Student;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class StartAssessmentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('startAttempt', $this->route('assessment')) ?? false;
    }

    /**
     * @return array<string, array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'request_uuid' => ['required', 'uuid'],
            'student_id' => ['prohibited'],
            'assessment_version_id' => ['prohibited'],
            'attempt_number' => ['prohibited'],
            'status' => ['prohibited'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $allowed = ['request_uuid'];
            foreach (array_diff(array_keys($this->all()), $allowed) as $unexpectedField) {
                $validator->errors()->add((string) $unexpectedField, 'This field is not allowed.');
            }
        });
    }
}
