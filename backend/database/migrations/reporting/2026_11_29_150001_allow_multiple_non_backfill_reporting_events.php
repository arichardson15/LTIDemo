<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    protected $connection = 'reporting_admin';

    public function up(): void
    {
        DB::connection('reporting_admin')->statement(
            'DROP INDEX reporting_processed_events_source_key_unique ON reporting_processed_events',
        );
        DB::connection('reporting_admin')->statement(
            'CREATE UNIQUE INDEX uq_reporting_processed_source_key '
            .'ON reporting_processed_events (source_key) WHERE source_key IS NOT NULL',
        );
    }

    public function down(): void
    {
        DB::connection('reporting_admin')->statement(
            'DROP INDEX uq_reporting_processed_source_key ON reporting_processed_events',
        );
        DB::connection('reporting_admin')->statement(
            'CREATE UNIQUE INDEX reporting_processed_events_source_key_unique '
            .'ON reporting_processed_events (source_key)',
        );
    }
};
