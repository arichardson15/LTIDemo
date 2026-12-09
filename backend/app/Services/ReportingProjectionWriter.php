<?php

namespace App\Services;

use App\Enums\ReportingEventType;
use App\Exceptions\PermanentReportingEventException;
use App\Exceptions\ReportingDependencyMissingException;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class ReportingProjectionWriter
{
    public function __construct(
        private readonly ReportingGenerationWriter $generations,
    ) {}

    /**
     * @param  array<string, mixed>  $event
     */
    public function apply(array $event): void
    {
        if (($event['schema_version'] ?? null) !== 1) {
            throw new PermanentReportingEventException('unsupported_schema_version');
        }

        $eventType = ReportingEventType::tryFrom((string) ($event['event_type'] ?? ''));
        if ($eventType === null || ! is_array($event['payload'] ?? null)) {
            throw new PermanentReportingEventException('unsupported_event_type');
        }

        $payload = $event['payload'];
        $assessment = $payload['assessment'] ?? null;
        if (! is_array($assessment)) {
            throw new PermanentReportingEventException('invalid_event_payload');
        }
        $assessmentSequence = $this->positiveInteger($assessment['sequence'] ?? null);
        $assessmentId = $this->positiveInteger($assessment['id'] ?? null);
        if ($assessmentSequence === null || $assessmentId === null) {
            throw new PermanentReportingEventException('invalid_event_payload');
        }
        $changed = $this->upsertAssessment($assessment, $assessmentSequence, (string) ($event['occurred_at'] ?? ''));

        $version = $payload['version'] ?? null;
        if (is_array($version)) {
            $changed = $this->upsertVersion($version, $assessmentSequence) || $changed;
        }

        $submission = $payload['submission'] ?? null;
        if (is_array($submission)) {
            if (
                in_array($eventType, [
                    ReportingEventType::ResultRevisionCreated,
                    ReportingEventType::ResultRevisionSnapshot,
                ], true)
                && is_array($payload['result'] ?? null)
            ) {
                $submission['completed_at'] = $payload['result']['graded_at'] ?? null;
            }
            $changed = $this->upsertSubmission(
                $submission,
                $eventType,
                $assessmentId,
                $assessmentSequence,
                $event['occurred_at'],
            ) || $changed;
        }

        if (in_array($eventType, [
            ReportingEventType::ResultRevisionCreated,
            ReportingEventType::ResultRevisionSnapshot,
        ], true)) {
            if (! is_array($submission) || ! is_array($version) || ! is_array($payload['result'] ?? null)) {
                throw new PermanentReportingEventException('invalid_event_payload');
            }
            $changed = $this->insertResultRevision(
                $payload['result'],
                (int) $submission['id'],
            ) || $changed;
        }

        $metricChanged = in_array($eventType, [
            ReportingEventType::GradingAttemptFailed,
            ReportingEventType::GradingFailed,
            ReportingEventType::GradingRecoveryExhausted,
        ], true);
        if ($changed || $metricChanged) {
            $scopes = ['global', 'assessment:'.$assessmentId];
            $versionId = $this->positiveInteger($version['id'] ?? null)
                ?? $this->positiveInteger($submission['assessment_version_id'] ?? null);
            if ($versionId !== null) {
                $scopes[] = 'version:'.$versionId;
            }
            $this->generations->increment($scopes);
        }
    }

    /**
     * @param  array<string, mixed>  $assessment
     */
    private function upsertAssessment(array $assessment, int $sequence, string $occurredAt): bool
    {
        $assessmentId = $this->positiveInteger($assessment['id'] ?? null);
        if (
            $assessmentId === null
            || ! is_string($assessment['slug'] ?? null)
            || ! in_array($assessment['status'] ?? null, ['draft', 'published', 'archived'], true)
        ) {
            throw new PermanentReportingEventException('invalid_event_payload');
        }

        $table = DB::connection('reporting_writer')->table('reporting_assessments');
        $values = [
            'slug' => $assessment['slug'],
            'status' => $assessment['status'],
            'source_sequence' => $sequence,
            'source_updated_at' => $this->dateValue($occurredAt),
        ];

        return $this->upsertByKey(
            $table,
            'assessment_id',
            $assessmentId,
            $values,
            'source_sequence',
            $sequence,
            ['slug', 'status'],
        );
    }

    /**
     * @param  array<string, mixed>  $version
     */
    private function upsertVersion(array $version, int $sequence): bool
    {
        $versionId = $this->positiveInteger($version['id'] ?? null);
        $assessmentId = $this->positiveInteger($version['assessment_id'] ?? null);
        if (
            $versionId === null
            || $assessmentId === null
            || ! is_int($version['version_number'] ?? null)
            || ! is_string($version['title'] ?? null)
            || ! is_string($version['language_code'] ?? null)
            || ! in_array($version['status'] ?? null, ['draft', 'published'], true)
        ) {
            throw new PermanentReportingEventException('invalid_event_payload');
        }

        $values = [
            'assessment_id' => $assessmentId,
            'version_number' => $version['version_number'],
            'title' => mb_substr($version['title'], 0, 255),
            'language_code' => $version['language_code'],
            'status' => $version['status'],
            'published_at' => $this->dateValue($version['published_at'] ?? null),
            'source_sequence' => $sequence,
        ];

        return $this->upsertByKey(
            DB::connection('reporting_writer')->table('reporting_assessment_versions'),
            'version_id',
            $versionId,
            $values,
            'source_sequence',
            $sequence,
            ['assessment_id', 'version_number', 'title', 'language_code', 'status', 'published_at'],
        );
    }

    /**
     * @param  array<string, mixed>  $submission
     */
    private function upsertSubmission(
        array $submission,
        ReportingEventType $eventType,
        int $assessmentId,
        int $assessmentSequence,
        string $occurredAt,
    ): bool {
        $submissionId = $this->positiveInteger($submission['id'] ?? null);
        $versionId = $this->positiveInteger($submission['assessment_version_id'] ?? null);
        $sequence = $this->positiveInteger($submission['sequence'] ?? null);
        $attempt = $this->positiveInteger($submission['attempt_number'] ?? null);
        if (
            $submissionId === null
            || $versionId === null
            || $sequence === null
            || $attempt === null
            || ! in_array($submission['status'] ?? null, [
                'in_progress', 'submitted', 'grading', 'awaiting_review',
                'graded', 'grading_failed', 'cancelled',
            ], true)
        ) {
            throw new PermanentReportingEventException('invalid_event_payload');
        }

        $values = [
            'assessment_id' => $assessmentId,
            'assessment_version_id' => $versionId,
            'attempt_number' => $attempt,
            'status' => $submission['status'],
            'started_at' => $this->dateValue($submission['started_at'] ?? null),
            'submitted_at' => $this->dateValue($submission['submitted_at'] ?? null),
            'cancelled_at' => $eventType === ReportingEventType::SubmissionCancelled
                ? $this->dateValue($occurredAt)
                : null,
            'awaiting_review_at' => $eventType === ReportingEventType::GradingAwaitingReview
                ? $this->dateValue($occurredAt)
                : null,
            'completed_at' => in_array($eventType, [
                ReportingEventType::ResultRevisionCreated,
                ReportingEventType::ResultRevisionSnapshot,
            ], true)
                ? $this->dateValue($submission['completed_at'] ?? null)
                : null,
            'grading_failure_code' => $this->safeFailureCode($submission['grading_failure_code'] ?? null),
            'source_sequence' => $sequence,
        ];

        if (! DB::connection('reporting_writer')->table('reporting_assessment_versions')
            ->where('version_id', $versionId)
            ->where('assessment_id', $assessmentId)
            ->exists()) {
            throw new ReportingDependencyMissingException;
        }

        $table = DB::connection('reporting_writer')->table('reporting_submissions');
        $existing = $table->where('submission_id', $submissionId)->first();
        if ($existing !== null && (int) $existing->source_sequence >= $sequence) {
            if ((int) $existing->source_sequence === $sequence) {
                $this->assertSameSubmissionState($existing, $values);
            }

            return false;
        }

        $reportColumns = [
            'assessment_id',
            'assessment_version_id',
            'attempt_number',
            'status',
            'started_at',
            'submitted_at',
            'cancelled_at',
            'awaiting_review_at',
            'completed_at',
            'grading_failure_code',
        ];
        if ($existing !== null) {
            $changed = $this->projectionValuesDiffer($existing, $values, $reportColumns);
            $updated = $table->where('submission_id', $submissionId)
                ->where('source_sequence', '<', $sequence)
                ->update($values);

            return $changed && $updated > 0;
        } else {
            try {
                $table->insert(['submission_id' => $submissionId, ...$values]);

                return true;
            } catch (QueryException $exception) {
                $existing = $table->where('submission_id', $submissionId)->first();
                if ($existing === null) {
                    throw $exception;
                }
                if ((int) $existing->source_sequence > $sequence) {
                    return false;
                }
                if ((int) $existing->source_sequence === $sequence) {
                    $this->assertSameSubmissionState($existing, $values);

                    return false;
                }
                $changed = $this->projectionValuesDiffer($existing, $values, $reportColumns);
                $updated = $table->where('submission_id', $submissionId)
                    ->where('source_sequence', '<', $sequence)
                    ->update($values);

                return $changed && $updated > 0;
            }
        }
    }

    /**
     * @param  array<string, mixed>  $result
     */
    private function insertResultRevision(array $result, int $submissionId): bool
    {
        $resultId = $this->positiveInteger($result['id'] ?? null);
        $revision = $this->positiveInteger($result['revision'] ?? null);
        $score = $this->decimal($result['score'] ?? null);
        $maxScore = $this->decimal($result['max_score'] ?? null);
        if (
            $resultId === null
            || $revision === null
            || $score === null
            || $maxScore === null
            || bccomp($maxScore, '0', 2) <= 0
            || bccomp($score, '0', 2) < 0
            || bccomp($score, $maxScore, 2) > 0
            || ! is_string($result['proficiency_level'] ?? null)
            || ! in_array($result['proficiency_level'], ['A1', 'A2', 'B1', 'B2', 'C1', 'C2'], true)
            || ! in_array($result['grading_method'] ?? null, ['automated', 'manual'], true)
            || ! is_string($result['grading_version'] ?? null)
            || ! is_string($result['graded_at'] ?? null)
        ) {
            throw new PermanentReportingEventException('invalid_result_revision');
        }

        $normalizedRatio = bcdiv(bcmul($score, '100', 10), $maxScore, 5);
        $roundedUnits = bcdiv(bcadd($normalizedRatio, '0.00005', 5), '0.0001', 0);
        $normalized = bcdiv($roundedUnits, '10000', 4);
        $values = [
            'submission_id' => $submissionId,
            'revision' => $revision,
            'score' => $score,
            'max_score' => $maxScore,
            'normalized_percent' => $normalized,
            'proficiency_level' => $result['proficiency_level'],
            'grading_method' => $result['grading_method'],
            'grading_version' => mb_substr($result['grading_version'], 0, 64),
            'algorithm_version' => isset($result['algorithm_version'])
                ? mb_substr((string) $result['algorithm_version'], 0, 64)
                : null,
            'graded_at' => $this->dateValue($result['graded_at']),
        ];
        if (! DB::connection('reporting_writer')->table('reporting_submissions')
            ->where('submission_id', $submissionId)
            ->exists()) {
            throw new ReportingDependencyMissingException;
        }

        $table = DB::connection('reporting_writer')->table('reporting_result_revisions');
        $existing = $table->where('result_id', $resultId)->first();
        if ($existing === null) {
            $existing = $table->where('submission_id', $submissionId)
                ->where('revision', $revision)
                ->first();
        }
        $changed = false;
        if ($existing === null) {
            try {
                $table->insert(['result_id' => $resultId, ...$values]);
                $changed = true;
            } catch (QueryException $exception) {
                $existing = $table->where('result_id', $resultId)->first()
                    ?? $table->where('submission_id', $submissionId)->where('revision', $revision)->first();
                if ($existing === null) {
                    throw $exception;
                }
            }
        }
        if ($existing !== null && (int) $existing->result_id !== $resultId) {
            throw new PermanentReportingEventException('conflicting_result_revision');
        }
        if ($existing !== null && ! $this->sameResult($existing, $resultId, $values)) {
            $table->where('result_id', $resultId)->update($values);
            $changed = true;
        }

        $latest = DB::connection('reporting_writer')->table('reporting_latest_results')
            ->where('submission_id', $submissionId)
            ->first();
        if ($latest !== null && (int) $latest->revision >= $revision) {
            return $changed;
        }

        $latestValues = [
            'result_id' => $resultId,
            'revision' => $revision,
        ];
        if ($latest === null) {
            try {
                DB::connection('reporting_writer')->table('reporting_latest_results')
                    ->insert(['submission_id' => $submissionId, ...$latestValues]);
                $changed = true;
            } catch (QueryException $exception) {
                $latest = DB::connection('reporting_writer')->table('reporting_latest_results')
                    ->where('submission_id', $submissionId)->first();
                if ($latest === null) {
                    throw $exception;
                }
            }
        }
        if ($latest !== null && (int) $latest->revision < $revision) {
            $changed = DB::connection('reporting_writer')->table('reporting_latest_results')
                ->where('submission_id', $submissionId)
                ->where('revision', '<', $revision)
                ->update($latestValues) > 0 || $changed;
        }
        DB::connection('reporting_writer')->table('reporting_submissions')
            ->where('submission_id', $submissionId)
            ->where(function ($query) use ($revision): void {
                $query->whereNull('latest_result_revision')
                    ->orWhere('latest_result_revision', '<', $revision);
            })
            ->update(['latest_result_revision' => $revision]);

        return $changed;
    }

    private function upsertByKey(
        Builder $table,
        string $key,
        int $id,
        array $values,
        string $sequenceColumn,
        int $sequence,
        array $reportColumns,
    ): bool {
        $existing = $table->where($key, $id)->first();
        if ($existing !== null) {
            if ((int) $existing->{$sequenceColumn} >= $sequence) {
                return false;
            }
            $changed = $this->projectionValuesDiffer($existing, $values, $reportColumns);
            $updated = $table->where($key, $id)->where($sequenceColumn, '<', $sequence)->update($values);

            return $changed && $updated > 0;
        }

        try {
            $table->insert([$key => $id, ...$values]);

            return true;
        } catch (QueryException $exception) {
            $existing = $table->where($key, $id)->first();
            if ($existing === null) {
                throw $exception;
            }
            if ((int) $existing->{$sequenceColumn} < $sequence) {
                $changed = $this->projectionValuesDiffer($existing, $values, $reportColumns);
                $updated = $table->where($key, $id)
                    ->where($sequenceColumn, '<', $sequence)
                    ->update($values);

                return $changed && $updated > 0;
            }

            return false;
        }
    }

    /**
     * @param  list<string>  $columns
     */
    private function projectionValuesDiffer(object $existing, array $values, array $columns): bool
    {
        foreach ($columns as $column) {
            if ((string) ($existing->{$column} ?? '') !== (string) ($values[$column] ?? '')) {
                return true;
            }
        }

        return false;
    }

    private function assertSameSubmissionState(object $existing, array $values): void
    {
        foreach (['assessment_id', 'assessment_version_id', 'attempt_number', 'status'] as $key) {
            if ((string) ($existing->{$key} ?? '') !== (string) ($values[$key] ?? '')) {
                throw new PermanentReportingEventException('conflicting_submission_snapshot');
            }
        }
    }

    private function sameResult(object $existing, int $resultId, array $values): bool
    {
        return (int) $existing->result_id === $resultId
            && (int) $existing->submission_id === (int) $values['submission_id']
            && (int) $existing->revision === (int) $values['revision']
            && bccomp((string) $existing->score, (string) $values['score'], 2) === 0
            && bccomp((string) $existing->max_score, (string) $values['max_score'], 2) === 0
            && bccomp((string) $existing->normalized_percent, (string) $values['normalized_percent'], 4) === 0
            && (string) $existing->proficiency_level === $values['proficiency_level']
            && (string) $existing->grading_method === $values['grading_method']
            && (string) $existing->grading_version === $values['grading_version']
            && (string) ($existing->algorithm_version ?? '') === (string) ($values['algorithm_version'] ?? '')
            && (string) $existing->graded_at === (string) $values['graded_at'];
    }

    private function positiveInteger(mixed $value): ?int
    {
        if ((! is_int($value) && ! (is_string($value) && ctype_digit($value))) || (int) $value < 1) {
            return null;
        }

        return (int) $value;
    }

    private function decimal(mixed $value): ?string
    {
        if (! is_string($value) && ! is_int($value)) {
            return null;
        }
        $value = (string) $value;
        if (! preg_match('/^(?:0|[1-9]\d{0,7})(?:\.\d{1,2})?$/', $value)) {
            return null;
        }

        return bcadd($value, '0', 2);
    }

    private function dateValue(?string $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        try {
            return Carbon::parse($value)->utc()->format('Y-m-d H:i:s.u');
        } catch (\Throwable) {
            throw new PermanentReportingEventException('invalid_event_timestamp');
        }
    }

    private function safeFailureCode(mixed $failureCode): ?string
    {
        if (! is_string($failureCode) || ! preg_match('/^[a-z0-9_]{1,64}$/', $failureCode)) {
            return null;
        }

        return $failureCode;
    }
}
