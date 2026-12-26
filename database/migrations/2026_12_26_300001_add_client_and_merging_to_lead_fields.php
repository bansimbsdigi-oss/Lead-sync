<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('lead_fields', function (Blueprint $table) {
            // Whose form first sent the field: new names are limited per client per day.
            $table->foreignId('client_id')->nullable()->constrained()->nullOnDelete();
            // Set while the stored values are still being moved to "merged_into_id".
            $table->boolean('merging')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('lead_fields', function (Blueprint $table) {
            $table->dropConstrainedForeignId('client_id');
            $table->dropColumn('merging');
        });
    }
};
