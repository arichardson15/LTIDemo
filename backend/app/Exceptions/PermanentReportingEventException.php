<?php

namespace App\Exceptions;

use RuntimeException;

class PermanentReportingEventException extends RuntimeException
{
    public function __construct(public readonly string $failureCode)
    {
        parent::__construct($failureCode);
    }
}
