<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('submission_answer_states', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('submission_id');
            $table->unsignedBigInteger('assessment_version_id');
            $table->unsignedBigInteger('question_id');
            $table->unsignedInteger('revision');
            $table->foreign(
                ['submission_id', 'assessment_version_id'],
                'fk_answer_states_submission_version',
            )
                ->references(['id', 'assessment_version_id'])
                ->on('submissions')
                ->cascadeOnDelete();
            $table->foreign(
                ['assessment_version_id', 'question_id'],
                'fk_answer_states_question_version',
            )
                ->references(['assessment_version_id', 'id'])
                ->on('questions')
                ->restrictOnDelete();
            $table->unique(
                ['submission_id', 'question_id'],
                'uq_answer_states_submission_question',
            );
            $table->unique(
                ['submission_id', 'assessment_version_id', 'question_id'],
                'uq_answer_states_submission_version_question',
            );
            $table->timestamps();
        });

        if (DB::connection()->getDriverName() === 'mysql') {
            DB::statement(
                'ALTER TABLE submission_answer_states ADD CONSTRAINT chk_answer_states_revision CHECK (revision > 0)',
            );
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('submission_answer_states');
    }
};
