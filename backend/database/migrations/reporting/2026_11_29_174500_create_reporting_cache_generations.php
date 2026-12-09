<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    protected $connection = 'reporting_admin';

    public function up(): void
    {
        Schema::connection('reporting_admin')->create('reporting_cache_generations', function (Blueprint $table): void {
            $table->string('scope_key', 255)->primary();
            $table->bigInteger('generation')->default(0);
            $table->dateTime('updated_at', 6);
        });

        DB::connection('reporting_admin')->table('reporting_cache_generations')->insert([
            'scope_key' => 'global',
            'generation' => 0,
            'updated_at' => now('UTC'),
        ]);
    }

    public function down(): void
    {
        Schema::connection('reporting_admin')->dropIfExists('reporting_cache_generations');
    }
};
