<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('reporting_outbox', function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->uuid('event_id')->unique();
            $table->string('aggregate_type', 24);
            $table->unsignedBigInteger('aggregate_id');
            $table->unsignedBigInteger('aggregate_sequence');
            $table->string('event_type', 64);
            $table->unsignedSmallInteger('schema_version');
            $table->string('source_key', 191)->nullable()->unique();
            $table->json('payload');
            $table->timestamp('occurred_at', 6);
            $table->string('status', 16)->default('pending');
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->unsignedSmallInteger('manual_retries')->default(0);
            $table->timestamp('available_at', 6);
            $table->uuid('claim_token')->nullable();
            $table->timestamp('claimed_until', 6)->nullable();
            $table->timestamp('processed_at', 6)->nullable();
            $table->string('last_failure_code', 64)->nullable();
            $table->timestamps(6);
            $table->unique(
                ['aggregate_type', 'aggregate_id', 'aggregate_sequence'],
                'uq_reporting_outbox_aggregate_sequence',
            );
            $table->index(['status', 'available_at', 'id'], 'idx_reporting_outbox_ready');
            $table->index(['status', 'claimed_until', 'id'], 'idx_reporting_outbox_claims');
            $table->index(['aggregate_type', 'aggregate_id', 'id'], 'idx_reporting_outbox_aggregate');
        });

        if (DB::connection()->getDriverName() === 'mysql') {
            DB::statement(
                "ALTER TABLE reporting_outbox ADD CONSTRAINT chk_reporting_outbox_status CHECK (status IN ('pending', 'claimed', 'processed', 'failed'))",
            );
            DB::statement(
                'ALTER TABLE reporting_outbox ADD CONSTRAINT chk_reporting_outbox_attempts CHECK (attempts >= 0)',
            );
        }

        Schema::create('reporting_operation_checkpoints', function (Blueprint $table): void {
            $table->string('operation_key', 120)->primary();
            $table->unsignedBigInteger('last_source_id')->default(0);
            $table->string('status', 16)->default('running');
            $table->unsignedBigInteger('processed_count')->default(0);
            $table->timestamp('updated_at', 6)->useCurrent();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('reporting_operation_checkpoints');
        Schema::dropIfExists('reporting_outbox');
    }
};
