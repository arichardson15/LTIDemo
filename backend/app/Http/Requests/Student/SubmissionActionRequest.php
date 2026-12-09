<?php

namespace App\Http\Requests\Student;

use App\Enums\UserRole;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class SubmissionActionRequest extends FormRequest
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
            'student_id' => ['prohibited'],
            'assessment_id' => ['prohibited'],
            'assessment_version_id' => ['prohibited'],
            'attempt_number' => ['prohibited'],
            'status' => ['prohibited'],
            'submitted_at' => ['prohibited'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $allowed = [];
            foreach (array_diff(array_keys($this->all()), $allowed) as $unexpectedField) {
                $validator->errors()->add(
                    (string) $unexpectedField,
                    'This field is not allowed.',
                );
            }
        });
    }
}
