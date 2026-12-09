<?php

namespace App\Exceptions;

use RuntimeException;

class ReportingUnavailableException extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('The reporting store is temporarily unavailable.');
    }
}
