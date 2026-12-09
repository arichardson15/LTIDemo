<?php

namespace App\Enums;

enum ReportingEventType: string
{
    case AssessmentCreated = 'assessment.created';
    case AssessmentVersionCreated = 'assessment.version_created';
    case AssessmentVersionUpdated = 'assessment.version_updated';
    case AssessmentVersionPublished = 'assessment.version_published';
    case AssessmentVersionDiscarded = 'assessment.version_discarded';
    case AssessmentArchived = 'assessment.archived';
    case AssessmentSnapshot = 'assessment.snapshot';
    case AssessmentVersionSnapshot = 'assessment_version.snapshot';
    case SubmissionStarted = 'submission.started';
    case SubmissionSubmitted = 'submission.submitted';
    case SubmissionCancelled = 'submission.cancelled';
    case GradingStarted = 'grading.started';
    case GradingAttemptFailed = 'grading.attempt_failed';
    case GradingAwaitingReview = 'grading.awaiting_review';
    case GradingCompleted = 'grading.completed';
    case GradingFailed = 'grading.failed';
    case GradingRetried = 'grading.retried';
    case GradingRecoveryDispatched = 'grading.recovery_dispatched';
    case GradingRecoveryExhausted = 'grading.recovery_exhausted';
    case ResultRevisionCreated = 'result.revision_created';
    case SubmissionSnapshot = 'submission.snapshot';
    case ResultRevisionSnapshot = 'result.revision_snapshot';
}
