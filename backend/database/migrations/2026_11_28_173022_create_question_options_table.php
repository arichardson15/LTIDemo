<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('question_options', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('assessment_version_id');
            $table->unsignedBigInteger('question_id');
            $table->text('option_text');
            $table->unsignedSmallInteger('position');
            $table->boolean('is_correct')->default(false);
            $table->foreign(['assessment_version_id', 'question_id'], 'fk_options_question_version')
                ->references(['assessment_version_id', 'id'])
                ->on('questions')
                ->cascadeOnDelete();
            $table->unique(['question_id', 'position']);
            $table->unique(
                ['assessment_version_id', 'question_id', 'id'],
                'uq_options_version_question_id',
            );
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('question_options');
    }
};
