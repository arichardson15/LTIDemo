<?php

namespace Database\Factories;

use App\Enums\AssessmentVersionStatus;
use App\Models\Assessment;
use App\Models\AssessmentVersion;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<AssessmentVersion>
 */
class AssessmentVersionFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'assessment_id' => Assessment::factory(),
            'version_number' => 1,
            'title' => fake()->sentence(4),
            'description' => fake()->paragraph(),
            'instructions' => fake()->paragraph(),
            'language_code' => 'en',
            'status' => AssessmentVersionStatus::Draft->value,
            'published_at' => null,
            'discarded_at' => null,
            'lock_version' => 1,
            'created_by' => User::factory()->administrator(),
        ];
    }

    public function versionNumber(int $number): static
    {
        return $this->state(fn () => ['version_number' => $number]);
    }
}
