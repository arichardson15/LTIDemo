<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class ReportingGenerationWriter
{
    /**
     * @param  list<string>  $scopes
     */
    public function increment(array $scopes): void
    {
        $scopes = array_values(array_unique($scopes));
        usort($scopes, function (string $left, string $right): int {
            $rank = static fn (string $scope): int => match (true) {
                $scope === 'global' => 0,
                str_starts_with($scope, 'assessment:') => 1,
                str_starts_with($scope, 'version:') => 2,
                default => 3,
            };

            return [$rank($left), $left] <=> [$rank($right), $right];
        });

        $updatedAt = now('UTC')->format('Y-m-d H:i:s.u');
        $startedAt = microtime(true);
        foreach ($scopes as $scope) {
            DB::connection('reporting_writer')->statement(
                <<<'SQL'
                    MERGE dbo.reporting_cache_generations WITH (HOLDLOCK) AS target
                    USING (SELECT CAST(? AS nvarchar(255)) AS scope_key) AS source
                    ON target.scope_key = source.scope_key
                    WHEN MATCHED THEN
                        UPDATE SET generation = target.generation + 1, updated_at = ?
                    WHEN NOT MATCHED THEN
                        INSERT (scope_key, generation, updated_at) VALUES (source.scope_key, 1, ?);
                SQL,
                [$scope, $updatedAt, $updatedAt],
            );
        }

        Log::info('Reporting cache generations advanced.', [
            'metric' => 'reporting.generation.update',
            'scope_count' => count($scopes),
            'duration_ms' => (int) round((microtime(true) - $startedAt) * 1000),
        ]);
        Log::info('Reporting cache invalidation committed with projection.', [
            'metric' => 'reporting.cache.invalidation',
            'scope_count' => count($scopes),
        ]);
    }
}
