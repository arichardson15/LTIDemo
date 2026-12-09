<?php

namespace App\Models;

use App\Enums\QuestionGradingStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class QuestionGradingOutcome extends Model
{
    public const UPDATED_AT = null;

    protected $guarded = ['id', 'created_at'];

    protected function casts(): array
    {
        return [
            'status' => QuestionGradingStatus::class,
            'revision' => 'integer',
            'score' => 'decimal:2',
            'max_score' => 'decimal:2',
            'is_correct' => 'boolean',
            'graded_at' => 'datetime',
        ];
    }

    public function submission(): BelongsTo
    {
        return $this->belongsTo(Submission::class);
    }

    public function question(): BelongsTo
    {
        return $this->belongsTo(Question::class);
    }

    public function grader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'graded_by');
    }
}
