<?php

use App\Models\Client;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * A client with no Pabbly address (its own, or on a landing page) has nowhere
 * to send: each lead would use up its tries and be marked Failed. New clients
 * like that start on hold; this puts the existing ones on hold too. Adding
 * the address releases the hold.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('clients')
            ->where('hold_sends', false)
            ->whereNull('pabbly_webhook_url')
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('landing_pages')
                ->whereColumn('landing_pages.client_id', 'clients.id')
                ->whereNotNull('landing_pages.pabbly_webhook_url'))
            ->update(['hold_sends' => true, 'hold_reason' => Client::NO_PABBLY_HOLD]);
    }

    public function down(): void
    {
        // Nothing to undo: release the hold in the admin panel.
    }
};
