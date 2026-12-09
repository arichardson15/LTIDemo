<?php

namespace App\Models;

use App\Enums\GradingMethod;
use App\Enums\ProficiencyLevel;
use Database\Factories\ResultFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'submission_id',
    'revision',
    'score',
    'max_score',
    'proficiency_level',
    'grading_method',
    'grading_version',
    'algorithm_version',
    'rubric_definition',
    'graded_by',
    'graded_at',
])]
class Result extends Model
{
    public const UPDATED_AT = null;

    /** @use HasFactory<ResultFactory> */
    use HasFactory;

    protected function casts(): array
    {
        return [
            'revision' => 'integer',
            'score' => 'decimal:2',
            'max_score' => 'decimal:2',
            'proficiency_level' => ProficiencyLevel::class,
            'grading_method' => GradingMethod::class,
            'graded_at' => 'datetime',
            'rubric_definition' => 'array',
        ];
    }

    public function submission(): BelongsTo
    {
        return $this->belongsTo(Submission::class);
    }

    public function grader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'graded_by');
    }
}
