<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

class GradingDispatchOutboxState
{
    public function isCurrent(
        int $submissionId,
        string $dispatchId,
        string $cycleId,
        int $transportGeneration,
    ): bool {
        return DB::table('grading_dispatch_outbox')
            ->where('dispatch_id', $dispatchId)
            ->where('submission_id', $submissionId)
            ->where('grading_cycle_id', $cycleId)
            ->where('transport_generation', $transportGeneration)
            ->exists();
    }

    public function markProcessed(
        int $submissionId,
        ?string $dispatchId,
        ?string $cycleId,
        ?string $failureCode = null,
    ): void {
        if ($dispatchId === null || $cycleId === null) {
            return;
        }

        DB::table('grading_dispatch_outbox')
            ->where('submission_id', $submissionId)
            ->where('dispatch_id', $dispatchId)
            ->where('grading_cycle_id', $cycleId)
            ->whereIn('status', ['pending', 'claimed', 'published', 'failed'])
            ->update([
                'status' => 'processed',
                'claim_token' => null,
                'claimed_until' => null,
                'processed_at' => now('UTC'),
                'last_failure_code' => $failureCode,
                'updated_at' => now('UTC'),
            ]);
    }
}
