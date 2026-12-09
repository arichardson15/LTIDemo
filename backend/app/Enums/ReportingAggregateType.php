<?php

namespace App\Enums;

enum ReportingAggregateType: string
{
    case Assessment = 'assessment';
    case Submission = 'submission';
}
