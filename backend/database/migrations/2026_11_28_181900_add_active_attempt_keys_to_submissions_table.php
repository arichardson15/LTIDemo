<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $duplicateActiveAttempt = DB::table('submissions')
            ->select(['student_id', 'assessment_id'])
            ->where('status', 'in_progress')
            ->groupBy(['student_id', 'assessment_id'])
            ->havingRaw('COUNT(*) > 1')
            ->first();

        if ($duplicateActiveAttempt !== null) {
            throw new RuntimeException(
                'Cannot add active-attempt uniqueness: resolve existing duplicate in-progress submissions first.',
            );
        }

        Schema::table('submissions', function (Blueprint $table): void {
            $table->unsignedBigInteger('active_student_id')->nullable();
            $table->unsignedBigInteger('active_assessment_id')->nullable();
            $table->unique(
                ['id', 'student_id', 'assessment_id'],
                'uq_submissions_id_student_assessment',
            );
        });

        DB::table('submissions')
            ->where('status', 'in_progress')
            ->update([
                'active_student_id' => DB::raw('student_id'),
                'active_assessment_id' => DB::raw('assessment_id'),
            ]);

        Schema::table('submissions', function (Blueprint $table): void {
            $table->unique(
                ['active_student_id', 'active_assessment_id'],
                'uq_submissions_one_active_attempt',
            );
        });

        if (DB::connection()->getDriverName() === 'mysql') {
            DB::statement(
                "ALTER TABLE submissions ADD CONSTRAINT chk_submissions_active_keys CHECK ((status = 'in_progress' AND active_student_id IS NOT NULL AND active_assessment_id IS NOT NULL AND active_student_id = student_id AND active_assessment_id = assessment_id) OR (status <> 'in_progress' AND active_student_id IS NULL AND active_assessment_id IS NULL))",
            );
        }
    }

    public function down(): void
    {
        if (DB::connection()->getDriverName() === 'mysql') {
            DB::statement('ALTER TABLE submissions DROP CHECK chk_submissions_active_keys');
        }

        Schema::table('submissions', function (Blueprint $table): void {
            $table->dropUnique('uq_submissions_one_active_attempt');
            $table->dropUnique('uq_submissions_id_student_assessment');
            $table->dropColumn(['active_student_id', 'active_assessment_id']);
        });
    }
};
