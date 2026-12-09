<?php

namespace App\Services;

use App\Enums\ReportingEventType;
use App\Models\Assessment;
use App\Models\AssessmentVersion;
use App\Models\Result;
use App\Models\Submission;
use Illuminate\Support\Facades\DB;

class ReportingBackfillService
{
    public function __construct(
        private readonly ReportingEventRecorder $events,
    ) {}

    /**
     * @return array<string, array{processed: int, last_id: int, complete: bool}>
     */
    public function run(string $type, int $batchSize, bool $dryRun = false): array
    {
        $types = $type === 'all' ? ['assessments', 'submissions', 'results'] : [$type];
        $summary = [];

        foreach ($types as $currentType) {
            $operationKey = 'initial-backfill:'.$currentType;
            $cursor = (int) (DB::table('reporting_operation_checkpoints')
                ->where('operation_key', $operationKey)
                ->value('last_source_id') ?? 0);
            $source = match ($currentType) {
                'assessments' => DB::table('assessments'),
                'submissions' => DB::table('submissions'),
                'results' => DB::table('results'),
            };
            $ids = $source->where('id', '>', $cursor)
                ->orderBy('id')
                ->limit($batchSize)
                ->pluck('id')
                ->map(fn ($id): int => (int) $id)
                ->all();

            if ($dryRun) {
                $summary[$currentType] = [
                    'processed' => 0,
                    'last_id' => $ids === [] ? $cursor : end($ids),
                    'complete' => $ids === [],
                ];

                continue;
            }

            if ($ids === []) {
                $this->checkpoint($operationKey, $cursor, 0, 'completed');
                $summary[$currentType] = ['processed' => 0, 'last_id' => $cursor, 'complete' => true];

                continue;
            }

            $processed = 0;
            foreach ($ids as $id) {
                DB::transaction(function () use ($currentType, $id, $operationKey, &$processed): void {
                    $this->enqueueSnapshot($currentType, $id);
                    $this->checkpointLocked($operationKey, $id, 1, 'running');
                    $processed++;
                }, 3);
            }

            $summary[$currentType] = [
                'processed' => $processed,
                'last_id' => max($ids),
                'complete' => false,
            ];
        }

        return $summary;
    }

    /**
     * @param  'assessments'|'submissions'|'results'  $type
     */
    public function enqueueSnapshot(string $type, int $id, ?string $repairKey = null): void
    {
        if ($type === 'versions') {
            $version = AssessmentVersion::query()->whereKey($id)->lockForUpdate()->firstOrFail();
            $assessment = Assessment::query()
                ->whereKey($version->assessment_id)
                ->lockForUpdate()
                ->firstOrFail();
            $this->events->assessment(
                $assessment,
                ReportingEventType::AssessmentVersionSnapshot,
                (int) $version->id,
                sourceKey: $repairKey,
            );

            return;
        }

        if ($type === 'assessments') {
            $assessment = Assessment::query()->whereKey($id)->lockForUpdate()->firstOrFail();
            $versions = AssessmentVersion::query()
                ->where('assessment_id', $assessment->id)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();
            $assessmentKey = $repairKey ?? $this->snapshotKey('assessment', (int) $assessment->id, [
                'slug' => $assessment->slug,
                'status' => $assessment->status->value,
            ]);
            if (! $this->sourceKeyExists($assessmentKey)) {
                $this->events->assessment(
                    $assessment,
                    ReportingEventType::AssessmentSnapshot,
                    sourceKey: $assessmentKey,
                );
            }

            foreach ($versions as $version) {
                $versionKey = $repairKey === null
                    ? $this->snapshotKey('version', (int) $version->id, [
                        'version_number' => (int) $version->version_number,
                        'title' => $version->title,
                        'language_code' => $version->language_code,
                        'status' => $version->status->value,
                        'published_at' => $version->published_at?->toISOString(),
                    ])
                    : $repairKey.':version:'.$version->id;
                if ($this->sourceKeyExists($versionKey)) {
                    continue;
                }
                $this->events->assessment(
                    $assessment,
                    ReportingEventType::AssessmentVersionSnapshot,
                    (int) $version->id,
                    sourceKey: $versionKey,
                );
            }

            return;
        }

        if ($type === 'submissions') {
            $submission = Submission::query()->whereKey($id)->lockForUpdate()->firstOrFail();
            $sourceKey = $repairKey ?? $this->snapshotKey('submission', (int) $submission->id, [
                'assessment_id' => (int) $submission->assessment_id,
                'version_id' => (int) $submission->assessment_version_id,
                'attempt_number' => (int) $submission->attempt_number,
                'status' => $submission->status->value,
                'started_at' => $submission->started_at?->toISOString(),
                'submitted_at' => $submission->submitted_at?->toISOString(),
                'failure_code' => $submission->grading_failure_code,
            ]);
            if (! $this->sourceKeyExists($sourceKey)) {
                $this->events->submission(
                    $submission,
                    ReportingEventType::SubmissionSnapshot,
                    sourceKey: $sourceKey,
                );
            }
            $latestResult = Result::query()
                ->where('submission_id', $submission->id)
                ->orderByDesc('revision')
                ->first();
            if ($repairKey !== null && $latestResult !== null) {
                $latestKey = $repairKey.':latest-result:'.$latestResult->id;
                if (! $this->sourceKeyExists($latestKey)) {
                    $this->events->submission(
                        $submission,
                        ReportingEventType::ResultRevisionSnapshot,
                        result: $latestResult,
                        sourceKey: $latestKey,
                    );
                }
            }

            return;
        }

        $result = Result::query()->whereKey($id)->firstOrFail();
        $submission = Submission::query()
            ->whereKey($result->submission_id)
            ->lockForUpdate()
            ->firstOrFail();
        $sourceKey = $repairKey ?? "backfill:result:{$result->id}:revision:{$result->revision}";
        if (! $this->sourceKeyExists($sourceKey)) {
            $this->events->submission(
                $submission,
                ReportingEventType::ResultRevisionSnapshot,
                result: $result,
                sourceKey: $sourceKey,
            );
        }
    }

    private function sourceKeyExists(string $sourceKey): bool
    {
        return DB::table('reporting_outbox')->where('source_key', $sourceKey)->exists();
    }

    private function snapshotKey(string $type, int $id, array $state): string
    {
        return 'backfill:'.$type.':'.$id.':'.hash('sha256', json_encode($state, JSON_THROW_ON_ERROR));
    }

    private function checkpoint(string $operationKey, int $lastId, int $processed, string $status): void
    {
        DB::transaction(function () use ($operationKey, $lastId, $processed, $status): void {
            $this->checkpointLocked($operationKey, $lastId, $processed, $status);
        }, 3);
    }

    private function checkpointLocked(string $operationKey, int $lastId, int $processed, string $status): void
    {
        DB::table('reporting_operation_checkpoints')->insertOrIgnore([
            'operation_key' => $operationKey,
            'last_source_id' => 0,
            'status' => 'running',
            'processed_count' => 0,
            'updated_at' => now('UTC'),
        ]);
        $checkpoint = DB::table('reporting_operation_checkpoints')
            ->where('operation_key', $operationKey)
            ->lockForUpdate()
            ->first();
        DB::table('reporting_operation_checkpoints')
            ->where('operation_key', $operationKey)
            ->update([
                'last_source_id' => max((int) $checkpoint->last_source_id, $lastId),
                'status' => $status,
                'processed_count' => (int) $checkpoint->processed_count + $processed,
                'updated_at' => now('UTC'),
            ]);
    }
}
