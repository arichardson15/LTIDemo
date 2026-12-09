<?php

namespace App\Logging;

use App\Support\CorrelationContext;
use Monolog\Level;
use Monolog\LogRecord;
use Monolog\Processor\ProcessorInterface;
use Throwable;

class StructuredLogProcessor implements ProcessorInterface
{
    private const SENSITIVE_KEYS = [
        'authorization',
        'cookie',
        'password',
        'secret',
        'token',
        'set-cookie',
        'student_response',
        'response_body',
        'grading_guide',
        'sql',
        'bindings',
    ];

    public function __invoke(LogRecord $record): LogRecord
    {
        $context = $this->sanitize($record->context);
        $context['correlation_id'] ??= CorrelationContext::current();
        $context['event'] ??= $this->eventName($record->message);
        $context['outcome'] ??= $record->level->value >= Level::Error->value
            ? 'failure'
            : 'observed';

        return $record->with(
            message: $this->safeString($record->message),
            context: $context,
        );
    }

    /**
     * @param  array<string, mixed>  $value
     * @return array<string, mixed>
     */
    private function sanitize(array $value, int $depth = 0): array
    {
        if ($depth > 4) {
            return ['redacted' => 'max_depth'];
        }

        $result = [];
        foreach ($value as $key => $item) {
            $normalizedKey = strtolower((string) $key);
            if ($this->isSensitive($normalizedKey)) {
                $result[$key] = '[REDACTED]';
            } elseif (is_array($item)) {
                $result[$key] = $this->sanitize($item, $depth + 1);
            } elseif ($item instanceof Throwable) {
                $result[$key] = ['type' => $item::class, 'message' => 'exception'];
            } elseif (is_string($item)) {
                $result[$key] = $this->safeString($item);
            } elseif (is_scalar($item) || $item === null) {
                $result[$key] = $item;
            } else {
                $result[$key] = get_debug_type($item);
            }
        }

        return $result;
    }

    private function isSensitive(string $key): bool
    {
        foreach (self::SENSITIVE_KEYS as $sensitive) {
            if ($key === $sensitive || str_contains($key, $sensitive)) {
                return true;
            }
        }

        return false;
    }

    private function safeString(string $value): string
    {
        $value = preg_replace('/[\x00-\x1F\x7F]/', ' ', $value) ?? '';

        return mb_strlen($value) > 512 ? mb_substr($value, 0, 512).'…' : $value;
    }

    private function eventName(string $message): string
    {
        $event = strtolower(preg_replace('/[^a-z0-9]+/i', '_', trim($message)) ?? 'log');

        return trim($event, '_') ?: 'log';
    }
}
