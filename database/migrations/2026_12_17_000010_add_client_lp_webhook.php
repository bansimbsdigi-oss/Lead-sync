<?php

use App\Models\LandingPage;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    public function up(): void
    {
        // One landing page webhook per client: /api/webhooks/leads/{lp_webhook_key}
        Schema::table('clients', function (Blueprint $table) {
            $table->string('lp_webhook_key', 64)->nullable()->unique()->after('client_key');
        });

        // Each page's address in a comparable form (host/path), so a lead sent to
        // the client's webhook can be matched to its page.
        Schema::table('landing_pages', function (Blueprint $table) {
            $table->string('url_key', 191)->nullable()->after('url');
            $table->boolean('auto_created')->default(false)->after('is_active');
            $table->unique(['client_id', 'url_key']);
        });

        foreach (DB::table('clients')->whereNull('lp_webhook_key')->pluck('id') as $id) {
            DB::table('clients')->where('id', $id)->update(['lp_webhook_key' => Str::random(40)]);
        }

        // Existing pages: the first page per client and address gets the key.
        $taken = [];
        foreach (DB::table('landing_pages')->whereNotNull('url')->orderBy('id')->get(['id', 'client_id', 'url']) as $page) {
            $key = LandingPage::urlKey($page->url);

            if ($key && ! isset($taken[$page->client_id][$key])) {
                $taken[$page->client_id][$key] = true;
                DB::table('landing_pages')->where('id', $page->id)->update(['url_key' => $key]);
            }
        }
    }

    public function down(): void
    {
        // MySQL dropped its own client_id index when the unique one appeared, and
        // won't drop that one while the foreign key has no other index.
        if (! Schema::hasIndex('landing_pages', ['client_id'])) {
            Schema::table('landing_pages', function (Blueprint $table) {
                $table->index('client_id', 'landing_pages_client_id_foreign');
            });
        }

        Schema::table('landing_pages', function (Blueprint $table) {
            $table->dropUnique(['client_id', 'url_key']);
            $table->dropColumn(['url_key', 'auto_created']);
        });

        Schema::table('clients', function (Blueprint $table) {
            $table->dropUnique(['lp_webhook_key']);
            $table->dropColumn('lp_webhook_key');
        });
    }
};
