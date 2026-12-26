<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // EngageFlow contacts that have already confirmed a lead: they can't
        // confirm a later sign-up that was never sent. Ids only, no personal
        // data (the contact's record itself is deleted with the lead).
        Schema::create('used_engageflow_contacts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('client_id')->constrained()->cascadeOnDelete();
            $table->string('engageflow_id', 191);
            $table->timestamp('created_at')->nullable();
            $table->unique(['client_id', 'engageflow_id']);
        });

        // Leads already matched and kept ("Synced").
        DB::table('used_engageflow_contacts')->insertOrIgnoreUsing(
            ['client_id', 'engageflow_id', 'created_at'],
            DB::table('leads')->select('client_id', 'engageflow_id', 'synced_at')->whereNotNull('engageflow_id'),
        );
    }

    public function down(): void
    {
        Schema::dropIfExists('used_engageflow_contacts');
    }
};
