<?php

namespace App\Exceptions;

use RuntimeException;

class SubmissionConflictException extends RuntimeException
{
    /**
     * @param  array<string, mixed>|null  $currentState
     */
    public function __construct(
        string $message,
        public readonly string $conflictCode,
        public readonly ?array $currentState = null,
    ) {
        parent::__construct($message);
    }
}
