<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * EngageFlow's own date for the contact, from its latest webhook. Null if
     * it sent none: received_at is used then (see LeadMatcher).
     */
    public function up(): void
    {
        Schema::table('engageflow_leads', function (Blueprint $table) {
            $table->dateTime('engageflow_at')->nullable()->after('received_at');
        });
    }

    public function down(): void
    {
        Schema::table('engageflow_leads', function (Blueprint $table) {
            $table->dropColumn('engageflow_at');
        });
    }
};
