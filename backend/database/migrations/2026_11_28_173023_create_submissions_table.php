<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('submissions', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('assessment_id');
            $table->unsignedBigInteger('assessment_version_id');
            $table->foreignId('student_id')->constrained('users')->restrictOnDelete();
            $table->unsignedInteger('attempt_number');
            $table->string('status', 24)->default('in_progress');
            $table->timestamp('started_at')->useCurrent();
            $table->timestamp('submitted_at')->nullable();
            $table->foreign(['assessment_id', 'assessment_version_id'], 'fk_submissions_assessment_version')
                ->references(['assessment_id', 'id'])
                ->on('assessment_versions')
                ->restrictOnDelete();
            $table->unique(
                ['student_id', 'assessment_id', 'attempt_number'],
                'uq_submissions_student_assessment_attempt',
            );
            $table->unique(['id', 'assessment_version_id'], 'uq_submissions_id_version');
            $table->index(['assessment_id', 'status', 'submitted_at']);
            $table->index(['student_id', 'created_at']);
            $table->timestamps();
        });

        if (DB::connection()->getDriverName() === 'mysql') {
            DB::statement(
                "ALTER TABLE submissions ADD CONSTRAINT chk_submissions_status CHECK (status IN ('in_progress', 'submitted', 'grading', 'awaiting_review', 'graded', 'grading_failed', 'cancelled'))",
            );
            DB::statement(
                'ALTER TABLE submissions ADD CONSTRAINT chk_submissions_attempt CHECK (attempt_number > 0)',
            );
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('submissions');
    }
};
