<?php

namespace App\Models;

use App\Enums\AssessmentVersionStatus;
use Database\Factories\AssessmentVersionFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable([
    'assessment_id',
    'version_number',
    'title',
    'description',
    'instructions',
    'language_code',
    'status',
    'published_at',
    'created_by',
])]
class AssessmentVersion extends Model
{
    /** @use HasFactory<AssessmentVersionFactory> */
    use HasFactory;

    protected function casts(): array
    {
        return [
            'version_number' => 'integer',
            'lock_version' => 'integer',
            'status' => AssessmentVersionStatus::class,
            'published_at' => 'datetime',
            'discarded_at' => 'datetime',
        ];
    }

    public function isDiscarded(): bool
    {
        return $this->discarded_at !== null;
    }

    public function assessment(): BelongsTo
    {
        return $this->belongsTo(Assessment::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function questions(): HasMany
    {
        return $this->hasMany(Question::class)->orderBy('position');
    }

    public function submissions(): HasMany
    {
        return $this->hasMany(Submission::class);
    }
}
