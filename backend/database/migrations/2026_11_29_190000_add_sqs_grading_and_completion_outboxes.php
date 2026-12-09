<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('submissions', function (Blueprint $table): void {
            $table->uuid('grading_cycle_id')->nullable();
            $table->uuid('grading_dispatch_id')->nullable();
            $table->unsignedInteger('grading_dispatch_generation')->default(0);
            $table->string('grading_transport', 16)->nullable();
            $table->unsignedInteger('grading_transport_generation')->nullable();
            $table->index(
                ['status', 'grading_transport_generation', 'grading_dispatch_generation'],
                'idx_submissions_grading_transport',
            );
        });

        Schema::create('grading_transport_state', function (Blueprint $table): void {
            $table->unsignedTinyInteger('id')->primary();
            $table->string('transport', 16);
            $table->unsignedInteger('generation');
            $table->timestamp('updated_at', 6);
        });

        DB::table('grading_transport_state')->insert([
            'id' => 1,
            'transport' => 'database',
            'generation' => 1,
            'updated_at' => now('UTC'),
        ]);

        Schema::create('grading_dispatch_outbox', function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->uuid('dispatch_id')->unique();
            $table->unsignedBigInteger('submission_id');
            $table->uuid('grading_cycle_id');
            $table->unsignedInteger('dispatch_generation');
            $table->unsignedInteger('transport_generation');
            $table->string('event_type', 64);
            $table->unsignedSmallInteger('schema_version');
            $table->string('source_key', 191)->unique();
            $table->json('payload');
            $table->string('status', 16)->default('pending');
            $table->unsignedInteger('attempts')->default(0);
            $table->unsignedInteger('retry_attempts')->default(0);
            $table->unsignedSmallInteger('manual_retries')->default(0);
            $table->timestamp('available_at', 6);
            $table->uuid('claim_token')->nullable();
            $table->timestamp('claimed_until', 6)->nullable();
            $table->timestamp('published_at', 6)->nullable();
            $table->timestamp('processed_at', 6)->nullable();
            $table->string('last_failure_code', 64)->nullable();
            $table->timestamps(6);
            $table->unique(
                ['submission_id', 'grading_cycle_id', 'dispatch_generation'],
                'uq_grading_dispatch_cycle_generation',
            );
            $table->foreign('submission_id')->references('id')->on('submissions')->restrictOnDelete();
            $table->index(['status', 'available_at', 'id'], 'idx_grading_dispatch_ready');
            $table->index(['status', 'claimed_until', 'id'], 'idx_grading_dispatch_claims');
            $table->index(
                ['submission_id', 'grading_cycle_id', 'status'],
                'idx_grading_dispatch_submission_state',
            );
        });

        Schema::create('assessment_completion_outbox', function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->uuid('event_id')->unique();
            $table->unsignedBigInteger('submission_id')->unique();
            $table->unsignedBigInteger('assessment_id');
            $table->unsignedBigInteger('assessment_version_id');
            $table->unsignedInteger('result_revision');
            $table->string('event_type', 64);
            $table->unsignedSmallInteger('schema_version');
            $table->string('completion_key', 191)->unique();
            $table->json('payload');
            $table->string('status', 16)->default('pending');
            $table->unsignedInteger('attempts')->default(0);
            $table->unsignedInteger('retry_attempts')->default(0);
            $table->unsignedSmallInteger('manual_retries')->default(0);
            $table->timestamp('available_at', 6);
            $table->uuid('claim_token')->nullable();
            $table->timestamp('claimed_until', 6)->nullable();
            $table->timestamp('published_at', 6)->nullable();
            $table->string('last_failure_code', 64)->nullable();
            $table->timestamps(6);
            $table->foreign('submission_id')->references('id')->on('submissions')->restrictOnDelete();
            $table->index(['status', 'available_at', 'id'], 'idx_assessment_completion_ready');
            $table->index(['status', 'claimed_until', 'id'], 'idx_assessment_completion_claims');
        });

        if (DB::connection()->getDriverName() === 'mysql') {
            DB::statement(
                "ALTER TABLE grading_dispatch_outbox ADD CONSTRAINT chk_grading_dispatch_status CHECK (status IN ('pending', 'claimed', 'published', 'processed', 'failed'))",
            );
            DB::statement(
                "ALTER TABLE assessment_completion_outbox ADD CONSTRAINT chk_assessment_completion_status CHECK (status IN ('pending', 'claimed', 'published', 'failed'))",
            );
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('assessment_completion_outbox');
        Schema::dropIfExists('grading_dispatch_outbox');
        Schema::dropIfExists('grading_transport_state');

        Schema::table('submissions', function (Blueprint $table): void {
            $table->dropIndex('idx_submissions_grading_transport');
            $table->dropColumn([
                'grading_cycle_id',
                'grading_dispatch_id',
                'grading_dispatch_generation',
                'grading_transport',
                'grading_transport_generation',
            ]);
        });
    }
};
