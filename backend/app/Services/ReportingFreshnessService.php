<?php

namespace App\Services;

use App\Exceptions\ReportingUnavailableException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use PDOException;

class ReportingFreshnessService
{
    /**
     * @return array{
     *   state: string,
     *   last_successful_sync_at: ?string,
     *   pending_event_count: int,
     *   failed_event_count: int,
     *   oldest_unprocessed_event_age_seconds: ?int,
     *   expired_claim_count: int,
     *   synchronization_lag_seconds: ?int,
     *   initial_backfill_complete: bool
     * }
     */
    public function snapshot(): array
    {
        try {
            $mysql = DB::connection('mysql');
            $sqlServer = DB::connection('reporting');
            $now = now('UTC');
            $outbox = $mysql->table('reporting_outbox')
                ->whereIn('status', ['pending', 'claimed', 'failed'])
                ->selectRaw(
                    "SUM(CASE WHEN status IN ('pending', 'claimed') THEN 1 ELSE 0 END) AS pending_count,
                    SUM(CASE WHEN status = 'failed' THEN 1 ELSE 0 END) AS failed_count,
                    SUM(CASE WHEN status = 'claimed' AND claimed_until <= ? THEN 1 ELSE 0 END) AS expired_claim_count,
                    MIN(occurred_at) AS oldest_unprocessed_at",
                    [$now],
                )
                ->first();
            $lastSuccess = $sqlServer->table('reporting_processed_events')->max('processed_at');
            $backfillCount = $mysql->table('reporting_operation_checkpoints')
                ->whereIn('operation_key', [
                    'initial-backfill:assessments',
                    'initial-backfill:submissions',
                    'initial-backfill:results',
                ])
                ->where('status', 'completed')
                ->count();
        } catch (PDOException $exception) {
            Log::warning('Reporting freshness could not be read.', [
                'failure_type' => $exception::class,
                'sql_state' => (string) ($exception->errorInfo[0] ?? $exception->getCode()),
            ]);
            DB::purge('reporting');

            throw new ReportingUnavailableException;
        }

        $pending = (int) ($outbox->pending_count ?? 0);
        $failed = (int) ($outbox->failed_count ?? 0);
        $expired = (int) ($outbox->expired_claim_count ?? 0);
        $oldest = $outbox->oldest_unprocessed_at ?? null;
        $oldestAge = $oldest === null
            ? null
            : max(0, Carbon::parse((string) $oldest, 'UTC')->diffInSeconds($now, false));
        $lag = $oldestAge;
        $threshold = max(1, (int) config('reporting.freshness.delay_warning_seconds', 60));
        $backfillComplete = $backfillCount === 3;
        if ($failed > 0 || $expired > 0 || ($pending > 0 && ($oldestAge ?? 0) > $threshold)) {
            $state = 'degraded';
        } elseif ($pending > 0 || ! $backfillComplete) {
            $state = 'delayed';
        } else {
            $state = 'current';
        }

        $snapshot = [
            'state' => $state,
            'last_successful_sync_at' => $lastSuccess === null ? null : Carbon::parse((string) $lastSuccess, 'UTC')->toISOString(),
            'pending_event_count' => (int) $pending,
            'failed_event_count' => (int) $failed,
            'oldest_unprocessed_event_age_seconds' => $oldestAge,
            'expired_claim_count' => (int) $expired,
            'synchronization_lag_seconds' => $lag,
            'initial_backfill_complete' => $backfillComplete,
        ];
        Log::info('Reporting synchronization freshness measured.', [
            'metric' => 'reporting.synchronization.lag',
            'state' => $state,
            'synchronization_lag_seconds' => $lag,
            'pending_event_count' => (int) $pending,
            'failed_event_count' => (int) $failed,
        ]);

        return $snapshot;
    }
}
