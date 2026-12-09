<?php

namespace App\Models;

use App\Enums\AssessmentStatus;
use App\Enums\AssessmentVersionStatus;
use Database\Factories\AssessmentFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

#[Fillable(['created_by', 'slug', 'status'])]
class Assessment extends Model
{
    /** @use HasFactory<AssessmentFactory> */
    use HasFactory;

    protected function casts(): array
    {
        return [
            'status' => AssessmentStatus::class,
            'reporting_sequence' => 'integer',
        ];
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function versions(): HasMany
    {
        return $this->hasMany(AssessmentVersion::class);
    }

    public function latestPublishedVersion(): HasOne
    {
        return $this->hasOne(AssessmentVersion::class)->ofMany(
            ['version_number' => 'max'],
            fn ($query) => $query
                ->where('status', AssessmentVersionStatus::Published)
                ->whereNull('discarded_at'),
        );
    }

    public function activeDraftVersion(): HasOne
    {
        return $this->hasOne(AssessmentVersion::class)->ofMany(
            ['version_number' => 'max'],
            fn ($query) => $query
                ->where('status', AssessmentVersionStatus::Draft)
                ->whereNull('discarded_at'),
        );
    }

    public function submissions(): HasMany
    {
        return $this->hasMany(Submission::class);
    }
}
