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
        Schema::table('assessment_versions', function (Blueprint $table) {
            $table->unsignedInteger('lock_version')->default(1);
            $table->timestamp('discarded_at')->nullable();
            $table->index(
                ['assessment_id', 'status', 'discarded_at'],
                'assessment_versions_active_draft_index',
            );
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('assessment_versions', function (Blueprint $table) {
            $table->dropIndex('assessment_versions_active_draft_index');
            $table->dropColumn(['lock_version', 'discarded_at']);
        });
    }
};
