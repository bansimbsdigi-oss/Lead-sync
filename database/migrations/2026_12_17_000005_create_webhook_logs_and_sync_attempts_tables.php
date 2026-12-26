<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Every incoming webhook, saved raw before processing, so nothing is lost.
        Schema::create('webhook_logs', function (Blueprint $table) {
            $table->id();
            $table->string('source', 16); // lp / engageflow
            $table->foreignId('client_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('landing_page_id')->nullable()->constrained()->nullOnDelete();
            $table->json('headers')->nullable();
            $table->json('payload')->nullable();
            $table->string('ip', 45)->nullable();
            $table->timestamp('processed_at')->nullable();
            $table->text('error')->nullable();
            $table->timestamps();

            $table->index(['source', 'created_at']);
        });

        // Every send to Pabbly.
        Schema::create('sync_attempts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('lead_id')->constrained()->cascadeOnDelete();
            $table->unsignedTinyInteger('attempt_no');
            $table->text('pabbly_url_used')->nullable(); // encrypted cast
            $table->json('request_payload')->nullable();
            $table->unsignedSmallInteger('status_code')->nullable();
            $table->text('response_body')->nullable();
            $table->text('error')->nullable();
            $table->timestamp('sent_at');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sync_attempts');
        Schema::dropIfExists('webhook_logs');
    }
};
