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
        Schema::create('questions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('assessment_version_id')
                ->constrained()
                ->cascadeOnDelete();
            $table->string('type', 20);
            $table->text('prompt');
            $table->text('grading_guide')->nullable();
            $table->decimal('points', 8, 2)->default(1.00);
            $table->unsignedSmallInteger('position');
            $table->boolean('is_required')->default(true);
            $table->unique(['assessment_version_id', 'position']);
            $table->unique(['assessment_version_id', 'id']);
            $table->unique(['assessment_version_id', 'id', 'type'], 'uq_questions_version_id_type');
            $table->index(['assessment_version_id', 'type']);
            $table->timestamps();
        });

        if (DB::connection()->getDriverName() === 'mysql') {
            DB::statement(
                "ALTER TABLE questions ADD CONSTRAINT chk_questions_type CHECK (type IN ('multiple_choice', 'free_text'))",
            );
            DB::statement(
                'ALTER TABLE questions ADD CONSTRAINT chk_questions_points CHECK (points > 0)',
            );
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('questions');
    }
};
