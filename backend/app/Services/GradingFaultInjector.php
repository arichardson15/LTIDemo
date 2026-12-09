<?php

namespace App\Services;

use App\Exceptions\PermanentGradingException;
use Illuminate\Support\Facades\DB;
use LogicException;
use RuntimeException;

class GradingFaultInjector
{
    public function trigger(
        string $point,
        int $submissionId,
        int $deliveryAttempt,
        ?int $logicalAttempt = null,
    ): void {
        if (! config('grading.fault_injection.enabled')) {
            return;
        }

        if (! app()->environment(['local', 'testing'])) {
            throw new LogicException('Grading fault injection is restricted to local and testing environments.');
        }

        if ((int) config('grading.fault_injection.submission_id') !== $submissionId) {
            return;
        }

        $configuredPoint = (string) config('grading.fault_injection.point');
        $terminationRequested = $configuredPoint === 'terminate_'.$point;
        if ($configuredPoint !== $point && ! $terminationRequested) {
            return;
        }

        if (
            in_array($point, ['after_claim', 'after_result_commit_before_ack'], true)
            && $logicalAttempt !== 1
        ) {
            return;
        }

        if (in_array($point, ['transient_failure', 'permanent_failure'], true) && $deliveryAttempt !== 1) {
            return;
        }

        if ($terminationRequested) {
            $database = (string) config('database.connections.'.DB::getDefaultConnection().'.database');
            if (
                ! in_array($database, ['ltidemo_grading_test', 'ltidemo_grading_benchmark'], true)
                || ! function_exists('posix_kill')
            ) {
                throw new LogicException('Process termination fault injection requires a disposable grading database and PCNTL/POSIX support.');
            }

            if (! posix_kill(getmypid(), SIGKILL)) {
                throw new LogicException('The worker process could not be terminated for fault injection.');
            }

            return;
        }

        if ($point === 'transient_failure') {
            throw new RuntimeException('Injected transient grading failure.');
        }

        if ($point === 'permanent_failure') {
            throw new PermanentGradingException('grading_data_invalid');
        }
    }
}
