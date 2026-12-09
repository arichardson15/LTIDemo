<?php

namespace Tests\Feature;

use App\Enums\AssessmentStatus;
use App\Enums\AssessmentVersionStatus;
use App\Enums\GradingMethod;
use App\Enums\ProficiencyLevel;
use App\Enums\ReportingEventType;
use App\Enums\SubmissionStatus;
use App\Models\Assessment;
use App\Models\AssessmentVersion;
use App\Models\Result;
use App\Models\Submission;
use App\Models\User;
use App\Services\ReportingBackfillService;
use App\Services\ReportingEventRecorder;
use App\Services\ReportingFreshnessService;
use App\Services\ReportingGenerationReader;
use App\Services\ReportingOutboxConsumer;
use App\Services\ReportingReadService;
use App\Services\ReportingReconciliationService;
use App\Services\ReportingRevisionReadService;
use App\Services\StudentAssessmentService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\Process\Exception\ProcessSignaledException;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class ReportingSqlServerIntegrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_duplicate_reporting_delivery_does_not_advance_generations(): void
    {
        $this->requireIntegrationStack();
        $assessment = $this->newAssessment();
        $version = $this->newVersion(['assessment_id' => $assessment->id]);
        DB::transaction(function () use ($assessment, $version): void {
            app(ReportingEventRecorder::class)->assessment(
                $assessment,
                ReportingEventType::AssessmentSnapshot,
                (int) $version->id,
            );
        });
        $event = DB::table('reporting_outbox')
            ->where('aggregate_type', 'assessment')
            ->where('aggregate_id', $assessment->id)
            ->first();
        $this->assertNotNull($event);

        $consumer = app(ReportingOutboxConsumer::class);
        $this->assertSame(1, $consumer->processBatch(1)['processed']);
        $reader = app(ReportingGenerationReader::class);
        $filters = ['assessment_id' => (int) $assessment->id, 'version_id' => (int) $version->id];
        $before = $reader->generations($filters);
        $globalBefore = $reader->generations([])['global'];

        DB::table('reporting_outbox')->where('id', $event->id)->update([
            'status' => 'pending',
            'claim_token' => null,
            'claimed_until' => null,
            'available_at' => now('UTC'),
        ]);
        $this->assertSame(1, $consumer->processBatch(1)['processed']);
        $this->assertSame($before, $reader->generations($filters));
        $this->assertSame($globalBefore, $reader->generations([])['global']);

        DB::transaction(function () use ($assessment, $version): void {
            app(ReportingEventRecorder::class)->assessment(
                $assessment,
                ReportingEventType::AssessmentSnapshot,
                (int) $version->id,
            );
        });
        $this->assertSame(1, $consumer->processBatch(1)['processed']);
        $this->assertSame($before, $reader->generations($filters));
        $this->assertSame($globalBefore, $reader->generations([])['global']);
    }

    public function test_version_and_utc_date_filters_cover_summary_and_paginated_revisions(): void
    {
        $this->requireIntegrationStack();
        $assessment = $this->newAssessment();
        $version = $this->newVersion(['assessment_id' => $assessment->id]);
        $submission = $this->newSubmission([
            'assessment_id' => $assessment->id,
            'assessment_version_id' => $version->id,
            'status' => SubmissionStatus::Graded,
            'submitted_at' => now('UTC')->subMinute(),
        ]);
        $result = $this->makeResult($submission, 1, '1.50', ProficiencyLevel::B1);
        DB::transaction(function () use ($assessment, $version, $submission, $result): void {
            $recorder = app(ReportingEventRecorder::class);
            $recorder->assessment($assessment, ReportingEventType::AssessmentSnapshot, (int) $version->id);
            $recorder->submission($submission, ReportingEventType::SubmissionStarted);
            $recorder->submission($submission, ReportingEventType::SubmissionSubmitted);
            $recorder->submission($submission, ReportingEventType::ResultRevisionCreated, result: $result);
        });
        $this->assertSame(4, app(ReportingOutboxConsumer::class)->processBatch(10)['processed']);
        $today = now('UTC')->format('Y-m-d');
        $summary = app(ReportingReadService::class)->assessmentSummary(
            1,
            100,
            (int) $assessment->id,
            (int) $version->id,
            $today,
            $today,
        );
        $this->assertSame(1, $summary['assessments'][0]['started_attempts']);
        $this->assertSame(1, $summary['assessments'][0]['successfully_graded_attempts']);
        $this->assertSame(['B1' => 1], $summary['assessments'][0]['proficiency_distribution']);

        $tomorrow = now('UTC')->addDay()->format('Y-m-d');
        $outsideRange = app(ReportingReadService::class)->assessmentSummary(
            1,
            100,
            (int) $assessment->id,
            (int) $version->id,
            $tomorrow,
            $tomorrow,
        );
        $this->assertSame(0, $outsideRange['assessments'][0]['started_attempts']);

        $revisions = app(ReportingRevisionReadService::class)->resultRevisions([
            'assessment_id' => (int) $assessment->id,
            'version_id' => (int) $version->id,
            'date_from' => $today,
            'date_to' => $today,
            'page' => 1,
            'per_page' => 10,
        ]);
        $this->assertSame(1, $revisions['pagination']['total']);
        $this->assertTrue($revisions['revisions'][0]['is_latest']);

        $this->actingAs(User::factory()->administrator()->create(), 'web')
            ->getJson('/api/admin/reports/result-revisions?assessment_id='.$assessment->id
                .'&version_id='.$version->id.'&date_from='.$today.'&date_to='.$today)
            ->assertOk()
            ->assertJsonPath('data.0.result_id', $result->id);
    }

    public function test_results_arriving_before_dependencies_preserve_revisions_and_metrics(): void
    {
        $this->requireIntegrationStack();
        $assessment = $this->newAssessment(['status' => AssessmentStatus::Published]);
        $version = $this->newVersion([
            'assessment_id' => $assessment->id,
            'status' => AssessmentVersionStatus::Published,
        ]);
        $submission = $this->newSubmission([
            'assessment_id' => $assessment->id,
            'assessment_version_id' => $version->id,
            'status' => SubmissionStatus::Graded,
            'submitted_at' => now()->subMinute(),
        ]);
        $first = $this->makeResult($submission, 1, '1.00', ProficiencyLevel::A1);
        $latest = $this->makeResult($submission, 2, '1.50', ProficiencyLevel::B1);

        DB::table('reporting_outbox')->whereIn('status', ['pending', 'claimed'])->update([
            'available_at' => now('UTC')->addHour(),
            'claimed_until' => now('UTC')->addHour(),
        ]);
        DB::transaction(function () use ($assessment, $version, $submission, $first, $latest): void {
            $recorder = app(ReportingEventRecorder::class);
            $recorder->assessment($assessment, ReportingEventType::AssessmentSnapshot, (int) $version->id);
            $recorder->submission($submission, ReportingEventType::SubmissionSubmitted);
            $recorder->submission($submission, ReportingEventType::ResultRevisionCreated, result: $first);
            $recorder->submission($submission, ReportingEventType::ResultRevisionCreated, result: $latest);
        });

        $events = DB::table('reporting_outbox')
            ->where('aggregate_type', 'submission')
            ->where('aggregate_id', $submission->id)
            ->orderBy('aggregate_sequence')
            ->get();
        $assessmentEvent = DB::table('reporting_outbox')
            ->where('aggregate_type', 'assessment')
            ->where('aggregate_id', $assessment->id)
            ->latest('id')
            ->first();
        $olderEvents = $events->where('event_type', '!=', ReportingEventType::ResultRevisionCreated->value);
        $olderRevision = $events->first(fn ($event): bool => (int) (
            json_decode((string) $event->payload, true)['result']['revision'] ?? 0
        ) === 1);
        $latestRevision = $events->first(fn ($event): bool => (int) (
            json_decode((string) $event->payload, true)['result']['revision'] ?? 0
        ) === 2);
        $this->assertNotNull($olderRevision);
        $this->assertNotNull($latestRevision);
        DB::table('reporting_outbox')->whereIn(
            'id',
            $events->where('id', '!=', $latestRevision->id)->pluck('id'),
        )->update(['available_at' => now('UTC')->addHour()]);
        DB::table('reporting_outbox')->where('id', $assessmentEvent->id)->update([
            'available_at' => now('UTC')->addHour(),
        ]);

        DB::table('reporting_outbox')->where('id', $latestRevision->id)->update([
            'available_at' => now('UTC'),
        ]);
        $consumer = app(ReportingOutboxConsumer::class);
        $processing = $consumer->processBatch(1);
        $eventState = DB::table('reporting_outbox')->whereIn('id', [
            $assessmentEvent->id,
            $latestRevision->id,
        ])->orderBy('id')->get([
            'id', 'event_type', 'status', 'attempts', 'last_failure_code', 'available_at',
        ]);
        $this->assertSame(1, $processing['processed'], json_encode([
            'counts' => $processing,
            'event' => $eventState,
        ], JSON_THROW_ON_ERROR));
        $this->assertDatabaseHas('reporting_processed_events', [
            'event_id' => $latestRevision->event_id,
        ], 'reporting');

        DB::table('reporting_outbox')->where('id', $olderRevision->id)->update([
            'available_at' => now('UTC'),
        ]);
        $this->assertSame(1, $consumer->processBatch(1)['processed']);
        $this->assertSame(2, (int) DB::connection('reporting')->table('reporting_result_revisions')
            ->where('submission_id', $submission->id)->count());
        $this->assertSame(2, (int) DB::connection('reporting')->table('reporting_latest_results')
            ->where('submission_id', $submission->id)->value('revision'));
        $this->assertSame('75.0000', (string) DB::connection('reporting')->table('reporting_result_revisions')
            ->where('result_id', $latest->id)->value('normalized_percent'));

        DB::table('reporting_outbox')->whereIn('id', [...$olderEvents->pluck('id'), $assessmentEvent->id])->update([
            'available_at' => now('UTC'),
        ]);
        $consumer->processBatch(20);

        $summary = app(ReportingReadService::class)->assessmentSummary(1, 100, (int) $assessment->id);
        $this->assertSame(1, $summary['assessments'][0]['started_attempts']);
        $this->assertSame(1, $summary['assessments'][0]['successfully_graded_attempts']);
        $this->assertSame('75.0000', $summary['assessments'][0]['average_normalized_score_percent']);
        $this->assertSame(['B1' => 1], $summary['assessments'][0]['proficiency_distribution']);

        $latestEvent = $events->firstWhere('id', $latestRevision->id);
        DB::table('reporting_outbox')->where('id', $latestEvent->id)->update([
            'status' => 'pending',
            'claim_token' => null,
            'claimed_until' => null,
            'available_at' => now('UTC'),
        ]);
        $this->assertSame(1, $consumer->processBatch(1)['processed']);
        $this->assertSame(2, (int) DB::connection('reporting')->table('reporting_result_revisions')
            ->where('submission_id', $submission->id)->count());
    }

    public function test_reporting_outage_does_not_block_submission_and_recovers(): void
    {
        $this->requireIntegrationStack();
        DB::table('reporting_outbox')->whereIn('status', ['pending', 'claimed'])->update([
            'available_at' => now('UTC')->addHour(),
            'claimed_until' => now('UTC')->addHour(),
        ]);
        $assessment = $this->newAssessment(['status' => AssessmentStatus::Published]);
        $version = $this->newVersion([
            'assessment_id' => $assessment->id,
            'status' => AssessmentVersionStatus::Published,
        ]);
        $student = User::factory()->student()->create();
        $submission = $this->newSubmission([
            'assessment_id' => $assessment->id,
            'assessment_version_id' => $version->id,
            'student_id' => $student->id,
        ]);

        DB::transaction(function () use ($assessment, $version, $submission): void {
            $recorder = app(ReportingEventRecorder::class);
            $recorder->assessment($assessment, ReportingEventType::AssessmentSnapshot, (int) $version->id);
            $recorder->submission($submission, ReportingEventType::SubmissionStarted);
        });

        $writerHost = config('database.connections.reporting_writer.host');
        config(['database.connections.reporting_writer.host' => 'reporting-sqlserver-unavailable']);
        DB::purge('reporting_writer');
        try {
            try {
                app(ReportingOutboxConsumer::class)->processBatch(10);
                $this->fail('The unavailable reporting store should prevent consumer progress.');
            } catch (\PDOException) {
                $this->assertDatabaseHas('reporting_outbox', [
                    'aggregate_type' => 'assessment',
                    'aggregate_id' => $assessment->id,
                    'status' => 'pending',
                ]);
            }

            $submitted = app(StudentAssessmentService::class)->submit(
                (int) $submission->id,
                (int) $student->id,
            );
            $this->assertSame(SubmissionStatus::Submitted, $submitted->status);
            $this->assertDatabaseHas('reporting_outbox', [
                'aggregate_type' => 'submission',
                'aggregate_id' => $submission->id,
                'event_type' => ReportingEventType::SubmissionSubmitted->value,
                'status' => 'pending',
            ]);
        } finally {
            config(['database.connections.reporting_writer.host' => $writerHost]);
            DB::purge('reporting_writer');
        }

        $events = DB::table('reporting_outbox')
            ->where('aggregate_type', 'submission')
            ->where('aggregate_id', $submission->id)
            ->get();
        DB::table('reporting_outbox')->whereIn('id', $events->pluck('id'))->update([
            'available_at' => now('UTC'),
        ]);
        $counts = app(ReportingOutboxConsumer::class)->processBatch(20);
        $this->assertGreaterThanOrEqual(1, $counts['processed'], json_encode($counts, JSON_THROW_ON_ERROR));
        $this->assertDatabaseHas('reporting_outbox', [
            'aggregate_type' => 'submission',
            'aggregate_id' => $submission->id,
            'event_type' => ReportingEventType::SubmissionSubmitted->value,
            'status' => 'processed',
        ]);
    }

    public function test_crash_after_sql_commit_before_ack_replays_without_duplicate_projection(): void
    {
        $this->requireIntegrationStack();
        DB::table('reporting_outbox')->whereIn('status', ['pending', 'claimed'])->update([
            'available_at' => now('UTC')->addHour(),
            'claimed_until' => now('UTC')->addHour(),
        ]);
        $assessment = $this->newAssessment(['status' => AssessmentStatus::Published]);
        DB::transaction(function () use ($assessment): void {
            app(ReportingEventRecorder::class)->assessment(
                $assessment,
                ReportingEventType::AssessmentSnapshot,
            );
        });
        $event = DB::table('reporting_outbox')
            ->where('aggregate_type', 'assessment')
            ->where('aggregate_id', $assessment->id)
            ->latest('id')
            ->first();
        $this->assertNotNull($event);
        DB::table('reporting_outbox')->where('id', $event->id)->update([
            'available_at' => now('UTC'),
        ]);
        while (DB::transactionLevel() > 0) {
            DB::commit();
        }

        try {
            $environment = array_merge(getenv() ?: [], [
                'APP_ENV' => 'testing',
                'REPORTING_FAULT_INJECTION_ENABLED' => 'true',
                'REPORTING_FAULT_INJECTION_POINT' => 'after_sql_commit_before_ack',
                'REPORTING_FAULT_INJECTION_EVENT_ID' => (string) $event->event_id,
            ]);
            $process = new Process([
                PHP_BINARY,
                'artisan',
                'reporting:consume',
                '--once',
                '--batch=1',
            ], base_path(), $environment);
            $process->setTimeout(30);
            $terminated = false;
            try {
                $process->run();
            } catch (ProcessSignaledException) {
                $terminated = true;
            }
            $eventState = DB::table('reporting_outbox')->where('id', $event->id)
                ->first(['status', 'attempts', 'last_failure_code']);
            $this->assertTrue(
                $terminated,
                'The fault injector must terminate its consumer process. '.$process->getOutput()
                    .$process->getErrorOutput().' '.json_encode($eventState, JSON_THROW_ON_ERROR),
            );
            $this->assertDatabaseHas('reporting_processed_events', [
                'event_id' => $event->event_id,
            ], 'reporting');

            DB::table('reporting_outbox')->where('id', $event->id)->update([
                'claimed_until' => now('UTC')->subSecond(),
            ]);
            $this->assertSame(1, app(ReportingOutboxConsumer::class)->processBatch(1)['processed']);
            $this->assertSame(1, (int) DB::connection('reporting')->table('reporting_processed_events')
                ->where('event_id', $event->event_id)->count());
            $this->assertDatabaseHas('reporting_outbox', [
                'id' => $event->id,
                'status' => 'processed',
            ]);
        } finally {
            DB::table('reporting_outbox')->where('id', $event->id)->delete();
            Assessment::query()->whereKey($assessment->id)->delete();
            DB::connection('reporting_admin')->table('reporting_processed_events')
                ->where('event_id', $event->event_id)->delete();
            DB::connection('reporting_admin')->table('reporting_assessments')
                ->where('assessment_id', $assessment->id)->delete();
        }
    }

    public function test_backfill_snapshots_cannot_overwrite_a_newer_live_projection(): void
    {
        $this->requireIntegrationStack();
        DB::table('reporting_outbox')->whereIn('status', ['pending', 'claimed'])->update([
            'available_at' => now('UTC')->addHour(),
            'claimed_until' => now('UTC')->addHour(),
        ]);
        $assessment = $this->newAssessment();
        $version = $this->newVersion(['assessment_id' => $assessment->id]);
        $backfill = app(ReportingBackfillService::class);
        DB::transaction(fn () => $backfill->enqueueSnapshot('assessments', (int) $assessment->id));
        $snapshotEvents = DB::table('reporting_outbox')
            ->where('aggregate_type', 'assessment')
            ->where('aggregate_id', $assessment->id)
            ->orderBy('aggregate_sequence')
            ->get();
        $this->assertCount(2, $snapshotEvents);

        DB::transaction(fn () => $backfill->enqueueSnapshot('assessments', (int) $assessment->id));
        $this->assertSame(2, DB::table('reporting_outbox')
            ->where('aggregate_type', 'assessment')
            ->where('aggregate_id', $assessment->id)
            ->count());

        $version->forceFill(['title' => 'Current live version'])->save();
        DB::transaction(function () use ($assessment, $version): void {
            app(ReportingEventRecorder::class)->assessment(
                $assessment,
                ReportingEventType::AssessmentVersionUpdated,
                (int) $version->id,
            );
        });
        $liveEvent = DB::table('reporting_outbox')
            ->where('aggregate_type', 'assessment')
            ->where('aggregate_id', $assessment->id)
            ->latest('id')
            ->first();
        $this->assertGreaterThan(
            (int) $snapshotEvents->last()->aggregate_sequence,
            (int) $liveEvent->aggregate_sequence,
        );
        DB::table('reporting_outbox')->where('id', $liveEvent->id)->update([
            'available_at' => now('UTC'),
        ]);

        $consumer = app(ReportingOutboxConsumer::class);
        $this->assertSame(1, $consumer->processBatch(1)['processed']);
        DB::table('reporting_outbox')->whereIn('id', $snapshotEvents->pluck('id'))->update([
            'available_at' => now('UTC'),
        ]);
        $this->assertSame(2, $consumer->processBatch(10)['processed']);
        $this->assertSame('Current live version', (string) DB::connection('reporting')
            ->table('reporting_assessment_versions')
            ->where('version_id', $version->id)
            ->value('title'));
    }

    public function test_reconciliation_dry_run_and_repair_are_resumable_and_idempotent(): void
    {
        $this->requireIntegrationStack();
        DB::table('reporting_outbox')->whereIn('status', ['pending', 'claimed'])->update([
            'available_at' => now('UTC')->addHour(),
            'claimed_until' => now('UTC')->addHour(),
        ]);
        $sourceMaximum = (int) (DB::table('assessments')->max('id') ?? 0);
        $projectionMaximum = (int) (DB::connection('reporting')->table('reporting_assessments')
            ->max('assessment_id') ?? 0);
        $assessmentId = max($sourceMaximum, $projectionMaximum) + 1;
        $assessment = $this->newAssessment([
            'id' => $assessmentId,
            'status' => AssessmentStatus::Published,
        ]);
        $runId = (string) Str::uuid();
        $reconciliation = app(ReportingReconciliationService::class);

        $dryRun = $reconciliation->inspect('assessments', $assessmentId - 1, 1, false, $runId);
        $this->assertSame([$assessmentId], $dryRun['missing']);
        $this->assertSame(0, $dryRun['repaired']);
        $this->assertSame(0, DB::table('reporting_outbox')->where('aggregate_id', $assessmentId)->count());

        $repair = $reconciliation->inspect('assessments', $assessmentId - 1, 1, true, $runId);
        $this->assertSame(1, $repair['repaired']);
        $reconciliation->inspect('assessments', $assessmentId - 1, 1, true, $runId);
        $this->assertSame(1, DB::table('reporting_outbox')->where('aggregate_id', $assessmentId)->count());

        $eventId = (string) DB::table('reporting_outbox')
            ->where('aggregate_id', $assessmentId)
            ->value('event_id');
        DB::table('reporting_outbox')->where('event_id', $eventId)->update([
            'available_at' => now('UTC'),
        ]);
        $this->assertSame(1, app(ReportingOutboxConsumer::class)->processBatch(1)['processed']);
        $this->assertSame((int) $assessmentId, (int) DB::connection('reporting')
            ->table('reporting_assessments')->where('assessment_id', $assessmentId)->value('assessment_id'));
    }

    public function test_concurrent_consumers_commit_one_inbox_record_for_an_event(): void
    {
        $this->requireIntegrationStack();
        DB::table('reporting_outbox')->whereIn('status', ['pending', 'claimed'])->update([
            'available_at' => now('UTC')->addHour(),
            'claimed_until' => now('UTC')->addHour(),
        ]);
        $assessment = $this->newAssessment(['status' => AssessmentStatus::Published]);
        DB::transaction(function () use ($assessment): void {
            app(ReportingEventRecorder::class)->assessment(
                $assessment,
                ReportingEventType::AssessmentSnapshot,
            );
        });
        $event = DB::table('reporting_outbox')
            ->where('aggregate_type', 'assessment')
            ->where('aggregate_id', $assessment->id)
            ->latest('id')
            ->first();
        $this->assertNotNull($event);
        DB::table('reporting_outbox')->where('id', $event->id)->update([
            'available_at' => now('UTC'),
        ]);
        while (DB::transactionLevel() > 0) {
            DB::commit();
        }

        $gate = tempnam(sys_get_temp_dir(), 'lti-reporting-consumer-');
        if ($gate === false) {
            $this->fail('Unable to create the reporting consumer race gate.');
        }
        file_put_contents($gate, 'wait');
        $environment = array_merge(getenv() ?: [], [
            'APP_ENV' => 'testing',
            'REPORTING_CONSUMER_GATE' => $gate,
        ]);
        $processes = [];

        try {
            for ($index = 0; $index < 2; $index++) {
                $environment['REPORTING_CONSUMER_WORKER'] = (string) $index;
                $process = new Process([PHP_BINARY, '-r', $this->consumerWorkerScript()], base_path(), $environment);
                $process->setTimeout(30);
                $process->start();
                $processes[] = $process;
            }

            $deadline = microtime(true) + 10;
            while (
                (! file_exists($gate.'.ready.0') || ! file_exists($gate.'.ready.1'))
                && microtime(true) < $deadline
            ) {
                usleep(1000);
            }
            $this->assertFileExists($gate.'.ready.0');
            $this->assertFileExists($gate.'.ready.1');
            file_put_contents($gate, 'go');
            foreach ($processes as $process) {
                $process->wait();
                $this->assertTrue($process->isSuccessful(), $process->getErrorOutput().$process->getOutput());
            }

            $this->assertDatabaseHas('reporting_outbox', [
                'id' => $event->id,
                'status' => 'processed',
            ]);
            $this->assertSame(1, (int) DB::connection('reporting')->table('reporting_processed_events')
                ->where('event_id', $event->event_id)->count());
        } finally {
            foreach ($processes as $process) {
                if ($process->isRunning()) {
                    $process->stop(1);
                }
            }
            DB::table('reporting_outbox')->where('id', $event->id)->delete();
            Assessment::query()->whereKey($assessment->id)->delete();
            DB::connection('reporting_admin')->table('reporting_processed_events')
                ->where('event_id', $event->event_id)->delete();
            DB::connection('reporting_admin')->table('reporting_assessments')
                ->where('assessment_id', $assessment->id)->delete();
            @unlink($gate);
            @unlink($gate.'.ready.0');
            @unlink($gate.'.ready.1');
        }
    }

    public function test_concurrent_duplicate_inbox_inserts_are_fenced_by_the_unique_event_key(): void
    {
        $this->requireIntegrationStack();
        $eventId = (string) Str::uuid();
        $gate = tempnam(sys_get_temp_dir(), 'lti-reporting-inbox-');
        if ($gate === false) {
            $this->fail('Unable to create the reporting inbox race gate.');
        }
        file_put_contents($gate, 'wait');
        $environment = array_merge(getenv() ?: [], [
            'APP_ENV' => 'testing',
            'REPORTING_INBOX_GATE' => $gate,
            'REPORTING_INBOX_EVENT_ID' => $eventId,
        ]);
        $processes = [];

        try {
            for ($index = 0; $index < 2; $index++) {
                $environment['REPORTING_INBOX_WORKER'] = (string) $index;
                $process = new Process([PHP_BINARY, '-r', $this->duplicateInboxWorkerScript()], base_path(), $environment);
                $process->setTimeout(30);
                $process->start();
                $processes[] = $process;
            }

            $deadline = microtime(true) + 10;
            while (
                (! file_exists($gate.'.ready.0') || ! file_exists($gate.'.ready.1'))
                && microtime(true) < $deadline
            ) {
                usleep(1000);
            }
            $this->assertFileExists($gate.'.ready.0');
            $this->assertFileExists($gate.'.ready.1');
            file_put_contents($gate, 'go');
            foreach ($processes as $process) {
                $process->wait();
                $this->assertTrue($process->isSuccessful(), $process->getErrorOutput().$process->getOutput());
            }

            $this->assertSame(1, (int) DB::connection('reporting')->table('reporting_processed_events')
                ->where('event_id', $eventId)->count());
        } finally {
            foreach ($processes as $process) {
                if ($process->isRunning()) {
                    $process->stop(1);
                }
            }
            DB::connection('reporting_admin')->table('reporting_processed_events')
                ->where('event_id', $eventId)->delete();
            @unlink($gate);
            @unlink($gate.'.ready.0');
            @unlink($gate.'.ready.1');
        }
    }

    public function test_reader_credentials_cannot_write_and_freshness_detects_old_failed_work(): void
    {
        $this->requireIntegrationStack();
        $this->expectException(QueryException::class);
        DB::connection('reporting')->table('reporting_metadata')->where('metadata_key', 'schema_version')
            ->update(['metadata_value' => 'tampered']);
    }

    public function test_freshness_counts_failed_and_overdue_events_not_just_recent_successes(): void
    {
        $this->requireIntegrationStack();
        $eventId = (string) Str::uuid();
        DB::table('reporting_outbox')->insert([
            'event_id' => $eventId,
            'aggregate_type' => 'assessment',
            'aggregate_id' => 900000001,
            'aggregate_sequence' => 1,
            'event_type' => ReportingEventType::AssessmentSnapshot->value,
            'schema_version' => 1,
            'payload' => '{}',
            'occurred_at' => now('UTC')->subMinutes(5),
            'status' => 'failed',
            'attempts' => 8,
            'available_at' => now('UTC'),
            'last_failure_code' => 'delivery_budget_exhausted',
            'created_at' => now('UTC')->subMinutes(5),
            'updated_at' => now('UTC'),
        ]);

        $freshness = app(ReportingFreshnessService::class)->snapshot();
        $this->assertGreaterThanOrEqual(1, $freshness['failed_event_count']);
        $this->assertGreaterThanOrEqual(300, $freshness['oldest_unprocessed_event_age_seconds']);
        $this->assertSame('degraded', $freshness['state']);
    }

    private function makeResult(
        Submission $submission,
        int $revision,
        string $score,
        ProficiencyLevel $proficiency,
    ): Result {
        return Result::factory()->create([
            'id' => $this->uniqueId(),
            'submission_id' => $submission->id,
            'revision' => $revision,
            'score' => $score,
            'max_score' => '2.00',
            'proficiency_level' => $proficiency->value,
            'grading_method' => GradingMethod::Automated->value,
            'graded_at' => now(),
        ]);
    }

    /**
     * SQL Server projections persist across local test runs; high random source keys keep
     * disposable integration fixtures from colliding with an earlier run's projections.
     */
    private function newAssessment(array $attributes = []): Assessment
    {
        return Assessment::factory()->create([
            'id' => $this->uniqueId(),
            ...$attributes,
        ]);
    }

    private function newVersion(array $attributes = []): AssessmentVersion
    {
        return AssessmentVersion::factory()->create([
            'id' => $this->uniqueId(),
            ...$attributes,
        ]);
    }

    private function newSubmission(array $attributes = []): Submission
    {
        return Submission::factory()->create([
            'id' => $this->uniqueId(),
            ...$attributes,
        ]);
    }

    private function uniqueId(): int
    {
        return random_int(1_000_000_000, 2_000_000_000);
    }

    private function consumerWorkerScript(): string
    {
        return <<<'PHP'
            require 'vendor/autoload.php';
            $app = require 'bootstrap/app.php';
            $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
            $gate = getenv('REPORTING_CONSUMER_GATE');
            file_put_contents($gate.'.ready.'.getenv('REPORTING_CONSUMER_WORKER'), 'ready');
            $deadline = microtime(true) + 10;
            while (file_get_contents($gate) !== 'go') {
                if (microtime(true) > $deadline) {
                    fwrite(STDERR, 'Timed out waiting for the consumer barrier.');
                    exit(91);
                }
                usleep(1000);
            }
            try {
                exit(Illuminate\Support\Facades\Artisan::call('reporting:consume', [
                    '--once' => true,
                    '--batch' => 1,
                ]));
            } catch (Throwable $exception) {
                fwrite(STDERR, $exception::class.': '.$exception->getMessage());
                exit(92);
            }
            PHP;
    }

    private function duplicateInboxWorkerScript(): string
    {
        return <<<'PHP'
            require 'vendor/autoload.php';
            $app = require 'bootstrap/app.php';
            $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
            $gate = getenv('REPORTING_INBOX_GATE');
            file_put_contents($gate.'.ready.'.getenv('REPORTING_INBOX_WORKER'), 'ready');
            $deadline = microtime(true) + 10;
            while (file_get_contents($gate) !== 'go') {
                if (microtime(true) > $deadline) {
                    fwrite(STDERR, 'Timed out waiting for the inbox barrier.');
                    exit(91);
                }
                usleep(1000);
            }
            $inbox = Illuminate\Support\Facades\DB::connection('reporting_writer')->table('reporting_processed_events');
            try {
                $inbox->insert([
                    'event_id' => getenv('REPORTING_INBOX_EVENT_ID'),
                    'source_key' => null,
                    'aggregate_type' => 'assessment',
                    'aggregate_id' => 999999999,
                    'aggregate_sequence' => 1,
                    'event_type' => 'assessment.snapshot',
                    'schema_version' => 1,
                    'occurred_at' => now('UTC'),
                    'processed_at' => now('UTC'),
                ]);
            } catch (Illuminate\Database\QueryException $exception) {
                Illuminate\Support\Facades\DB::purge('reporting_writer');
                if (! Illuminate\Support\Facades\DB::connection('reporting_writer')
                    ->table('reporting_processed_events')
                    ->where('event_id', getenv('REPORTING_INBOX_EVENT_ID'))
                    ->exists()) {
                    fwrite(STDERR, $exception::class);
                    exit(92);
                }
            }
            PHP;
    }

    private function requireIntegrationStack(): void
    {
        if (
            env('REPORTING_INTEGRATION_TESTS') !== '1'
            || DB::connection()->getDriverName() !== 'mysql'
            || config('database.connections.mysql.database') !== 'ltidemo_grading_test'
        ) {
            $this->markTestSkipped('Requires the isolated MySQL 8.4 and SQL Server 2022 reporting stack.');
        }
    }
}
