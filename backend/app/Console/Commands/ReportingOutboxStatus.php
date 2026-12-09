<?php

namespace App\Console\Commands;

use App\Exceptions\ReportingUnavailableException;
use App\Services\ReportingFreshnessService;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class ReportingOutboxStatus extends Command
{
    protected $signature = 'reporting:status';

    protected $description = 'Report MySQL outbox backlog and SQL Server synchronization freshness';

    public function handle(ReportingFreshnessService $freshness): int
    {
        $mysql = DB::connection('mysql');
        $rows = $mysql->table('reporting_outbox')
            ->select('status')
            ->selectRaw('COUNT(*) AS total')
            ->groupBy('status')
            ->pluck('total', 'status');
        $oldest = $mysql->table('reporting_outbox')
            ->whereIn('status', ['pending', 'claimed', 'failed'])
            ->min('occurred_at');

        try {
            $snapshot = $freshness->snapshot();
            $lastSync = $snapshot['last_successful_sync_at'] ?? 'no successful sync recorded';
            $freshnessState = $snapshot['state'];
            $lag = $snapshot['synchronization_lag_seconds'] === null
                ? 'unknown'
                : (string) $snapshot['synchronization_lag_seconds'];
        } catch (ReportingUnavailableException) {
            $lastSync = 'unavailable';
            $freshnessState = 'unavailable';
            $lag = 'unavailable';
        }

        $oldestAge = $oldest === null
            ? 'none'
            : (string) max(0, Carbon::parse((string) $oldest, 'UTC')->diffInSeconds(now('UTC'), false));
        $this->table(['Outbox metric', 'Value'], [
            ['Pending', (int) ($rows['pending'] ?? 0)],
            ['Claimed', (int) ($rows['claimed'] ?? 0)],
            ['Processed', (int) ($rows['processed'] ?? 0)],
            ['Failed', (int) ($rows['failed'] ?? 0)],
            ['Oldest unprocessed age (seconds)', $oldestAge],
            ['Synchronization lag (seconds)', $lag],
            ['Last successful synchronization', $lastSync],
            ['Freshness state', $freshnessState],
        ]);

        return self::SUCCESS;
    }
}
