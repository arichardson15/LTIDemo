<?php

namespace Database\Factories;

use App\Models\Answer;
use App\Models\Question;
use App\Models\Submission;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Answer>
 */
class AnswerFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'submission_id' => Submission::factory(),
            'assessment_version_id' => fn (array $attributes) => Submission::findOrFail($attributes['submission_id'])
                ->assessment_version_id,
            'question_id' => fn (array $attributes) => Question::factory()
                ->create(['assessment_version_id' => $attributes['assessment_version_id']])
                ->getKey(),
            'question_type' => fn (array $attributes) => Question::findOrFail($attributes['question_id'])->type->value,
            'selected_option_id' => null,
            'response_text' => fake()->sentence(),
        ];
    }
}
