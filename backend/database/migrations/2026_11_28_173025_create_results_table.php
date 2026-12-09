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
        Schema::create('results', function (Blueprint $table) {
            $table->id();
            $table->foreignId('submission_id')->constrained()->restrictOnDelete();
            $table->unsignedInteger('revision');
            $table->decimal('score', 10, 2);
            $table->decimal('max_score', 10, 2);
            $table->string('proficiency_level', 2);
            $table->string('grading_method', 12);
            $table->string('grading_version', 64);
            $table->foreignId('graded_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('graded_at');
            $table->timestamp('created_at')->useCurrent();
            $table->unique(['submission_id', 'revision']);
        });

        if (DB::connection()->getDriverName() === 'mysql') {
            DB::statement(
                'ALTER TABLE results ADD CONSTRAINT chk_results_score_range CHECK (max_score > 0 AND score >= 0 AND score <= max_score)',
            );
            DB::statement(
                "ALTER TABLE results ADD CONSTRAINT chk_results_level CHECK (proficiency_level IN ('A1', 'A2', 'B1', 'B2', 'C1', 'C2'))",
            );
            DB::statement(
                "ALTER TABLE results ADD CONSTRAINT chk_results_method_attribution CHECK ((grading_method = 'automated' AND graded_by IS NULL) OR (grading_method = 'manual' AND graded_by IS NOT NULL))",
            );
            DB::statement(
                "ALTER TABLE results ADD CONSTRAINT chk_results_method CHECK (grading_method IN ('automated', 'manual'))",
            );
            DB::statement(
                'ALTER TABLE results ADD CONSTRAINT chk_results_revision CHECK (revision > 0)',
            );
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('results');
    }
};
