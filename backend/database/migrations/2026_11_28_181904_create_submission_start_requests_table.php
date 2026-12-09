<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('submission_start_requests', function (Blueprint $table): void {
            $table->unsignedBigInteger('student_id');
            $table->unsignedBigInteger('assessment_id');
            $table->unsignedBigInteger('submission_id');
            $table->uuid('request_uuid');
            $table->timestamp('created_at')->useCurrent();
            $table->foreign('student_id')->references('id')->on('users')->restrictOnDelete();
            $table->foreign('assessment_id')->references('id')->on('assessments')->restrictOnDelete();
            $table->foreign(
                ['submission_id', 'student_id', 'assessment_id'],
                'fk_start_requests_submission_owner',
            )
                ->references(['id', 'student_id', 'assessment_id'])
                ->on('submissions')
                ->cascadeOnDelete();
            $table->primary(
                ['student_id', 'assessment_id', 'request_uuid'],
                'pk_submission_start_requests',
            );
            $table->index('submission_id', 'idx_start_requests_submission');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('submission_start_requests');
    }
};
