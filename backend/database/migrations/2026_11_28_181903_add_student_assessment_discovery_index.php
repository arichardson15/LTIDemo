<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('assessment_versions', function (Blueprint $table): void {
            $table->index(
                ['status', 'language_code', 'assessment_id', 'version_number'],
                'idx_assessment_versions_student_discovery',
            );
        });
    }

    public function down(): void
    {
        Schema::table('assessment_versions', function (Blueprint $table): void {
            $table->dropIndex('idx_assessment_versions_student_discovery');
        });
    }
};
