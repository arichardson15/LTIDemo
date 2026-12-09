<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

class ReportingReconciliationService
{
    public function __construct(
        private readonly ReportingBackfillService $backfill,
    ) {}

    /**
     * @return array{
     *   type: string,
     *   run_id: string,
     *   missing: list<int>,
     *   inconsistent: list<int>,
     *   unexpected: list<int>,
     *   repaired: int,
     *   next_after_id: int,
     *   has_more: bool
     * }
     */
    public function inspect(
        string $type,
        int $afterId,
        int $limit,
        bool $repair,
        string $runId,
    ): array {
        [$sourceTable, $projectionTable, $key] = $this->tables($type);
        $sourceIds = DB::connection('mysql')->table($sourceTable)
            ->where('id', '>', $afterId)
            ->orderBy('id')
            ->limit($limit + 1)
            ->pluck('id')
            ->map(fn ($id): int => (int) $id)
            ->all();
        $projectionIds = DB::connection('reporting')->table($projectionTable)
            ->where($key, '>', $afterId)
            ->orderBy($key)
            ->limit($limit + 1)
            ->pluck($key)
            ->map(fn ($id): int => (int) $id)
            ->all();
        $allIds = array_values(array_unique([...$sourceIds, ...$projectionIds]));
        sort($allIds);
        $hasMore = count($allIds) > $limit;
        $ids = array_slice($allIds, 0, $limit);
        $missing = [];
        $inconsistent = [];
        $unexpected = [];
        $repaired = 0;

        foreach ($ids as $id) {
            $source = DB::connection('mysql')->table($sourceTable)->where('id', $id)->first();
            $projection = DB::connection('reporting')->table($projectionTable)->where($key, $id)->first();
            if ($source === null) {
                if ($projection !== null) {
                    $unexpected[] = $id;
                }

                continue;
            }

            if ($projection === null) {
                $missing[] = $id;
            } elseif (! $this->matches($type, $source, $projection)) {
                $inconsistent[] = $id;
            } else {
                continue;
            }

            if ($repair) {
                $repairKey = $this->repairKey($type, $id, $source, $runId);
                DB::transaction(function () use ($type, $id, $repairKey): void {
                    $this->backfill->enqueueSnapshot($type, $id, $repairKey);
                }, 3);
                $repaired++;
            }
        }

        return [
            'type' => $type,
            'run_id' => $runId,
            'missing' => $missing,
            'inconsistent' => $inconsistent,
            'unexpected' => $unexpected,
            'repaired' => $repaired,
            'next_after_id' => $ids === [] ? $afterId : max($ids),
            'has_more' => $hasMore,
        ];
    }

    /**
     * @return array{string, string, string}
     */
    private function tables(string $type): array
    {
        return match ($type) {
            'assessments' => ['assessments', 'reporting_assessments', 'assessment_id'],
            'versions' => ['assessment_versions', 'reporting_assessment_versions', 'version_id'],
            'submissions' => ['submissions', 'reporting_submissions', 'submission_id'],
            'results' => ['results', 'reporting_result_revisions', 'result_id'],
            default => throw new \InvalidArgumentException('Unsupported reporting reconciliation type.'),
        };
    }

    private function matches(string $type, object $source, object $projection): bool
    {
        return match ($type) {
            'assessments' => (string) $source->slug === (string) $projection->slug
                && (string) $source->status === (string) $projection->status,
            'versions' => (int) $source->assessment_id === (int) $projection->assessment_id
                && (int) $source->version_number === (int) $projection->version_number
                && (string) $source->title === (string) $projection->title
                && (string) $source->language_code === (string) $projection->language_code
                && (string) $source->status === (string) $projection->status,
            'submissions' => (int) $source->assessment_id === (int) $projection->assessment_id
                && (int) $source->assessment_version_id === (int) $projection->assessment_version_id
                && (int) $source->attempt_number === (int) $projection->attempt_number
                && (string) $source->status === (string) $projection->status
                && (int) ($projection->latest_result_revision ?? 0) === (int) (
                    DB::connection('mysql')->table('results')
                        ->where('submission_id', $source->id)
                        ->max('revision') ?? 0
                ),
            'results' => (int) $source->submission_id === (int) $projection->submission_id
                && (int) $source->revision === (int) $projection->revision
                && bccomp((string) $source->score, (string) $projection->score, 2) === 0
                && bccomp((string) $source->max_score, (string) $projection->max_score, 2) === 0
                && (string) $source->proficiency_level === (string) $projection->proficiency_level,
            default => false,
        };
    }

    private function repairKey(string $type, int $id, object $source, string $runId): string
    {
        $state = match ($type) {
            'assessments' => [$source->slug, $source->status],
            'versions' => [
                $source->assessment_id,
                $source->version_number,
                $source->title,
                $source->language_code,
                $source->status,
                $source->published_at,
            ],
            'submissions' => [
                $source->assessment_id,
                $source->assessment_version_id,
                $source->attempt_number,
                $source->status,
                $source->started_at,
                $source->submitted_at,
                $source->grading_failure_code,
            ],
            'results' => [
                $source->submission_id,
                $source->revision,
                $source->score,
                $source->max_score,
                $source->proficiency_level,
                $source->grading_method,
                $source->grading_version,
                $source->algorithm_version,
                $source->graded_at,
            ],
        };

        return "reconcile:{$runId}:{$type}:{$id}:".hash('sha256', json_encode($state, JSON_THROW_ON_ERROR));
    }
}
