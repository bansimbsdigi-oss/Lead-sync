<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Each sign-up's own email and phone, so a repeat sign-up with new
        // details is kept and still matched.
        Schema::table('lead_sources', function (Blueprint $table) {
            $table->string('email')->nullable()->after('landing_page_id');
            $table->string('phone', 32)->nullable()->after('email');
            $table->index('email');
            $table->index('phone');
        });

        // Dashboard counts and the leads list (sorted by newest).
        Schema::table('leads', function (Blueprint $table) {
            $table->index('created_at');
            $table->index('synced_at');
        });

        // "Last webhook" per client on the dashboard and client page.
        Schema::table('webhook_logs', function (Blueprint $table) {
            $table->index(['client_id', 'source', 'created_at']);
        });
    }

    public function down(): void
    {
        // MySQL dropped its own client_id index when the one below appeared, and
        // won't drop that one while the foreign key has no other index.
        if (! Schema::hasIndex('webhook_logs', ['client_id'])) {
            Schema::table('webhook_logs', function (Blueprint $table) {
                $table->index('client_id', 'webhook_logs_client_id_foreign');
            });
        }

        Schema::table('webhook_logs', function (Blueprint $table) {
            $table->dropIndex(['client_id', 'source', 'created_at']);
        });

        Schema::table('leads', function (Blueprint $table) {
            $table->dropIndex(['created_at']);
            $table->dropIndex(['synced_at']);
        });

        Schema::table('lead_sources', function (Blueprint $table) {
            $table->dropIndex(['email']);
            $table->dropIndex(['phone']);
            $table->dropColumn(['email', 'phone']);
        });
    }
};
