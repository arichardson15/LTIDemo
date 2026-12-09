<?php

namespace App\Exceptions;

use RuntimeException;

class ReportingDependencyMissingException extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('A reporting projection dependency is not available.');
    }
}
