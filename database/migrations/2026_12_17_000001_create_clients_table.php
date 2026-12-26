<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('clients', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            // Used in the EngageFlow webhook URL: /api/webhooks/engageflow/{client_key}
            $table->string('client_key', 64)->unique();
            $table->text('engageflow_webhook_secret')->nullable(); // encrypted cast
            $table->text('pabbly_webhook_url')->nullable();        // encrypted cast
            $table->string('notify_channel')->nullable();          // mail / slack / whatsapp
            $table->string('notify_to')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('clients');
    }
};
