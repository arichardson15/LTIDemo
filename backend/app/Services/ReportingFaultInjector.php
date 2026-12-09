<?php

namespace App\Services;

use LogicException;

class ReportingFaultInjector
{
    public function afterProjectionCommit(string $eventId): void
    {
        if (! config('reporting.fault_injection.enabled')) {
            return;
        }
        if (! app()->environment(['local', 'testing'])) {
            throw new LogicException('Reporting fault injection is restricted to local and testing environments.');
        }
        if (
            config('reporting.fault_injection.point') !== 'after_sql_commit_before_ack'
            || (
                is_string(config('reporting.fault_injection.event_id'))
                && config('reporting.fault_injection.event_id') !== ''
                && ! hash_equals((string) config('reporting.fault_injection.event_id'), $eventId)
            )
        ) {
            return;
        }

        if (! function_exists('posix_kill') || ! posix_kill(getmypid(), SIGKILL)) {
            throw new LogicException('The reporting termination fault could not terminate this process.');
        }
    }
}
