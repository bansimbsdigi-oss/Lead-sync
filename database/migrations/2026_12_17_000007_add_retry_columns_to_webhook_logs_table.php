<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('webhook_logs', function (Blueprint $table) {
            $table->unsignedTinyInteger('retries')->default(0)->after('error');
            $table->timestamp('gave_up_at')->nullable()->after('retries');
            $table->index(['processed_at', 'gave_up_at']);
        });
    }

    public function down(): void
    {
        Schema::table('webhook_logs', function (Blueprint $table) {
            $table->dropIndex(['processed_at', 'gave_up_at']);
            $table->dropColumn(['retries', 'gave_up_at']);
        });
    }
};
