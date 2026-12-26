<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('leads', function (Blueprint $table) {
            $table->id(); // also sent to Pabbly as "lead_id"
            $table->foreignId('client_id')->constrained()->cascadeOnDelete();
            $table->foreignId('landing_page_id')->nullable()->constrained()->nullOnDelete(); // first LP
            $table->string('name')->nullable();
            $table->string('email')->nullable();
            $table->string('phone', 32)->nullable();
            $table->json('raw_payload')->nullable();
            $table->string('status', 16)->default('pending');
            $table->unsignedTinyInteger('attempt_count')->default(0);
            $table->timestamp('next_check_at')->nullable();
            $table->string('engageflow_id', 191)->nullable();
            $table->timestamp('synced_at')->nullable();
            $table->timestamp('notified_at')->nullable();
            $table->timestamps();

            $table->index(['client_id', 'email']);
            $table->index(['client_id', 'phone']);
            $table->index(['status', 'next_check_at']);
        });

        Schema::create('lead_sources', function (Blueprint $table) {
            $table->id();
            $table->foreignId('lead_id')->constrained()->cascadeOnDelete();
            $table->foreignId('landing_page_id')->constrained()->cascadeOnDelete();
            $table->timestamp('submitted_at');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('lead_sources');
        Schema::dropIfExists('leads');
    }
};
