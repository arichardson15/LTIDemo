<?php

namespace App\Observability;

use Throwable;

final class EmfMetricEmitter
{
    public const NAMESPACE = 'LTIDemo/Application';

    private readonly \Closure $writer;

    public function __construct(?callable $writer = null)
    {
        $this->writer = $writer === null
            ? static fn (string $line): int|false => fwrite(STDOUT, $line)
            : \Closure::fromCallable($writer);
    }

    /**
     * @param  array<string, string|int|float>  $dimensions
     * @param  array<string, array{unit: string, value: int|float}>  $metrics
     */
    public function emit(string $event, array $dimensions, array $metrics): void
    {
        try {
            $allowedDimensions = ['Environment', 'Service', 'Transport', 'Outcome', 'Dependency', 'RouteGroup', 'StatusClass', 'Outbox'];
            $dimensions = array_filter(
                $dimensions,
                fn (string $key): bool => in_array($key, $allowedDimensions, true),
                ARRAY_FILTER_USE_KEY,
            );
            $dimensions = array_map(
                fn (string|int|float $value): string|int|float => is_string($value)
                    ? substr(preg_replace('/[^a-zA-Z0-9_.:-]/', '_', $value) ?? '', 0, 64)
                    : $value,
                $dimensions,
            );
            $metricDefinitions = [];
            $values = [];
            foreach ($metrics as $name => $metric) {
                if (! is_numeric($metric['value']) || ! is_finite((float) $metric['value'])) {
                    continue;
                }
                $metricDefinitions[] = [
                    'Name' => $name,
                    'Unit' => $metric['unit'],
                ];
                $values[$name] = $metric['value'];
            }
            if ($metricDefinitions === []) {
                return;
            }

            $dimensionNames = array_keys($dimensions);
            $record = [
                '_aws' => [
                    'Timestamp' => (int) floor(microtime(true) * 1000),
                    'CloudWatchMetrics' => [[
                        'Namespace' => self::NAMESPACE,
                        'Dimensions' => [$dimensionNames],
                        'Metrics' => $metricDefinitions,
                    ]],
                ],
                'metric_event' => $event,
                ...$dimensions,
                ...$values,
            ];
            ($this->writer)(json_encode($record, JSON_THROW_ON_ERROR).PHP_EOL);
        } catch (Throwable) {
            // Observability must never affect application correctness.
        }
    }
}
