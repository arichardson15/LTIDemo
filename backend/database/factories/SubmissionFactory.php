<?php

namespace Database\Factories;

use App\Enums\SubmissionStatus;
use App\Models\Assessment;
use App\Models\AssessmentVersion;
use App\Models\Submission;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Submission>
 */
class SubmissionFactory extends Factory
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
            'assessment_version_id' => fn (array $attributes) => AssessmentVersion::factory()
                ->create(['assessment_id' => $attributes['assessment_id']])
                ->getKey(),
            'student_id' => User::factory()->student(),
            'attempt_number' => 1,
            'status' => SubmissionStatus::InProgress->value,
            'active_student_id' => fn (array $attributes): ?int => $this->isInProgress($attributes)
                ? (int) $attributes['student_id']
                : null,
            'active_assessment_id' => fn (array $attributes): ?int => $this->isInProgress($attributes)
                ? (int) $attributes['assessment_id']
                : null,
            'started_at' => now(),
            'submitted_at' => null,
        ];
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function isInProgress(array $attributes): bool
    {
        $status = $attributes['status'] ?? SubmissionStatus::InProgress->value;

        if ($status instanceof SubmissionStatus) {
            $status = $status->value;
        }

        return $status === SubmissionStatus::InProgress->value;
    }
}
