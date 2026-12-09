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
            $table->string('grading_algorithm_version', 64)->nullable();
            $table->string('grading_rubric_version', 64)->nullable();
            $table->json('grading_rubric_snapshot')->nullable();
            $table->char('grading_claim_token', 36)->nullable()->unique();
            $table->timestamp('grading_claimed_at')->nullable();
            $table->timestamp('grading_last_dispatched_at')->nullable();
            $table->unsignedSmallInteger('grading_attempts')->default(0);
            $table->string('grading_failure_code', 64)->nullable();
            $table->index(
                ['status', 'grading_last_dispatched_at'],
                'idx_submissions_grading_dispatch_recovery',
            );
            $table->index(
                ['status', 'grading_claimed_at'],
                'idx_submissions_grading_claim_recovery',
            );
        });

        Schema::table('results', function (Blueprint $table): void {
            $table->string('algorithm_version', 64)->nullable();
            $table->json('rubric_definition')->nullable();
        });

        Schema::create('question_grading_outcomes', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('submission_id');
            $table->unsignedBigInteger('assessment_version_id');
            $table->unsignedBigInteger('question_id');
            $table->unsignedInteger('revision');
            $table->string('status', 20);
            $table->decimal('score', 10, 2)->nullable();
            $table->decimal('max_score', 10, 2);
            $table->boolean('is_correct')->nullable();
            $table->string('algorithm_version', 64);
            $table->string('rubric_version', 64);
            $table->foreignId('graded_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('graded_at')->nullable();
            $table->timestamp('created_at')->useCurrent();
            $table->unique(
                ['submission_id', 'question_id', 'revision'],
                'uq_grading_outcome_question_revision',
            );
            $table->foreign(
                ['submission_id', 'assessment_version_id'],
                'fk_outcomes_submission_version',
            )->references(['id', 'assessment_version_id'])
                ->on('submissions')
                ->restrictOnDelete();
            $table->foreign(
                ['assessment_version_id', 'question_id'],
                'fk_outcomes_question_version',
            )->references(['assessment_version_id', 'id'])
                ->on('questions')
                ->restrictOnDelete();
            $table->index(['submission_id', 'status'], 'idx_outcomes_submission_status');
        });

        if (DB::connection()->getDriverName() === 'mysql') {
            DB::statement(
                "ALTER TABLE submissions ADD CONSTRAINT chk_submissions_grading_claim CHECK ((status = 'grading' AND grading_claim_token IS NOT NULL AND grading_claimed_at IS NOT NULL) OR (status <> 'grading' AND grading_claimed_at IS NULL))",
            );
            DB::statement(
                "ALTER TABLE question_grading_outcomes ADD CONSTRAINT chk_outcomes_status CHECK (status IN ('automated', 'pending_review', 'manual'))",
            );
            DB::statement(
                'ALTER TABLE question_grading_outcomes ADD CONSTRAINT chk_outcomes_score CHECK (max_score > 0 AND (score IS NULL OR (score >= 0 AND score <= max_score)))',
            );
            DB::statement(
                "ALTER TABLE question_grading_outcomes ADD CONSTRAINT chk_outcomes_attribution CHECK ((status = 'pending_review' AND score IS NULL AND is_correct IS NULL AND graded_by IS NULL AND graded_at IS NULL) OR (status = 'automated' AND score IS NOT NULL AND is_correct IS NOT NULL AND graded_by IS NULL AND graded_at IS NOT NULL) OR (status = 'manual' AND score IS NOT NULL AND is_correct IS NULL AND graded_by IS NOT NULL AND graded_at IS NOT NULL))",
            );
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('question_grading_outcomes');

        if (DB::connection()->getDriverName() === 'mysql') {
            DB::statement('ALTER TABLE submissions DROP CHECK chk_submissions_grading_claim');
        }

        Schema::table('results', function (Blueprint $table): void {
            $table->dropColumn(['algorithm_version', 'rubric_definition']);
        });

        Schema::table('submissions', function (Blueprint $table): void {
            $table->dropIndex('idx_submissions_grading_dispatch_recovery');
            $table->dropIndex('idx_submissions_grading_claim_recovery');
            $table->dropUnique(['grading_claim_token']);
            $table->dropColumn([
                'grading_algorithm_version',
                'grading_rubric_version',
                'grading_rubric_snapshot',
                'grading_claim_token',
                'grading_claimed_at',
                'grading_last_dispatched_at',
                'grading_attempts',
                'grading_failure_code',
            ]);
        });
    }
};
