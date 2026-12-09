<?php

namespace Tests\Feature;

use App\Enums\AssessmentStatus;
use App\Enums\AssessmentVersionStatus;
use App\Enums\ReportingEventType;
use App\Models\Assessment;
use App\Models\AssessmentVersion;
use App\Models\Submission;
use App\Models\User;
use App\Services\ReportingBackfillService;
use App\Services\ReportingEventRecorder;
use App\Services\ReportingOutboxConsumer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

class ReportingOutboxTest extends TestCase
{
    use RefreshDatabase;

    public function test_reporting_events_use_atomic_aggregate_sequences_and_minimal_payloads(): void
    {
        $assessment = Assessment::factory()->create(['status' => AssessmentStatus::Published]);
        $version = AssessmentVersion::factory()->create([
            'assessment_id' => $assessment->id,
            'status' => AssessmentVersionStatus::Published,
        ]);
        $submission = Submission::factory()->create([
            'assessment_id' => $assessment->id,
            'assessment_version_id' => $version->id,
        ]);

        DB::transaction(function () use ($assessment, $version, $submission): void {
            $recorder = app(ReportingEventRecorder::class);
            $recorder->assessment(
                $assessment,
                ReportingEventType::AssessmentSnapshot,
                (int) $version->id,
            );
            $recorder->submission($submission, ReportingEventType::SubmissionStarted);
            $recorder->submission($submission, ReportingEventType::SubmissionSubmitted);
        });

        $events = DB::table('reporting_outbox')
            ->where(function ($query) use ($assessment, $submission): void {
                $query->where(function ($assessmentEvents) use ($assessment): void {
                    $assessmentEvents->where('aggregate_type', 'assessment')
                        ->where('aggregate_id', $assessment->id);
                })->orWhere(function ($submissionEvents) use ($submission): void {
                    $submissionEvents->where('aggregate_type', 'submission')
                        ->where('aggregate_id', $submission->id);
                });
            })
            ->orderBy('id')
            ->get();
        $this->assertSame([1, 2], $events->where('aggregate_type', 'submission')->pluck('aggregate_sequence')->all());
        $this->assertSame(1, (int) $events->firstWhere('aggregate_type', 'assessment')->aggregate_sequence);
        $this->assertSame(1, (int) $assessment->fresh()->reporting_sequence);
        $this->assertSame(2, (int) $submission->fresh()->reporting_sequence);

        $payload = json_decode((string) $events->firstWhere('event_type', 'submission.started')->payload, true);
        $this->assertArrayNotHasKey('student_id', $payload['submission']);
        $this->assertArrayNotHasKey('answers', $payload);
        $this->assertArrayNotHasKey('correct_answers', $payload);
    }

    public function test_source_updates_and_outbox_events_roll_back_together(): void
    {
        $assessment = Assessment::factory()->create();
        $eventCount = DB::table('reporting_outbox')->count();

        try {
            DB::transaction(function () use ($assessment): void {
                app(ReportingEventRecorder::class)->assessment(
                    $assessment,
                    ReportingEventType::AssessmentSnapshot,
                );
                throw new RuntimeException('rollback test');
            });
        } catch (RuntimeException $exception) {
            $this->assertSame('rollback test', $exception->getMessage());
        }

        $this->assertSame(0, (int) $assessment->fresh()->reporting_sequence);
        $this->assertSame($eventCount, DB::table('reporting_outbox')->count());
    }

    public function test_backfill_is_keyset_resumable_and_idempotent(): void
    {
        $assessment = Assessment::factory()->create();
        AssessmentVersion::factory()->create(['assessment_id' => $assessment->id]);
        $backfill = app(ReportingBackfillService::class);

        $first = $backfill->run('assessments', 10);
        $this->assertSame(1, $first['assessments']['processed']);
        $this->assertFalse($first['assessments']['complete']);
        $this->assertSame(2, DB::table('reporting_outbox')->where('aggregate_type', 'assessment')->count());

        $second = $backfill->run('assessments', 10);
        $this->assertTrue($second['assessments']['complete']);
        $backfill->run('assessments', 10);
        $this->assertSame(2, DB::table('reporting_outbox')->where('aggregate_type', 'assessment')->count());
    }

    public function test_reporting_retry_has_a_finite_manual_budget(): void
    {
        config(['reporting.outbox.max_manual_retries' => 1]);
        $eventId = (string) Str::uuid();
        DB::table('reporting_outbox')->insert([
            'event_id' => $eventId,
            'aggregate_type' => 'assessment',
            'aggregate_id' => 1,
            'aggregate_sequence' => 1,
            'event_type' => 'assessment.snapshot',
            'schema_version' => 1,
            'payload' => '{}',
            'occurred_at' => now('UTC'),
            'status' => 'failed',
            'attempts' => 8,
            'manual_retries' => 0,
            'available_at' => now('UTC'),
            'created_at' => now('UTC'),
            'updated_at' => now('UTC'),
        ]);

        $this->assertSame(0, Artisan::call('reporting:retry', ['event-id' => $eventId]));
        $this->assertDatabaseHas('reporting_outbox', [
            'event_id' => $eventId,
            'status' => 'pending',
            'attempts' => 0,
            'manual_retries' => 1,
        ]);
        $this->assertSame(1, Artisan::call('reporting:retry', ['event-id' => $eventId]));
    }

    public function test_stale_consumer_acknowledgement_cannot_replace_a_new_claim(): void
    {
        $eventId = (string) Str::uuid();
        $newClaim = (string) Str::uuid();
        DB::table('reporting_outbox')->insert([
            'event_id' => $eventId,
            'aggregate_type' => 'assessment',
            'aggregate_id' => 1,
            'aggregate_sequence' => 1,
            'event_type' => ReportingEventType::AssessmentSnapshot->value,
            'schema_version' => 1,
            'payload' => '{}',
            'occurred_at' => now('UTC'),
            'status' => 'claimed',
            'attempts' => 2,
            'claim_token' => $newClaim,
            'claimed_until' => now('UTC')->addMinute(),
            'available_at' => now('UTC'),
            'created_at' => now('UTC'),
            'updated_at' => now('UTC'),
        ]);
        $event = [
            'id' => (int) DB::table('reporting_outbox')->where('event_id', $eventId)->value('id'),
            'event_id' => $eventId,
            'event_type' => ReportingEventType::AssessmentSnapshot->value,
            'claim_token' => (string) Str::uuid(),
        ];
        $acknowledge = new \ReflectionMethod(ReportingOutboxConsumer::class, 'acknowledge');

        $this->assertFalse($acknowledge->invoke(app(ReportingOutboxConsumer::class), $event));
        $this->assertDatabaseHas('reporting_outbox', [
            'event_id' => $eventId,
            'status' => 'claimed',
            'claim_token' => $newClaim,
        ]);
    }

    public function test_reporting_endpoint_is_administrator_only(): void
    {
        $this->getJson('/api/admin/reports/assessments')->assertUnauthorized();

        $this->actingAs(User::factory()->student()->create(), 'web')
            ->getJson('/api/admin/reports/assessments')
            ->assertForbidden();

        $this->getJson('/api/admin/reports/result-revisions')
            ->assertForbidden();
    }

    public function test_reporting_filters_require_a_bounded_utc_range_and_assessment_scope(): void
    {
        $this->actingAs(User::factory()->administrator()->create(), 'web');

        $this->getJson('/api/admin/reports/assessments?version_id=9')
            ->assertUnprocessable();
        $this->getJson('/api/admin/reports/assessments?date_from=2025-01-01&date_to=2026-01-02')
            ->assertUnprocessable();
        $this->getJson('/api/admin/reports/result-revisions?per_page=101')
            ->assertUnprocessable();
    }

    public function test_reporting_endpoint_sanitizes_store_failures_for_administrators(): void
    {
        $this->actingAs(User::factory()->administrator()->create(), 'web');
        $host = config('database.connections.reporting.host');
        config(['database.connections.reporting.host' => 'reporting-sqlserver-unavailable']);
        DB::purge('reporting');
        try {
            $response = $this->getJson('/api/admin/reports/assessments');
        } finally {
            config(['database.connections.reporting.host' => $host]);
            DB::purge('reporting');
        }
        $response->assertStatus(503)
            ->assertJsonPath('code', 'reporting_unavailable')
            ->assertJsonPath('meta.freshness.state', 'unavailable')
            ->assertDontSee('could not find driver')
            ->assertDontSee('password');
    }
}
