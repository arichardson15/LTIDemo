<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('grading_dispatch_outbox', function (Blueprint $table): void {
            $table->uuid('correlation_id')->nullable()->index();
        });
        Schema::table('assessment_completion_outbox', function (Blueprint $table): void {
            $table->uuid('correlation_id')->nullable()->index();
        });
        Schema::table('reporting_outbox', function (Blueprint $table): void {
            $table->uuid('correlation_id')->nullable()->index();
        });
    }

    public function down(): void
    {
        foreach ([
            'grading_dispatch_outbox',
            'assessment_completion_outbox',
            'reporting_outbox',
        ] as $tableName) {
            Schema::table($tableName, function (Blueprint $table): void {
                $table->dropIndex(['correlation_id']);
                $table->dropColumn('correlation_id');
            });
        }
    }
};
