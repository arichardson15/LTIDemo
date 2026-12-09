<?php

namespace Tests\Feature;

use App\Contracts\GradingProvider;
use App\Exceptions\ReportingUnavailableException;
use App\Observability\EmfMetricEmitter;
use App\Services\ReportingFreshnessService;
use App\Support\CorrelationContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class ObservabilityCorrelationTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        CorrelationContext::clear();
        parent::tearDown();
    }

    public function test_missing_and_invalid_http_correlation_ids_are_replaced(): void
    {
        $missing = $this->get('/up');
        $invalid = $this->withHeader('X-Correlation-ID', 'not-a-uuid')->get('/up');

        $this->assertMatchesRegularExpression('/^[a-f0-9-]{36}$/', (string) $missing->headers->get('X-Correlation-ID'));
        $this->assertMatchesRegularExpression('/^[a-f0-9-]{36}$/', (string) $invalid->headers->get('X-Correlation-ID'));
        $this->assertNotSame(
            $missing->headers->get('X-Correlation-ID'),
            $invalid->headers->get('X-Correlation-ID'),
        );
    }

    public function test_all_observability_outboxes_have_nullable_indexable_correlation_columns(): void
    {
        foreach ([
            'grading_dispatch_outbox',
            'assessment_completion_outbox',
            'reporting_outbox',
        ] as $table) {
            $this->assertTrue(Schema::hasColumn($table, 'correlation_id'));
            $column = collect(Schema::getColumns($table))
                ->firstWhere('name', 'correlation_id');
            $this->assertNotNull($column);
            $this->assertTrue($column['nullable']);
            $this->assertTrue(Schema::hasIndex($table, ['correlation_id']));
        }
    }

    public function test_snapshot_emits_zero_empty_backlogs_and_a_success_heartbeat(): void
    {
        $records = [];
        $this->app->instance(
            EmfMetricEmitter::class,
            new EmfMetricEmitter(static function (string $line) use (&$records): int {
                $records[] = json_decode($line, true, flags: JSON_THROW_ON_ERROR);

                return strlen($line);
            }),
        );
        $this->mock(GradingProvider::class)
            ->shouldReceive('circuitSnapshot')
            ->once()
            ->andReturn(['state' => 'closed']);
        $this->mock(ReportingFreshnessService::class)
            ->shouldReceive('snapshot')
            ->once()
            ->andReturn([
                'state' => 'current',
                'synchronization_lag_seconds' => null,
            ]);

        $this->assertSame(0, Artisan::call('observability:snapshot'));

        $heartbeat = collect($records)->firstWhere('CollectorHeartbeat', 1);
        $queue = collect($records)->firstWhere('metric_event', 'queue_snapshot');
        $outbox = collect($records)->firstWhere('Outbox', 'GradingOutbox');

        $this->assertSame(1, $heartbeat['CollectorHeartbeat']);
        $this->assertSame(0, $queue['DatabaseQueueReserved']);
        $this->assertSame(0, $outbox['Pending']);
        $this->assertArrayNotHasKey('ReportingFreshnessAgeSeconds', collect($records)->firstWhere('ReportingFreshnessAvailable', 1));
    }

    public function test_snapshot_marks_reporting_freshness_unavailable_without_zero_lag(): void
    {
        $records = [];
        $this->app->instance(
            EmfMetricEmitter::class,
            new EmfMetricEmitter(static function (string $line) use (&$records): int {
                $records[] = json_decode($line, true, flags: JSON_THROW_ON_ERROR);

                return strlen($line);
            }),
        );
        $this->mock(GradingProvider::class)
            ->shouldReceive('circuitSnapshot')
            ->once()
            ->andReturn(['state' => 'closed']);
        $this->mock(ReportingFreshnessService::class)
            ->shouldReceive('snapshot')
            ->once()
            ->andThrow(new ReportingUnavailableException);

        $this->assertSame(0, Artisan::call('observability:snapshot'));

        $unavailable = collect($records)
            ->filter(fn (array $record): bool => ($record['metric_event'] ?? null) === 'reporting_freshness')
            ->first();
        $this->assertSame('unavailable', $unavailable['Outcome']);
        $this->assertArrayNotHasKey('ReportingFreshnessAgeSeconds', $unavailable);
    }
}
