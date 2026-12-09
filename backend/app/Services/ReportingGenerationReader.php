<?php

namespace App\Services;

use App\Exceptions\ReportingUnavailableException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use PDOException;

class ReportingGenerationReader
{
    /**
     * @param  array{assessment_id?: int|null, version_id?: int|null}  $filters
     * @return array<string, int>
     */
    public function generations(array $filters): array
    {
        $scopes = isset($filters['assessment_id'])
            ? ['assessment:'.$filters['assessment_id']]
            : ['global'];
        if (isset($filters['version_id'])) {
            $scopes[] = 'version:'.$filters['version_id'];
        }

        try {
            $rows = DB::connection('reporting')->table('reporting_cache_generations')
                ->whereIn('scope_key', $scopes)
                ->pluck('generation', 'scope_key');
        } catch (PDOException $exception) {
            Log::warning('Reporting cache generation could not be read.', [
                'failure_type' => $exception::class,
                'sql_state' => (string) ($exception->errorInfo[0] ?? $exception->getCode()),
            ]);
            DB::purge('reporting');

            throw new ReportingUnavailableException;
        }

        return collect($scopes)->mapWithKeys(
            fn (string $scope): array => [$scope => (int) ($rows[$scope] ?? 0)],
        )->all();
    }
}
