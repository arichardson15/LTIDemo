<?php

namespace App\Logging;

use Monolog\Formatter\JsonFormatter;
use Monolog\LogRecord;

class StructuredJsonFormatter extends JsonFormatter
{
    protected function normalizeRecord(LogRecord $record): array
    {
        $normalized = parent::normalizeRecord($record);
        $context = is_array($normalized['context'] ?? null) ? $normalized['context'] : [];

        foreach ([
            'event',
            'outcome',
            'correlation_id',
            'request_id',
            'duration_ms',
            'service',
            'environment',
            'version',
        ] as $field) {
            if (array_key_exists($field, $context)) {
                $normalized[$field] = $context[$field];
                unset($context[$field]);
            }
        }

        $normalized['timestamp'] = $record->datetime->setTimezone(new \DateTimeZone('UTC'))->format('c');
        $normalized['severity'] = strtolower($record->level->getName());
        $normalized['service'] ??= (string) env('OBSERVABILITY_SERVICE', 'laravel');
        $normalized['environment'] ??= (string) env('APP_ENV', 'unknown');
        $normalized['version'] ??= (string) env('APP_VERSION', 'unknown');
        $normalized['outcome'] ??= 'observed';
        $normalized['context'] = $context ?: new \stdClass;

        return $normalized;
    }
}
