<?php

namespace Database\Factories;

use App\Enums\QuestionType;
use App\Models\AssessmentVersion;
use App\Models\Question;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Question>
 */
class QuestionFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'assessment_version_id' => AssessmentVersion::factory(),
            'type' => QuestionType::MultipleChoice->value,
            'prompt' => fake()->sentence(),
            'grading_guide' => fake()->paragraph(),
            'points' => 1.00,
            'position' => 1,
            'is_required' => true,
        ];
    }

    public function freeText(): static
    {
        return $this->state(fn () => [
            'type' => QuestionType::FreeText->value,
        ]);
    }
}
