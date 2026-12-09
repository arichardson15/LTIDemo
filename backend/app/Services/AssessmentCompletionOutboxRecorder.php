<?php

namespace App\Services;

use App\Enums\SubmissionStatus;
use App\Models\Result;
use App\Models\Submission;
use App\Support\CorrelationContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;

class AssessmentCompletionOutboxRecorder
{
    private const SCHEMA_VERSION = 1;

    public function record(Submission $submission, Result $result, string $completionType): void
    {
        if (! config('grading.completion_events.enabled', false)) {
            return;
        }

        if (DB::transactionLevel() < 1 || $submission->status !== SubmissionStatus::Graded) {
            throw new LogicException('Completion events require a committed grading completion transition.');
        }
        if (! in_array($completionType, ['automated', 'manual_review'], true)) {
            throw new LogicException('The completion event type is unsupported.');
        }

        $eventId = (string) Str::uuid();
        $completedAt = now('UTC');
        $payload = [
            'event_id' => $eventId,
            'event_type' => 'assessment.completed',
            'schema_version' => self::SCHEMA_VERSION,
            'completion_type' => $completionType,
            'submission_id' => (int) $submission->id,
            'assessment_id' => (int) $submission->assessment_id,
            'assessment_version_id' => (int) $submission->assessment_version_id,
            'result_revision' => (int) $result->revision,
            'completed_at' => $completedAt->toISOString(),
        ];

        DB::table('assessment_completion_outbox')->insert([
            'event_id' => $eventId,
            'submission_id' => (int) $submission->id,
            'assessment_id' => (int) $submission->assessment_id,
            'assessment_version_id' => (int) $submission->assessment_version_id,
            'result_revision' => (int) $result->revision,
            'event_type' => 'assessment.completed',
            'schema_version' => self::SCHEMA_VERSION,
            'completion_key' => 'assessment.completed:'.$submission->id,
            'correlation_id' => CorrelationContext::current(),
            'payload' => json_encode($payload, JSON_THROW_ON_ERROR),
            'status' => 'pending',
            'attempts' => 0,
            'retry_attempts' => 0,
            'manual_retries' => 0,
            'available_at' => $completedAt,
            'created_at' => $completedAt,
            'updated_at' => $completedAt,
        ]);
    }
}
