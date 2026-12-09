<?php

namespace App\Http\Requests\Admin;

use App\Enums\QuestionType;
use App\Models\Assessment;
use App\Rules\Bcp47LanguageCode;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class StoreAssessmentRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return $this->user()?->can('create', Assessment::class) ?? false;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'title' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:5000'],
            'instructions' => ['nullable', 'string', 'max:5000'],
            'language_code' => ['required', 'string', new Bcp47LanguageCode],
            'questions' => ['sometimes', 'array', 'max:100'],
            'questions.*.type' => ['required', Rule::enum(QuestionType::class)],
            'questions.*.prompt' => ['nullable', 'string', 'max:10000'],
            'questions.*.grading_guide' => ['nullable', 'string', 'max:10000'],
            'questions.*.points' => ['required', 'numeric', 'gt:0', 'max:999999.99', 'decimal:0,2'],
            'questions.*.position' => ['required', 'integer', 'min:1', 'max:65535', 'distinct:strict'],
            'questions.*.is_required' => ['required', 'boolean'],
            'questions.*.options' => ['sometimes', 'array', 'max:20'],
            'questions.*.options.*.option_text' => ['nullable', 'string', 'max:1000'],
            'questions.*.options.*.position' => ['required', 'integer', 'min:1', 'max:65535', 'distinct:strict'],
            'questions.*.options.*.is_correct' => ['required', 'boolean'],
            'slug' => ['prohibited'],
            'created_by' => ['prohibited'],
            'assessment_id' => ['prohibited'],
            'version_number' => ['prohibited'],
            'status' => ['prohibited'],
            'published_at' => ['prohibited'],
            'discarded_at' => ['prohibited'],
            'lock_version' => ['prohibited'],
            'questions.*.id' => ['prohibited'],
            'questions.*.assessment_version_id' => ['prohibited'],
            'questions.*.created_at' => ['prohibited'],
            'questions.*.updated_at' => ['prohibited'],
            'questions.*.options.*.id' => ['prohibited'],
            'questions.*.options.*.question_id' => ['prohibited'],
            'questions.*.options.*.assessment_version_id' => ['prohibited'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $questions = $this->input('questions', []);
            if (! is_array($questions)) {
                return;
            }

            foreach ($questions as $index => $question) {
                if (! is_array($question)) {
                    continue;
                }

                if (($question['type'] ?? null) === QuestionType::FreeText->value
                    && ! empty($question['options'])) {
                    $validator->errors()->add(
                        "questions.{$index}.options",
                        'Free-text questions cannot contain multiple-choice options.',
                    );
                }
            }
        });
    }
}
