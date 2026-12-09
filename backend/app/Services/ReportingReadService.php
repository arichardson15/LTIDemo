<?php

namespace App\Services;

use App\Exceptions\ReportingUnavailableException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use PDOException;

class ReportingReadService
{
    public function __construct(
        private readonly ReportingFreshnessService $freshness,
        private readonly ReportingCacheService $cache,
    ) {}

    /**
     * @return array{assessments: list<array<string, mixed>>, pagination: array<string, int>, freshness: array<string, mixed>, cache: array<string, mixed>}
     */
    public function assessmentSummary(
        int $page,
        int $perPage,
        ?int $assessmentId = null,
        ?int $versionId = null,
        ?string $dateFrom = null,
        ?string $dateTo = null,
    ): array {
        if ($page < 1 || $perPage < 1 || $perPage > 100) {
            throw ValidationException::withMessages([
                'pagination' => ['Page must be positive and per_page must be from 1 to 100.'],
            ]);
        }
        if (($assessmentId !== null && $assessmentId < 1) || ($versionId !== null && $versionId < 1)) {
            throw ValidationException::withMessages([
                'assessment_id' => ['Assessment and version identifiers must be positive.'],
            ]);
        }
        if ($versionId !== null && $assessmentId === null) {
            throw ValidationException::withMessages([
                'assessment_id' => ['An assessment_id is required when filtering by version_id.'],
            ]);
        }
        if ($dateFrom !== null && $dateTo !== null) {
            $from = Carbon::createFromFormat('!Y-m-d', $dateFrom, 'UTC');
            $to = Carbon::createFromFormat('!Y-m-d', $dateTo, 'UTC');
            $rangeLimit = max(1, (int) config('reporting.cache.date_range_limit_days', 366));
            if ($from === false || $to === false || $from->gt($to) || $from->diffInDays($to) >= $rangeLimit) {
                throw ValidationException::withMessages([
                    'date_range' => ['Dates must be ordered and cover no more than '.$rangeLimit.' days.'],
                ]);
            }
        }

        $filters = [
            'assessment_id' => $assessmentId,
            'version_id' => $versionId,
            'date_from' => $dateFrom,
            'date_to' => $dateTo,
            'page' => $page,
            'per_page' => $perPage,
        ];
        $cacheable = $page === 1 && (
            ($dateFrom === null && $dateTo === null)
            || ($dateFrom !== null && $dateTo !== null
                && Carbon::parse($dateFrom, 'UTC')->diffInDays(Carbon::parse($dateTo, 'UTC')) <= 31)
        );
        $cached = $this->cache->remember(
            'assessment-summary',
            $filters,
            fn (): array => $this->queryAssessmentSummary(
                $page,
                $perPage,
                $assessmentId,
                $versionId,
                $dateFrom,
                $dateTo,
            ),
            $cacheable,
        );
        $summary = $cached['data'];
        $summary['freshness'] = $this->freshness->snapshot();
        $summary['cache'] = $cached['cache'];

        return $summary;
    }

    /**
     * @return array{assessments: list<array<string, mixed>>, pagination: array<string, int>}
     */
    private function queryAssessmentSummary(
        int $page,
        int $perPage,
        ?int $assessmentId,
        ?int $versionId,
        ?string $dateFrom,
        ?string $dateTo,
    ): array {

        try {
            $sql = DB::connection('reporting');
            $base = $sql->table('reporting_assessments as a')
                ->leftJoin('reporting_assessment_versions as v', 'v.assessment_id', '=', 'a.assessment_id')
                ->leftJoin('reporting_submissions as s', function ($join) use ($dateFrom, $dateTo): void {
                    $join->on('s.assessment_id', '=', 'a.assessment_id')
                        ->on('s.assessment_version_id', '=', 'v.version_id');
                    if ($dateFrom !== null) {
                        $join->where('s.started_at', '>=', Carbon::parse($dateFrom, 'UTC')->startOfDay());
                    }
                    if ($dateTo !== null) {
                        $join->where('s.started_at', '<', Carbon::parse($dateTo, 'UTC')->addDay()->startOfDay());
                    }
                })
                ->leftJoin('reporting_latest_results as latest', 'latest.submission_id', '=', 's.submission_id')
                ->leftJoin('reporting_result_revisions as r', function ($join): void {
                    $join->on('r.submission_id', '=', 'latest.submission_id')
                        ->on('r.result_id', '=', 'latest.result_id');
                });
            if ($assessmentId !== null) {
                $base->where('a.assessment_id', $assessmentId);
            }
            if ($versionId !== null) {
                $base->where('v.version_id', $versionId);
            }

            $versionCount = $sql->table('reporting_assessment_versions as v')
                ->join('reporting_assessments as a', 'a.assessment_id', '=', 'v.assessment_id')
                ->when($assessmentId !== null, fn ($query) => $query->where('a.assessment_id', $assessmentId))
                ->when($versionId !== null, fn ($query) => $query->where('v.version_id', $versionId))
                ->count();
            $unversionedCount = $versionId === null
                ? $sql->table('reporting_assessments as a')
                    ->whereNotExists(function ($query): void {
                        $query->selectRaw('1')
                            ->from('reporting_assessment_versions as v')
                            ->whereColumn('v.assessment_id', 'a.assessment_id');
                    })
                    ->when($assessmentId !== null, fn ($query) => $query->where('a.assessment_id', $assessmentId))
                    ->count()
                : 0;
            $total = $versionCount + $unversionedCount;

            $failedAttempts = $sql->table('reporting_processed_events')
                ->select('aggregate_id')
                ->selectRaw('COUNT(*) AS failed_attempts')
                ->where('aggregate_type', 'submission')
                ->whereIn('event_type', ['grading.attempt_failed', 'grading.failed', 'grading.recovery_exhausted'])
                ->groupBy('aggregate_id');
            $rows = (clone $base)
                ->leftJoinSub($failedAttempts, 'failures', 'failures.aggregate_id', '=', 's.submission_id')
                ->select([
                    'a.assessment_id',
                    'a.slug',
                    'a.status as assessment_status',
                    'v.version_id',
                    'v.version_number',
                    'v.title as version_title',
                    'v.language_code',
                ])
                ->selectRaw('COUNT(s.submission_id) AS started_attempts')
                ->selectRaw('SUM(CASE WHEN s.submitted_at IS NOT NULL THEN 1 ELSE 0 END) AS submitted_attempts')
                ->selectRaw("SUM(CASE WHEN s.status = 'cancelled' THEN 1 ELSE 0 END) AS cancelled_attempts")
                ->selectRaw("SUM(CASE WHEN s.status = 'awaiting_review' THEN 1 ELSE 0 END) AS awaiting_manual_review")
                ->selectRaw("SUM(CASE WHEN s.status = 'graded' THEN 1 ELSE 0 END) AS successfully_graded_attempts")
                ->selectRaw("SUM(CASE WHEN s.status = 'grading_failed' THEN 1 ELSE 0 END) AS currently_failed_attempts")
                ->selectRaw('SUM(COALESCE(failures.failed_attempts, 0)) AS failed_grading_attempts')
                ->selectRaw('AVG(CASE WHEN s.status = \'graded\' THEN CAST(r.normalized_percent AS decimal(19,4)) END) AS average_normalized_score')
                ->selectRaw('AVG(CASE WHEN s.status = \'graded\' AND s.submitted_at IS NOT NULL THEN CAST(DATEDIFF_BIG(MICROSECOND, s.submitted_at, r.graded_at) AS decimal(22,6)) / CAST(1000000 AS decimal(22,6)) END) AS average_grading_turnaround_seconds')
                ->groupBy(
                    'a.assessment_id',
                    'a.slug',
                    'a.status',
                    'v.version_id',
                    'v.version_number',
                    'v.title',
                    'v.language_code',
                )
                ->orderBy('a.assessment_id')
                ->orderBy('v.version_number')
                ->offset(($page - 1) * $perPage)
                ->limit($perPage)
                ->get();

            $versionIds = $rows->pluck('version_id')->filter()->map(fn ($id): int => (int) $id)->all();
            $distributions = $versionIds === []
                ? collect()
                : $sql->table('reporting_submissions as s')
                    ->join('reporting_latest_results as latest', 'latest.submission_id', '=', 's.submission_id')
                    ->join('reporting_result_revisions as r', function ($join): void {
                        $join->on('r.submission_id', '=', 'latest.submission_id')
                            ->on('r.result_id', '=', 'latest.result_id');
                    })
                    ->whereIn('s.assessment_version_id', $versionIds)
                    ->where('s.status', 'graded')
                    ->when($dateFrom !== null, fn ($query) => $query->where(
                        's.started_at',
                        '>=',
                        Carbon::parse($dateFrom, 'UTC')->startOfDay(),
                    ))
                    ->when($dateTo !== null, fn ($query) => $query->where(
                        's.started_at',
                        '<',
                        Carbon::parse($dateTo, 'UTC')->addDay()->startOfDay(),
                    ))
                    ->select('s.assessment_version_id', 'r.proficiency_level')
                    ->selectRaw('COUNT(*) AS total')
                    ->groupBy('s.assessment_version_id', 'r.proficiency_level')
                    ->get()
                    ->groupBy('assessment_version_id');

            $assessments = $rows->map(function (object $row) use ($distributions): array {
                $started = (int) $row->started_attempts;
                $submitted = (int) $row->submitted_attempts;
                $graded = (int) $row->successfully_graded_attempts;
                $completionRate = $submitted === 0
                    ? null
                    : bcdiv(bcmul((string) $graded, '100', 4), (string) $submitted, 2);
                $proficiency = [];
                foreach ($distributions->get((string) $row->version_id, collect()) as $distribution) {
                    $proficiency[(string) $distribution->proficiency_level] = (int) $distribution->total;
                }

                return [
                    'assessment_id' => (int) $row->assessment_id,
                    'assessment_slug' => (string) $row->slug,
                    'assessment_status' => (string) $row->assessment_status,
                    'assessment_version_id' => $row->version_id === null ? null : (int) $row->version_id,
                    'version_number' => $row->version_number === null ? null : (int) $row->version_number,
                    'version_title' => $row->version_title,
                    'language_code' => $row->language_code,
                    'started_attempts' => $started,
                    'submitted_attempts' => $submitted,
                    'cancelled_attempts' => (int) $row->cancelled_attempts,
                    'awaiting_manual_review' => (int) $row->awaiting_manual_review,
                    'successfully_graded_attempts' => $graded,
                    'currently_failed_attempts' => (int) $row->currently_failed_attempts,
                    'failed_grading_attempts' => (int) $row->failed_grading_attempts,
                    'completion_rate_percent' => $completionRate,
                    'average_normalized_score_percent' => $row->average_normalized_score === null
                        ? null
                        : bcadd((string) $row->average_normalized_score, '0', 4),
                    'average_grading_turnaround_seconds' => $row->average_grading_turnaround_seconds === null
                        ? null
                        : bcadd((string) $row->average_grading_turnaround_seconds, '0', 6),
                    'proficiency_distribution' => $proficiency,
                ];
            })->values()->all();

            return [
                'assessments' => $assessments,
                'pagination' => [
                    'page' => $page,
                    'per_page' => $perPage,
                    'total' => (int) $total,
                    'last_page' => max(1, (int) ceil($total / $perPage)),
                ],
            ];
        } catch (PDOException $exception) {
            Log::warning('Reporting assessment summary could not be read.', [
                'failure_type' => $exception::class,
                'sql_state' => (string) ($exception->errorInfo[0] ?? $exception->getCode()),
            ]);
            DB::purge('reporting');

            throw new ReportingUnavailableException;
        }
    }
}
