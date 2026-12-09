<?php

namespace App\Exceptions;

use RuntimeException;

class ReportingBusyException extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('The reporting service is busy.');
    }
}
