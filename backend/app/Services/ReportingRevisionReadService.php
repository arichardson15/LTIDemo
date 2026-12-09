<?php

namespace App\Services;

use App\Exceptions\ReportingUnavailableException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use PDOException;

class ReportingRevisionReadService
{
    public function __construct(
        private readonly ReportingCacheService $cache,
    ) {}

    /**
     * @param  array{assessment_id: ?int, version_id: ?int, date_from: ?string, date_to: ?string, page: int, per_page: int}  $filters
     * @return array{revisions: list<array<string, mixed>>, pagination: array<string, int>, cache: array<string, mixed>}
     */
    public function resultRevisions(array $filters): array
    {
        $cacheable = $filters['page'] === 1 && (
            ($filters['date_from'] === null && $filters['date_to'] === null)
            || ($filters['date_from'] !== null && $filters['date_to'] !== null
                && Carbon::parse($filters['date_from'], 'UTC')
                    ->diffInDays(Carbon::parse($filters['date_to'], 'UTC')) <= 31)
        );
        $cached = $this->cache->remember(
            'result-revisions',
            $filters,
            fn (): array => $this->queryResultRevisions($filters),
            $cacheable,
        );

        return [
            ...$cached['data'],
            'cache' => $cached['cache'],
        ];
    }

    /**
     * @param  array{assessment_id: ?int, version_id: ?int, date_from: ?string, date_to: ?string, page: int, per_page: int}  $filters
     * @return array{revisions: list<array<string, mixed>>, pagination: array<string, int>}
     */
    private function queryResultRevisions(array $filters): array
    {
        try {
            $connection = DB::connection('reporting');
            $base = $connection->table('reporting_result_revisions as r')
                ->join('reporting_submissions as s', 's.submission_id', '=', 'r.submission_id')
                ->when(
                    $filters['assessment_id'] !== null,
                    fn ($query) => $query->where('s.assessment_id', $filters['assessment_id']),
                )
                ->when(
                    $filters['version_id'] !== null,
                    fn ($query) => $query->where('s.assessment_version_id', $filters['version_id']),
                )
                ->when(
                    $filters['date_from'] !== null,
                    fn ($query) => $query->where(
                        'r.graded_at',
                        '>=',
                        Carbon::parse($filters['date_from'], 'UTC')->startOfDay(),
                    ),
                )
                ->when(
                    $filters['date_to'] !== null,
                    fn ($query) => $query->where(
                        'r.graded_at',
                        '<',
                        Carbon::parse($filters['date_to'], 'UTC')->addDay()->startOfDay(),
                    ),
                );
            $total = (clone $base)->count('r.result_id');
            $rows = (clone $base)
                ->leftJoin('reporting_latest_results as latest', 'latest.submission_id', '=', 'r.submission_id')
                ->select([
                    'r.result_id',
                    'r.submission_id',
                    's.assessment_id',
                    's.assessment_version_id',
                    'r.revision',
                    'r.score',
                    'r.max_score',
                    'r.normalized_percent',
                    'r.proficiency_level',
                    'r.grading_method',
                    'r.grading_version',
                    'r.algorithm_version',
                    'r.graded_at',
                    'latest.result_id as latest_result_id',
                ])
                ->orderByDesc('r.graded_at')
                ->orderByDesc('r.submission_id')
                ->orderByDesc('r.revision')
                ->offset(($filters['page'] - 1) * $filters['per_page'])
                ->limit($filters['per_page'])
                ->get();

            return [
                'revisions' => $rows->map(fn (object $row): array => [
                    'result_id' => (int) $row->result_id,
                    'submission_id' => (int) $row->submission_id,
                    'assessment_id' => (int) $row->assessment_id,
                    'assessment_version_id' => (int) $row->assessment_version_id,
                    'revision' => (int) $row->revision,
                    'score' => (string) $row->score,
                    'max_score' => (string) $row->max_score,
                    'normalized_percent' => (string) $row->normalized_percent,
                    'proficiency_level' => (string) $row->proficiency_level,
                    'grading_method' => (string) $row->grading_method,
                    'grading_version' => (string) $row->grading_version,
                    'algorithm_version' => $row->algorithm_version === null
                        ? null
                        : (string) $row->algorithm_version,
                    'graded_at' => Carbon::parse((string) $row->graded_at, 'UTC')->toISOString(),
                    'is_latest' => (int) $row->latest_result_id === (int) $row->result_id,
                ])->values()->all(),
                'pagination' => [
                    'page' => $filters['page'],
                    'per_page' => $filters['per_page'],
                    'total' => (int) $total,
                    'last_page' => max(1, (int) ceil($total / $filters['per_page'])),
                ],
            ];
        } catch (PDOException $exception) {
            Log::warning('Reporting result revisions could not be read.', [
                'failure_type' => $exception::class,
                'sql_state' => (string) ($exception->errorInfo[0] ?? $exception->getCode()),
            ]);
            DB::purge('reporting');

            throw new ReportingUnavailableException;
        }
    }
}
