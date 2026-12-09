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
        Schema::create('answers', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('submission_id');
            $table->unsignedBigInteger('assessment_version_id');
            $table->unsignedBigInteger('question_id');
            $table->string('question_type', 20);
            $table->unsignedBigInteger('selected_option_id')->nullable();
            $table->text('response_text')->nullable();
            $table->foreign(['submission_id', 'assessment_version_id'], 'fk_answers_submission_version')
                ->references(['id', 'assessment_version_id'])
                ->on('submissions')
                ->restrictOnDelete();
            $table->foreign(['assessment_version_id', 'question_id', 'question_type'], 'fk_answers_question_version_type')
                ->references(['assessment_version_id', 'id', 'type'])
                ->on('questions')
                ->restrictOnDelete();
            $table->foreign(
                ['assessment_version_id', 'question_id', 'selected_option_id'],
                'fk_answers_selected_option',
            )
                ->references(['assessment_version_id', 'question_id', 'id'])
                ->on('question_options')
                ->restrictOnDelete();
            $table->unique(['submission_id', 'question_id']);
            $table->timestamps();
        });

        if (DB::connection()->getDriverName() === 'mysql') {
            DB::statement(
                "ALTER TABLE answers ADD CONSTRAINT chk_answers_response_shape CHECK ((question_type = 'multiple_choice' AND selected_option_id IS NOT NULL AND response_text IS NULL) OR (question_type = 'free_text' AND selected_option_id IS NULL AND response_text IS NOT NULL))",
            );
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('answers');
    }
};
