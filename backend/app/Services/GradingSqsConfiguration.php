<?php

namespace App\Services;

use LogicException;

class GradingSqsConfiguration
{
    public function assertSafe(): void
    {
        $endpoint = config('queue.connections.grading_sqs.endpoint');
        if (app()->environment(['local', 'testing'])) {
            $parts = is_string($endpoint) ? parse_url($endpoint) : false;
            $host = is_array($parts) ? ($parts['host'] ?? null) : null;
            if (
                ! is_array($parts)
                || ($parts['scheme'] ?? null) !== 'http'
                || ! in_array($host, ['elasticmq', 'localstack', 'localhost', '127.0.0.1'], true)
            ) {
                throw new LogicException('Local SQS use requires an explicit local emulator endpoint.');
            }

            if (
                ! in_array((string) config('queue.connections.grading_sqs.key'), ['test', 'local'], true)
                || ! in_array((string) config('queue.connections.grading_sqs.secret'), ['test', 'local'], true)
            ) {
                throw new LogicException('Local SQS use requires the dedicated fake emulator credentials.');
            }

            return;
        }

        if (
            ($endpoint !== null && $endpoint !== '')
            || config('queue.connections.grading_sqs.key') !== null
            || config('queue.connections.grading_sqs.secret') !== null
        ) {
            throw new LogicException(
                'Production SQS clients must use the AWS endpoint and temporary workload credentials, not local endpoint overrides or static connection keys.',
            );
        }
    }
}
