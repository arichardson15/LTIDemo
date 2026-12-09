<?php

namespace App\Http\Requests\Student;

use App\Enums\UserRole;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class SaveAnswerRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->role === UserRole::Student;
    }

    /**
     * @return array<string, array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'revision' => ['required', 'integer', 'min:0', 'max:4294967295'],
            'mutation_uuid' => ['required', 'uuid'],
            'selected_option_id' => ['present', 'nullable', 'integer', 'min:1'],
            'response_text' => ['present', 'nullable', 'string', 'max:10000'],
            'student_id' => ['prohibited'],
            'assessment_id' => ['prohibited'],
            'assessment_version_id' => ['prohibited'],
            'question_id' => ['prohibited'],
            'question_type' => ['prohibited'],
            'attempt_number' => ['prohibited'],
            'status' => ['prohibited'],
            'is_correct' => ['prohibited'],
            'grading_guide' => ['prohibited'],
            'points' => ['prohibited'],
            'required_question_count' => ['prohibited'],
            'completion_percentage' => ['prohibited'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $allowed = [
                'revision',
                'mutation_uuid',
                'selected_option_id',
                'response_text',
            ];

            foreach (array_diff(array_keys($this->all()), $allowed) as $unexpectedField) {
                $validator->errors()->add(
                    (string) $unexpectedField,
                    'This field is not allowed.',
                );
            }
        });
    }
}
