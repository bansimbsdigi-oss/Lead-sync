<?php

use App\Models\Client;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The "no Pabbly address" hold is recognised by its text (Client::NO_PABBLY_HOLD),
 * which was reworded: holds saved with the old text get the new one.
 */
return new class extends Migration
{
    private const OLD = 'No Pabbly webhook address is set yet. Add it and the waiting leads are sent.';

    public function up(): void
    {
        DB::table('clients')->where('hold_reason', self::OLD)->update(['hold_reason' => Client::NO_PABBLY_HOLD]);
    }

    public function down(): void
    {
        DB::table('clients')->where('hold_reason', Client::NO_PABBLY_HOLD)->update(['hold_reason' => self::OLD]);
    }
};
