<?php

namespace App\Services;

use App\Enums\ReportingAggregateType;
use App\Enums\ReportingEventType;
use App\Models\Assessment;
use App\Models\AssessmentVersion;
use App\Models\Result;
use App\Models\Submission;
use App\Support\CorrelationContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;

class ReportingEventRecorder
{
    private const SCHEMA_VERSION = 1;

    /**
     * The caller must be in the transaction that changed the assessment aggregate.
     *
     * @param  array<string, mixed>  $details
     */
    public function assessment(
        Assessment $assessment,
        ReportingEventType $eventType,
        ?int $versionId = null,
        array $details = [],
        ?string $sourceKey = null,
    ): void {
        $this->assertTransaction();
        $locked = Assessment::query()->whereKey($assessment->id)->lockForUpdate()->firstOrFail();
        DB::table('assessments')->where('id', $locked->id)->increment('reporting_sequence');
        $locked->refresh();

        $version = $versionId === null
            ? null
            : AssessmentVersion::query()->whereKey($versionId)->firstOrFail();
        $versionData = $version === null ? null : [
            'id' => (int) $version->id,
            'assessment_id' => (int) $version->assessment_id,
            'version_number' => (int) $version->version_number,
            'title' => $version->title,
            'language_code' => $version->language_code,
            'status' => $version->status->value,
            'published_at' => $version->published_at?->toISOString(),
        ];

        $this->insert(
            ReportingAggregateType::Assessment,
            (int) $locked->id,
            (int) $locked->reporting_sequence,
            $eventType,
            [
                'assessment' => [
                    'id' => (int) $locked->id,
                    'slug' => $locked->slug,
                    'status' => $locked->status->value,
                    'sequence' => (int) $locked->reporting_sequence,
                ],
                'version' => $versionData,
                'details' => $details,
            ],
            $sourceKey,
        );
    }

    /**
     * The caller must be in the transaction that changed the submission aggregate.
     *
     * @param  array<string, mixed>  $details
     */
    public function submission(
        Submission $submission,
        ReportingEventType $eventType,
        array $details = [],
        ?Result $result = null,
        ?string $sourceKey = null,
    ): void {
        $this->assertTransaction();
        $locked = Submission::query()->whereKey($submission->id)->lockForUpdate()->firstOrFail();
        DB::table('submissions')->where('id', $locked->id)->increment('reporting_sequence');
        $locked->refresh();

        $locked->load(['assessment', 'assessmentVersion']);
        $assessment = $locked->assessment;
        $version = $locked->assessmentVersion;
        $payload = [
            'assessment' => [
                'id' => (int) $assessment->id,
                'slug' => $assessment->slug,
                'status' => $assessment->status->value,
                'sequence' => (int) $assessment->reporting_sequence,
            ],
            'version' => [
                'id' => (int) $version->id,
                'assessment_id' => (int) $version->assessment_id,
                'version_number' => (int) $version->version_number,
                'title' => $version->title,
                'language_code' => $version->language_code,
                'status' => $version->status->value,
                'published_at' => $version->published_at?->toISOString(),
                'assessment_sequence' => (int) $assessment->reporting_sequence,
            ],
            'submission' => [
                'id' => (int) $locked->id,
                'assessment_id' => (int) $locked->assessment_id,
                'assessment_version_id' => (int) $locked->assessment_version_id,
                'attempt_number' => (int) $locked->attempt_number,
                'status' => $locked->status->value,
                'started_at' => $locked->started_at?->toISOString(),
                'submitted_at' => $locked->submitted_at?->toISOString(),
                'sequence' => (int) $locked->reporting_sequence,
                'grading_failure_code' => $locked->grading_failure_code,
            ],
            'details' => $details,
        ];

        if ($result !== null) {
            $payload['result'] = [
                'id' => (int) $result->id,
                'revision' => (int) $result->revision,
                'score' => (string) $result->score,
                'max_score' => (string) $result->max_score,
                'proficiency_level' => $result->proficiency_level->value,
                'grading_method' => $result->grading_method->value,
                'grading_version' => $result->grading_version,
                'algorithm_version' => $result->algorithm_version,
                'graded_at' => $result->graded_at->toISOString(),
            ];
        }

        $this->insert(
            ReportingAggregateType::Submission,
            (int) $locked->id,
            (int) $locked->reporting_sequence,
            $eventType,
            $payload,
            $sourceKey,
        );
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function insert(
        ReportingAggregateType $aggregateType,
        int $aggregateId,
        int $sequence,
        ReportingEventType $eventType,
        array $payload,
        ?string $sourceKey,
    ): void {
        DB::table('reporting_outbox')->insert([
            'event_id' => (string) Str::uuid(),
            'aggregate_type' => $aggregateType->value,
            'aggregate_id' => $aggregateId,
            'aggregate_sequence' => $sequence,
            'event_type' => $eventType->value,
            'schema_version' => self::SCHEMA_VERSION,
            'source_key' => $sourceKey,
            'correlation_id' => CorrelationContext::current(),
            'payload' => json_encode($payload, JSON_THROW_ON_ERROR),
            'occurred_at' => now('UTC'),
            'status' => 'pending',
            'attempts' => 0,
            'available_at' => now('UTC'),
            'created_at' => now('UTC'),
            'updated_at' => now('UTC'),
        ]);
    }

    private function assertTransaction(): void
    {
        if (DB::transactionLevel() < 1) {
            throw new LogicException('Reporting events must be written in the authoritative transaction.');
        }
    }
}
