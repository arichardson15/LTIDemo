<?php

namespace App\Exceptions;

use RuntimeException;

class PermanentGradingException extends RuntimeException
{
    public function __construct(public readonly string $failureCode)
    {
        parent::__construct('The grading operation could not be completed.');
    }
}
