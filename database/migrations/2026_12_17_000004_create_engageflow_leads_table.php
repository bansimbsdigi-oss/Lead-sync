<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Our local copy of EngageFlow's leads, filled by EngageFlow's webhook.
     */
    public function up(): void
    {
        Schema::create('engageflow_leads', function (Blueprint $table) {
            $table->id();
            $table->foreignId('client_id')->constrained()->cascadeOnDelete();
            $table->string('engageflow_id', 191); // 191 keeps the unique index within older MariaDB limits
            // Our lead id, if Pabbly saved it into an EngageFlow custom field.
            $table->unsignedBigInteger('lead_ref')->nullable()->index();
            $table->string('name')->nullable();
            $table->string('email')->nullable();
            $table->string('phone', 32)->nullable();
            $table->json('raw_payload')->nullable();
            $table->timestamp('received_at');
            $table->timestamps();

            $table->unique(['client_id', 'engageflow_id']);
            $table->index(['client_id', 'email']);
            $table->index(['client_id', 'phone']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('engageflow_leads');
    }
};
