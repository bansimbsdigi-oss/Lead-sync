<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * When the first try of the current sign-up round was sent. Unlike
     * attempt_count it survives a manual Retry (see LeadMatcher). Existing
     * rows stay null: their send history is read instead.
     */
    public function up(): void
    {
        Schema::table('leads', function (Blueprint $table) {
            $table->timestamp('first_sent_at')->nullable()->after('attempt_count');
        });
    }

    public function down(): void
    {
        Schema::table('leads', function (Blueprint $table) {
            $table->dropColumn('first_sent_at');
        });
    }
};
