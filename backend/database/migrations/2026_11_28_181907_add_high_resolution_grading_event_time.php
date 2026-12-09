<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('grading_events', function (Blueprint $table): void {
            $table->unsignedBigInteger('occurred_at_us')->default(0);
            $table->index(['event_type', 'occurred_at_us'], 'idx_grading_events_type_time_us');
        });
    }

    public function down(): void
    {
        Schema::table('grading_events', function (Blueprint $table): void {
            $table->dropIndex('idx_grading_events_type_time_us');
            $table->dropColumn('occurred_at_us');
        });
    }
};
