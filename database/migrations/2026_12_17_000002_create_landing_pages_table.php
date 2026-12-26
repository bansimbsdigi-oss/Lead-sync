<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('landing_pages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('client_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->string('url')->nullable();
            // Used in the LP webhook URL: /api/webhooks/lp/{lp_key}
            $table->string('lp_key', 64)->unique();
            // LP form field => our field, e.g. {"your_mobile": "phone", "full_name": "name"}
            $table->json('field_mapping')->nullable();
            $table->text('pabbly_webhook_url')->nullable(); // encrypted cast; overrides the client's
            $table->string('list')->nullable();
            $table->string('tag')->nullable();
            $table->string('campaign')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('landing_pages');
    }
};
