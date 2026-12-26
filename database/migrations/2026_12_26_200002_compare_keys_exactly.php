<?php

use App\Models\LandingPage;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // MySQL's usual collation treats "/resume" and "/résumé", or ids that
        // differ only by case, as equal. SQLite already compares them exactly.
        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            Schema::table('landing_pages', function (Blueprint $table) {
                $table->string('url_key', 191)->nullable()->collation('utf8mb4_bin')->change();
            });
            Schema::table('leads', function (Blueprint $table) {
                $table->string('engageflow_id', 191)->nullable()->collation('utf8mb4_bin')->change();
            });

            foreach (['engageflow_leads', 'used_engageflow_contacts'] as $name) {
                Schema::table($name, function (Blueprint $table) {
                    $table->string('engageflow_id', 191)->collation('utf8mb4_bin')->change();
                });
            }
        }

        // Long addresses used to be cut with nothing to tell them apart. Give
        // their pages the new key, or their next leads would make a new page.
        foreach (DB::table('landing_pages')->whereNotNull('url')->whereNotNull('url_key')->orderBy('id')->get(['id', 'client_id', 'url', 'url_key']) as $page) {
            $key = LandingPage::urlKey($page->url);

            if ($key && $key !== $page->url_key && preg_match('/~[0-9a-f]{8}$/', $key)
                && ! DB::table('landing_pages')->where('client_id', $page->client_id)->where('url_key', $key)->exists()) {
                DB::table('landing_pages')->where('id', $page->id)->update(['url_key' => $key]);
            }
        }
    }

    public function down(): void
    {
        // Exact comparison works with the old code too.
    }
};
