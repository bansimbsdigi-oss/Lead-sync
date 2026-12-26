<?php

use App\Models\LeadField;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    /** Keeps every field a landing page sends, and a list of the distinct fields. */
    public function up(): void
    {
        Schema::create('lead_fields', function (Blueprint $table) {
            $table->id();
            $key = $table->string('key', 64);
            $matchKey = $table->string('match_key', 64);

            // MySQL's usual collation treats accents and Hindi vowel signs as equal.
            if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
                $key->collation('utf8mb4_bin');
                $matchKey->collation('utf8mb4_bin');
            }

            $table->string('label');
            $table->foreignId('merged_into_id')->nullable()->constrained('lead_fields')->nullOnDelete();
            $table->timestamps();

            $table->unique('key');
            $table->unique('match_key');
        });

        DB::table('lead_fields')->insert(array_map(fn (string $key) => [
            'key' => $key,
            'match_key' => str_replace('_', '', $key),
            'label' => Str::title(str_replace('_', ' ', $key)),
            'created_at' => now(),
            'updated_at' => now(),
        ], LeadField::defaults()));

        Schema::table('leads', function (Blueprint $table) {
            $table->json('fields')->nullable()->after('raw_payload');
        });

        Schema::table('lead_sources', function (Blueprint $table) {
            $table->json('fields')->nullable()->after('lead_id');
        });
    }

    public function down(): void
    {
        Schema::table('leads', function (Blueprint $table) {
            $table->dropColumn('fields');
        });

        Schema::table('lead_sources', function (Blueprint $table) {
            $table->dropColumn('fields');
        });

        Schema::dropIfExists('lead_fields');
    }
};
