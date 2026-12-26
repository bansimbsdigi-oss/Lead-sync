<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Matched leads are deleted, so the dashboard counts them here: per
        // client per day, numbers only, no personal data.
        Schema::create('synced_tallies', function (Blueprint $table) {
            $table->id();
            $table->foreignId('client_id')->constrained()->cascadeOnDelete();
            $table->date('day');
            $table->unsignedInteger('count')->default(0);
            $table->timestamps();
            $table->unique(['client_id', 'day']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('synced_tallies');
    }
};
