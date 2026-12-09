<?php

namespace App\Http\Requests\Student;

use App\Models\Assessment;
use App\Rules\Bcp47LanguageCode;
use Illuminate\Foundation\Http\FormRequest;

class IndexAssessmentsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('discover', Assessment::class) ?? false;
    }

    /**
     * @return array<string, array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'search' => ['nullable', 'string', 'max:120'],
            'language_code' => ['nullable', 'string', new Bcp47LanguageCode],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:50'],
        ];
    }
}
