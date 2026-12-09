<?php

namespace App\Exceptions;

use RuntimeException;

class AssessmentConflictException extends RuntimeException
{
    public function __construct(
        string $message,
        public readonly string $conflictCode = 'assessment_conflict',
        public readonly ?int $currentLockVersion = null,
    ) {
        parent::__construct($message);
    }
}
