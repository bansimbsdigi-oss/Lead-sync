<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * MySQL 5.7 and older MariaDB give a table's first "timestamp not null"
     * column ON UPDATE CURRENT_TIMESTAMP, so any change to the row reset these
     * times. A datetime column never does that. Times already reset stay as
     * they are.
     */
    private const COLUMNS = [
        'lead_sources' => 'submitted_at',
        'engageflow_leads' => 'received_at',
        'sync_attempts' => 'sent_at',
    ];

    public function up(): void
    {
        foreach (self::COLUMNS as $table => $column) {
            Schema::table($table, fn (Blueprint $blueprint) => $blueprint->dateTime($column)->change());
        }
    }

    public function down(): void
    {
        // Going back would bring the problem back; datetime works with the old code too.
    }
};
