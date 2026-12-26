<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Page addresses (percent-encoded non-English ones especially) pass 255
        // characters. SQLite has no length limit, and rebuilding the table there
        // could cascade to its leads, so it is left alone.
        if (DB::getDriverName() === 'sqlite') {
            return;
        }

        Schema::table('landing_pages', function (Blueprint $table) {
            $table->text('url')->nullable()->change();
        });
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'sqlite') {
            return;
        }

        DB::table('landing_pages')->whereRaw('char_length(url) > 255')->update(['url' => DB::raw('left(url, 255)')]);

        Schema::table('landing_pages', function (Blueprint $table) {
            $table->string('url')->nullable()->change();
        });
    }
};
