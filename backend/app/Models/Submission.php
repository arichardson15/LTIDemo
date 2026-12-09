<?php

namespace App\Models;

use App\Enums\SubmissionStatus;
use Database\Factories\SubmissionFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

#[Fillable([
    'assessment_id',
    'assessment_version_id',
    'student_id',
    'attempt_number',
    'status',
    'active_student_id',
    'active_assessment_id',
    'started_at',
    'submitted_at',
    'grading_algorithm_version',
    'grading_rubric_version',
    'grading_rubric_snapshot',
    'grading_claim_token',
    'grading_claimed_at',
    'grading_last_dispatched_at',
    'grading_attempts',
    'grading_cycle_attempts',
    'grading_recovery_attempts',
    'grading_job_id',
    'grading_cycle_id',
    'grading_dispatch_id',
    'grading_dispatch_generation',
    'grading_transport',
    'grading_transport_generation',
    'grading_failure_code',
])]
class Submission extends Model
{
    /** @use HasFactory<SubmissionFactory> */
    use HasFactory;

    protected function casts(): array
    {
        return [
            'attempt_number' => 'integer',
            'status' => SubmissionStatus::class,
            'active_student_id' => 'integer',
            'active_assessment_id' => 'integer',
            'started_at' => 'datetime',
            'submitted_at' => 'datetime',
            'grading_rubric_snapshot' => 'array',
            'grading_claimed_at' => 'datetime',
            'grading_last_dispatched_at' => 'datetime',
            'grading_attempts' => 'integer',
            'grading_cycle_attempts' => 'integer',
            'grading_recovery_attempts' => 'integer',
            'grading_job_id' => 'integer',
            'grading_dispatch_generation' => 'integer',
            'grading_transport_generation' => 'integer',
            'reporting_sequence' => 'integer',
        ];
    }

    public function assessment(): BelongsTo
    {
        return $this->belongsTo(Assessment::class);
    }

    public function assessmentVersion(): BelongsTo
    {
        return $this->belongsTo(AssessmentVersion::class);
    }

    public function student(): BelongsTo
    {
        return $this->belongsTo(User::class, 'student_id');
    }

    public function answers(): HasMany
    {
        return $this->hasMany(Answer::class);
    }

    public function answerStates(): HasMany
    {
        return $this->hasMany(SubmissionAnswerState::class);
    }

    public function results(): HasMany
    {
        return $this->hasMany(Result::class);
    }

    public function latestResult(): HasOne
    {
        return $this->hasOne(Result::class)->latestOfMany('revision');
    }

    public function gradingOutcomes(): HasMany
    {
        return $this->hasMany(QuestionGradingOutcome::class);
    }
}
