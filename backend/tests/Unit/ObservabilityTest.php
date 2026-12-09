<?php

namespace Tests\Unit;

use App\Logging\StructuredJsonFormatter;
use App\Logging\StructuredLogProcessor;
use App\Observability\EmfMetricEmitter;
use App\Support\CorrelationContext;
use Monolog\Level;
use Monolog\LogRecord;
use PHPUnit\Framework\TestCase;

class ObservabilityTest extends TestCase
{
    protected function tearDown(): void
    {
        CorrelationContext::clear();
    }

    public function test_correlation_context_generates_and_clears_ids(): void
    {
        $id = CorrelationContext::getOrCreate();

        $this->assertMatchesRegularExpression(
            '/^[a-f0-9-]{36}$/',
            $id,
        );
        $this->assertSame($id, CorrelationContext::current());

        CorrelationContext::clear();

        $this->assertNull(CorrelationContext::current());
    }

    public function test_log_processor_redacts_nested_sensitive_values_and_control_characters(): void
    {
        CorrelationContext::set('550e8400-e29b-41d4-a716-446655440000');
        $record = new LogRecord(
            new \DateTimeImmutable('2026-11-30T00:00:00+00:00'),
            'test',
            Level::Warning,
            "message\ninjection",
            [
                'authorization' => 'Bearer secret',
                'nested' => [
                    'student_response' => 'sensitive answer',
                    'safe' => "ok\x00value",
                ],
            ],
        );

        $processed = (new StructuredLogProcessor)($record);
        $formatted = json_decode(
            (new StructuredJsonFormatter)->format($processed),
            true,
            flags: JSON_THROW_ON_ERROR,
        );

        $this->assertSame('[REDACTED]', $formatted['context']['authorization']);
        $this->assertSame('[REDACTED]', $formatted['context']['nested']['student_response']);
        $this->assertSame('ok value', $formatted['context']['nested']['safe']);
        $this->assertSame('550e8400-e29b-41d4-a716-446655440000', $formatted['correlation_id']);
        $this->assertSame('warning', $formatted['severity']);
        $this->assertStringNotContainsString("\n", $formatted['message']);
    }

    public function test_emf_is_standalone_and_uses_only_allowlisted_dimensions(): void
    {
        $lines = [];
        $emitter = new EmfMetricEmitter(static function (string $line) use (&$lines): int {
            $lines[] = $line;

            return strlen($line);
        });

        $emitter->emit('request', [
            'Environment' => 'testing',
            'Service' => 'api',
            'CorrelationId' => 'must-not-be-a-dimension',
            'RouteGroup' => 'api/private',
        ], [
            'RequestCount' => ['unit' => 'Count', 'value' => 1],
            'RequestDuration' => ['unit' => 'Milliseconds', 'value' => 12.5],
            'Invalid' => ['unit' => 'Count', 'value' => INF],
        ]);

        $record = json_decode($lines[0], true, flags: JSON_THROW_ON_ERROR);
        $definition = $record['_aws']['CloudWatchMetrics'][0];

        $this->assertSame(EmfMetricEmitter::NAMESPACE, $definition['Namespace']);
        $this->assertSame(['Environment', 'Service', 'RouteGroup'], $definition['Dimensions'][0]);
        $this->assertArrayNotHasKey('CorrelationId', $record);
        $this->assertArrayHasKey('RequestCount', $record);
        $this->assertArrayHasKey('RequestDuration', $record);
        $this->assertArrayNotHasKey('Invalid', $record);
    }

    public function test_emf_writer_failures_are_isolated(): void
    {
        $emitter = new EmfMetricEmitter(static function (): never {
            throw new \RuntimeException('sink unavailable');
        });

        $emitter->emit('failure-isolated', [
            'Environment' => 'testing',
            'Service' => 'test',
        ], [
            'FailureCount' => ['unit' => 'Count', 'value' => 1],
        ]);

        $this->addToAssertionCount(1);
    }
}
