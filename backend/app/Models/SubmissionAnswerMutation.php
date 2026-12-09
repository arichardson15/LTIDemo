<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

#[Fillable([
    'submission_id',
    'assessment_version_id',
    'question_id',
    'mutation_uuid',
    'payload_hash',
    'applied_revision',
])]
class SubmissionAnswerMutation extends Model
{
    public const UPDATED_AT = null;

    protected function casts(): array
    {
        return [
            'applied_revision' => 'integer',
            'created_at' => 'datetime',
        ];
    }
}
