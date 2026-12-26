<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The history shown on "Sync history". No foreign key on lead_id: the
        // rows stay after the lead is deleted. Pruned after
        // leadsync.keep_lead_history_days (they hold personal data).
        Schema::create('lead_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('client_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('landing_page_id')->nullable()->constrained()->nullOnDelete();
            $table->unsignedBigInteger('lead_id')->nullable()->index();
            $table->string('name')->nullable();
            $table->string('email')->nullable();
            $table->string('phone')->nullable();
            $table->string('event', 20);
            $table->text('detail')->nullable();
            $table->unsignedBigInteger('by_user_id')->nullable();
            $table->dateTime('created_at')->index();
            $table->index(['client_id', 'created_at']);
            $table->index(['event', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('lead_events');
    }
};
