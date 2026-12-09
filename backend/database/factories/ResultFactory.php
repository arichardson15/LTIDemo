<?php

namespace Database\Factories;

use App\Enums\GradingMethod;
use App\Enums\ProficiencyLevel;
use App\Models\Result;
use App\Models\Submission;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Result>
 */
class ResultFactory extends Factory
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
            'revision' => 1,
            'score' => 1.00,
            'max_score' => 1.00,
            'proficiency_level' => ProficiencyLevel::A1->value,
            'grading_method' => GradingMethod::Automated->value,
            'grading_version' => 'demo-rubric-v1',
            'graded_by' => null,
            'graded_at' => now(),
        ];
    }
}
