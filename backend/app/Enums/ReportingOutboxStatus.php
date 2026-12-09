<?php

namespace App\Enums;

enum ReportingOutboxStatus: string
{
    case Pending = 'pending';
    case Claimed = 'claimed';
    case Processed = 'processed';
    case Failed = 'failed';
}
