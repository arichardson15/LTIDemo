<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    protected $connection = 'reporting_admin';

    public function up(): void
    {
        Schema::connection('reporting_admin')->create('reporting_assessments', function (Blueprint $table): void {
            $table->bigInteger('assessment_id')->primary();
            $table->string('slug', 120);
            $table->string('status', 12);
            $table->bigInteger('source_sequence')->default(0);
            $table->dateTime('source_updated_at', 6)->nullable();
            $table->index(['status', 'assessment_id'], 'ix_reporting_assessments_status');
        });

        Schema::connection('reporting_admin')->create('reporting_assessment_versions', function (Blueprint $table): void {
            $table->bigInteger('version_id')->primary();
            $table->bigInteger('assessment_id');
            $table->unsignedSmallInteger('version_number');
            $table->string('title', 255);
            $table->string('language_code', 63);
            $table->string('status', 12);
            $table->dateTime('published_at', 6)->nullable();
            $table->bigInteger('source_sequence')->default(0);
            $table->unique(['assessment_id', 'version_id'], 'uq_reporting_version_assessment');
            $table->unique(['assessment_id', 'version_number'], 'uq_reporting_version_number');
            $table->foreign('assessment_id', 'fk_reporting_version_assessment')
                ->references('assessment_id')->on('reporting_assessments');
            $table->index(['assessment_id', 'status', 'version_number'], 'ix_reporting_version_status');
        });

        Schema::connection('reporting_admin')->create('reporting_submissions', function (Blueprint $table): void {
            $table->bigInteger('submission_id')->primary();
            $table->bigInteger('assessment_id');
            $table->bigInteger('assessment_version_id');
            $table->unsignedInteger('attempt_number');
            $table->string('status', 24);
            $table->dateTime('started_at', 6);
            $table->dateTime('submitted_at', 6)->nullable();
            $table->dateTime('cancelled_at', 6)->nullable();
            $table->dateTime('awaiting_review_at', 6)->nullable();
            $table->dateTime('completed_at', 6)->nullable();
            $table->string('grading_failure_code', 64)->nullable();
            $table->bigInteger('source_sequence')->default(0);
            $table->unsignedInteger('latest_result_revision')->nullable();
            $table->foreign(['assessment_id', 'assessment_version_id'], 'fk_reporting_submission_version')
                ->references(['assessment_id', 'version_id'])
                ->on('reporting_assessment_versions');
            $table->index(['assessment_id', 'assessment_version_id', 'status'], 'ix_reporting_submission_report');
            $table->index(['status', 'submitted_at'], 'ix_reporting_submission_status');
        });

        Schema::connection('reporting_admin')->create('reporting_result_revisions', function (Blueprint $table): void {
            $table->bigInteger('result_id')->primary();
            $table->bigInteger('submission_id');
            $table->unsignedInteger('revision');
            $table->decimal('score', 10, 2);
            $table->decimal('max_score', 10, 2);
            $table->decimal('normalized_percent', 7, 4);
            $table->string('proficiency_level', 2);
            $table->string('grading_method', 12);
            $table->string('grading_version', 64);
            $table->string('algorithm_version', 64)->nullable();
            $table->dateTime('graded_at', 6);
            $table->unique(['submission_id', 'revision'], 'uq_reporting_result_revision');
            $table->unique(['submission_id', 'result_id'], 'uq_reporting_result_submission');
            $table->foreign('submission_id', 'fk_reporting_result_submission')
                ->references('submission_id')->on('reporting_submissions');
            $table->index(['proficiency_level', 'graded_at'], 'ix_reporting_result_proficiency');
        });

        Schema::connection('reporting_admin')->create('reporting_latest_results', function (Blueprint $table): void {
            $table->bigInteger('submission_id')->primary();
            $table->bigInteger('result_id')->unique();
            $table->unsignedInteger('revision');
            $table->foreign('submission_id', 'fk_reporting_latest_submission')
                ->references('submission_id')->on('reporting_submissions');
            $table->foreign(['submission_id', 'result_id'], 'fk_reporting_latest_result')
                ->references(['submission_id', 'result_id'])
                ->on('reporting_result_revisions');
        });

        Schema::connection('reporting_admin')->create('reporting_processed_events', function (Blueprint $table): void {
            $table->uuid('event_id')->primary();
            $table->string('source_key', 191)->nullable()->unique();
            $table->string('aggregate_type', 24);
            $table->bigInteger('aggregate_id');
            $table->bigInteger('aggregate_sequence');
            $table->string('event_type', 64);
            $table->unsignedSmallInteger('schema_version');
            $table->dateTime('occurred_at', 6);
            $table->dateTime('processed_at', 6);
            $table->index(['aggregate_type', 'aggregate_id', 'aggregate_sequence'], 'ix_reporting_event_aggregate');
            $table->index(['event_type', 'processed_at'], 'ix_reporting_event_type_time');
        });

        Schema::connection('reporting_admin')->create('reporting_metadata', function (Blueprint $table): void {
            $table->string('metadata_key', 80)->primary();
            $table->string('metadata_value', 255)->nullable();
            $table->dateTime('updated_at', 6);
        });
        DB::connection('reporting_admin')->table('reporting_metadata')->insert([
            'metadata_key' => 'schema_version',
            'metadata_value' => '1',
            'updated_at' => now('UTC'),
        ]);

        DB::connection('reporting_admin')->statement(
            "ALTER TABLE reporting_submissions ADD CONSTRAINT chk_reporting_submission_status CHECK (status IN ('in_progress', 'submitted', 'grading', 'awaiting_review', 'graded', 'grading_failed', 'cancelled'))",
        );
        DB::connection('reporting_admin')->statement(
            'ALTER TABLE reporting_result_revisions ADD CONSTRAINT chk_reporting_result_score CHECK (max_score > 0 AND score >= 0 AND score <= max_score AND normalized_percent >= 0 AND normalized_percent <= 100)',
        );
        DB::connection('reporting_admin')->statement(
            'ALTER TABLE reporting_result_revisions ADD CONSTRAINT chk_reporting_result_revision CHECK (revision > 0)',
        );
    }

    public function down(): void
    {
        Schema::connection('reporting_admin')->dropIfExists('reporting_metadata');
        Schema::connection('reporting_admin')->dropIfExists('reporting_processed_events');
        Schema::connection('reporting_admin')->dropIfExists('reporting_latest_results');
        Schema::connection('reporting_admin')->dropIfExists('reporting_result_revisions');
        Schema::connection('reporting_admin')->dropIfExists('reporting_submissions');
        Schema::connection('reporting_admin')->dropIfExists('reporting_assessment_versions');
        Schema::connection('reporting_admin')->dropIfExists('reporting_assessments');
    }
};
