<?php

namespace App\Http\Resources\Admin;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ReportingFreshnessResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'state' => $this->resource['state'],
            'last_successful_sync_at' => $this->resource['last_successful_sync_at'],
            'pending_event_count' => $this->resource['pending_event_count'],
            'failed_event_count' => $this->resource['failed_event_count'],
            'oldest_unprocessed_event_age_seconds' => $this->resource['oldest_unprocessed_event_age_seconds'],
            'expired_claim_count' => $this->resource['expired_claim_count'],
            'synchronization_lag_seconds' => $this->resource['synchronization_lag_seconds'],
            'initial_backfill_complete' => $this->resource['initial_backfill_complete'],
        ];
    }
}
