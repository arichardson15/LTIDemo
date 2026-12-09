<?php

namespace App\Console\Commands;

use App\Contracts\GradingProvider;
use App\Exceptions\ReportingUnavailableException;
use App\Observability\EmfMetricEmitter;
use App\Services\GradingTransportState;
use App\Services\ReportingFreshnessService;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

class EmitObservabilitySnapshot extends Command
{
    protected $signature = 'observability:snapshot';

    protected $description = 'Emit coordinated application-wide CloudWatch EMF snapshots';

    public function handle(
        EmfMetricEmitter $metrics,
        GradingTransportState $transportState,
        ReportingFreshnessService $freshness,
        GradingProvider $gradingProvider,
    ): int {
        $environment = (string) env('APP_ENV', 'unknown');
        $service = (string) env('OBSERVABILITY_SERVICE', 'scheduler');

        try {
            $transport = $transportState->current()['transport'];
            $circuit = $gradingProvider->circuitSnapshot();
            $metrics->emit('circuit_snapshot', [
                'Environment' => $environment,
                'Service' => $service,
                'Dependency' => 'grading-service',
                'Outcome' => (string) $circuit['state'],
            ], [
                'CircuitBreakerOpen' => [
                    'unit' => 'Count',
                    'value' => $circuit['state'] === 'open' ? 1 : 0,
                ],
            ]);
            $queue = DB::table('jobs')
                ->where('queue', config('grading.queue', 'grading'));
            $pending = (clone $queue)->whereNull('reserved_at')->where('available_at', '<=', now()->timestamp)->count();
            $reserved = (clone $queue)->whereNotNull('reserved_at')->count();

            $metrics->emit('queue_snapshot', [
                'Environment' => $environment,
                'Service' => $service,
                'Transport' => $transport,
                'Outcome' => 'available',
            ], [
                'DatabaseQueuePending' => ['unit' => 'Count', 'value' => $pending],
                'DatabaseQueueReserved' => ['unit' => 'Count', 'value' => $reserved],
            ]);

            foreach ([
                'grading_dispatch_outbox' => 'GradingOutbox',
                'assessment_completion_outbox' => 'CompletionOutbox',
                'reporting_outbox' => 'ReportingOutbox',
            ] as $table => $outbox) {
                $counts = DB::table($table)
                    ->select('status')
                    ->selectRaw('COUNT(*) AS total')
                    ->groupBy('status')
                    ->pluck('total', 'status');
                $oldest = DB::table($table)
                    ->whereIn('status', ['pending', 'claimed', 'failed'])
                    ->min($table === 'reporting_outbox' ? 'occurred_at' : 'created_at');

                $metrics->emit('outbox_snapshot', [
                    'Environment' => $environment,
                    'Service' => $service,
                    'Outbox' => $outbox,
                    'Outcome' => 'available',
                ], [
                    'Pending' => ['unit' => 'Count', 'value' => (int) ($counts['pending'] ?? 0)],
                    'Claimed' => ['unit' => 'Count', 'value' => (int) ($counts['claimed'] ?? 0)],
                    'Failed' => ['unit' => 'Count', 'value' => (int) ($counts['failed'] ?? 0)],
                    'OldestAgeSeconds' => [
                        'unit' => 'Seconds',
                        'value' => $oldest === null
                            ? 0
                            : max(0, now('UTC')->diffInSeconds(Carbon::parse((string) $oldest, 'UTC'), false) * -1),
                    ],
                ]);
            }

            try {
                $reporting = $freshness->snapshot();
                $reportingMetrics = [
                    'ReportingFreshnessAvailable' => ['unit' => 'Count', 'value' => 1],
                ];
                if ($reporting['synchronization_lag_seconds'] !== null) {
                    $reportingMetrics['ReportingFreshnessAgeSeconds'] = [
                        'unit' => 'Seconds',
                        'value' => $reporting['synchronization_lag_seconds'],
                    ];
                }
                $metrics->emit('reporting_freshness', [
                    'Environment' => $environment,
                    'Service' => $service,
                    'Outcome' => $reporting['state'],
                    'Dependency' => 'sqlserver',
                ], $reportingMetrics);
            } catch (ReportingUnavailableException) {
                $metrics->emit('reporting_freshness', [
                    'Environment' => $environment,
                    'Service' => $service,
                    'Outcome' => 'unavailable',
                    'Dependency' => 'sqlserver',
                ], [
                    'ReportingFreshnessAvailable' => ['unit' => 'Count', 'value' => 0],
                ]);
            }

            $metrics->emit('collector_heartbeat', [
                'Environment' => $environment,
                'Service' => $service,
                'Outcome' => 'success',
            ], [
                'CollectorHeartbeat' => ['unit' => 'Count', 'value' => 1],
            ]);

            return self::SUCCESS;
        } catch (Throwable $exception) {
            $metrics->emit('snapshot_failure', [
                'Environment' => $environment,
                'Service' => $service,
                'Outcome' => 'failure',
            ], [
                'CollectorHeartbeat' => ['unit' => 'Count', 'value' => 0],
            ]);
            report($exception);

            return self::FAILURE;
        }
    }
}
