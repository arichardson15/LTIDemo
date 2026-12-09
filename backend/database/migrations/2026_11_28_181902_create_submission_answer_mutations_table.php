<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('submission_answer_mutations', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('submission_id');
            $table->unsignedBigInteger('assessment_version_id');
            $table->unsignedBigInteger('question_id');
            $table->uuid('mutation_uuid');
            $table->char('payload_hash', 64);
            $table->unsignedInteger('applied_revision');
            $table->timestamp('created_at')->useCurrent();
            $table->foreign(
                ['submission_id', 'assessment_version_id', 'question_id'],
                'fk_answer_mutations_state',
            )
                ->references(['submission_id', 'assessment_version_id', 'question_id'])
                ->on('submission_answer_states')
                ->cascadeOnDelete();
            $table->unique(
                ['submission_id', 'question_id', 'mutation_uuid'],
                'uq_answer_mutations_idempotency_key',
            );
            $table->index(['submission_id', 'created_at'], 'idx_answer_mutations_submission_created');
        });

        if (DB::connection()->getDriverName() === 'mysql') {
            DB::statement(
                'ALTER TABLE submission_answer_mutations ADD CONSTRAINT chk_answer_mutations_revision CHECK (applied_revision > 0)',
            );
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('submission_answer_mutations');
    }
};
