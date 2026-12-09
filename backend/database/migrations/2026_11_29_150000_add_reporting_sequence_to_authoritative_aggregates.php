<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('assessments', function (Blueprint $table): void {
            $table->unsignedBigInteger('reporting_sequence')->default(0);
        });

        Schema::table('submissions', function (Blueprint $table): void {
            $table->unsignedBigInteger('reporting_sequence')->default(0);
        });
    }

    public function down(): void
    {
        Schema::table('submissions', function (Blueprint $table): void {
            $table->dropColumn('reporting_sequence');
        });
        Schema::table('assessments', function (Blueprint $table): void {
            $table->dropColumn('reporting_sequence');
        });
    }
};
