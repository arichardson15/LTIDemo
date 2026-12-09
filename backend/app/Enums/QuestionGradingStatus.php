<?php

namespace App\Enums;

enum QuestionGradingStatus: string
{
    case Automated = 'automated';
    case PendingReview = 'pending_review';
    case Manual = 'manual';
}
