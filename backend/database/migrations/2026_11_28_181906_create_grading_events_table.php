<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('submissions', function (Blueprint $table): void {
            $table->unsignedSmallInteger('grading_cycle_attempts')->default(0);
            $table->unsignedSmallInteger('grading_recovery_attempts')->default(0);
        });

        Schema::create('grading_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('submission_id')->constrained()->restrictOnDelete();
            $table->string('event_type', 40);
            $table->unsignedSmallInteger('logical_attempt')->nullable();
            $table->unsignedSmallInteger('queue_delivery_attempt')->nullable();
            $table->string('outcome', 32)->nullable();
            $table->string('failure_code', 64)->nullable();
            $table->timestamp('created_at', 6)->useCurrent();
            $table->index(['event_type', 'created_at'], 'idx_grading_events_type_created');
            $table->index(
                ['submission_id', 'logical_attempt', 'event_type'],
                'idx_grading_events_submission_attempt',
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('grading_events');

        Schema::table('submissions', function (Blueprint $table): void {
            $table->dropColumn(['grading_cycle_attempts', 'grading_recovery_attempts']);
        });
    }
};
