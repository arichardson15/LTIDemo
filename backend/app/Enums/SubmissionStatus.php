<?php

namespace App\Enums;

enum SubmissionStatus: string
{
    case InProgress = 'in_progress';
    case Submitted = 'submitted';
    case Grading = 'grading';
    case AwaitingReview = 'awaiting_review';
    case Graded = 'graded';
    case GradingFailed = 'grading_failed';
    case Cancelled = 'cancelled';
}
