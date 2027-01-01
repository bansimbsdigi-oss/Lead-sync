<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * For the limit on waiting for EngageFlow: when each client was last heard from
 * (webhook logs are pruned), and when a lead's wait last started over.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('clients', fn (Blueprint $table) => $table->dateTime('engageflow_last_heard_at')->nullable());
        Schema::table('leads', fn (Blueprint $table) => $table->dateTime('wait_restarted_at')->nullable());

        $heard = DB::table('webhook_logs')
            ->where('source', 'engageflow')
            ->whereNotNull('client_id')
            ->groupBy('client_id')
            ->selectRaw('client_id, max(created_at) as heard_at')
            ->get();

        foreach ($heard as $row) {
            DB::table('clients')->where('id', $row->client_id)->update(['engageflow_last_heard_at' => $row->heard_at]);
        }
    }

    public function down(): void
    {
        Schema::table('clients', fn (Blueprint $table) => $table->dropColumn('engageflow_last_heard_at'));
        Schema::table('leads', fn (Blueprint $table) => $table->dropColumn('wait_restarted_at'));
    }
};
