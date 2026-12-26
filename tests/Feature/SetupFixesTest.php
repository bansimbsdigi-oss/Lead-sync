<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\LandingPage;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/** Setup command input checks, migration rollback, env examples and deploy.sh. */
class SetupFixesTest extends TestCase
{
    use DatabaseMigrations;

    public static function badClientInput(): array
    {
        return [
            'empty name' => [['name' => '  '], 'name can\'t be empty'],
            'bad email' => [['name' => 'X', '--notify-to' => 'not-an-email'], 'valid email'],
            'http pabbly' => [['name' => 'X', '--pabbly' => 'http://connect.pabbly.com/x'], 'https://'],
            'ftp pabbly' => [['name' => 'X', '--pabbly' => 'ftp://example.com/x'], 'https://'],
            'javascript pabbly' => [['name' => 'X', '--pabbly' => 'javascript://alert(1)'], 'https://'],
            'private pabbly' => [['name' => 'X', '--pabbly' => 'https://10.0.0.1/x'], 'private network'],
            'localhost pabbly' => [['name' => 'X', '--pabbly' => 'https://localhost/x'], 'private network'],
        ];
    }

    #[Test]
    #[DataProvider('badClientInput')]
    public function client_create_rejects_bad_input(array $input, string $message): void
    {
        $this->artisan('client:create', $input)->expectsOutputToContain($message)->assertFailed();

        $this->assertDatabaseCount('clients', 0);
    }

    public static function badPageInput(): array
    {
        return [
            'empty name' => [['name' => ''], 'name can\'t be empty'],
            'url without scheme' => [['name' => 'X', '--url' => 'coach.com/a'], '--url'],
            'ftp url' => [['name' => 'X', '--url' => 'ftp://coach.com/a'], '--url'],
            'long url' => [['name' => 'X', '--url' => 'https://coach.com/'.str_repeat('a', 2040)], 'longer than 2048'],
            'http pabbly' => [['name' => 'X', '--pabbly' => 'http://connect.pabbly.com/x'], 'https://'],
            'private pabbly' => [['name' => 'X', '--pabbly' => 'https://10.0.0.1/x'], 'private network'],
            'long pabbly' => [['name' => 'X', '--pabbly' => 'https://example.com/'.str_repeat('a', 2000)], 'longer than 2000'],
            'bad map' => [['name' => 'X', '--map' => ['mobile=telephone']], 'Bad --map'],
        ];
    }

    #[Test]
    #[DataProvider('badPageInput')]
    public function lp_create_rejects_bad_input(array $input, string $message): void
    {
        $client = Client::factory()->create();

        $this->artisan('lp:create', ['client' => $client->id] + $input)->expectsOutputToContain($message)->assertFailed();

        $this->assertDatabaseCount('landing_pages', 0);
    }

    #[Test]
    public function lp_create_explains_a_duplicate_page_address(): void
    {
        $client = Client::factory()->create();
        $this->artisan('lp:create', ['client' => $client->id, 'name' => 'First', '--url' => 'https://coach.com/webinar'])->assertSuccessful();

        $this->artisan('lp:create', ['client' => $client->id, 'name' => 'Again', '--url' => 'http://www.coach.com/webinar/?utm=fb'])
            ->expectsOutputToContain('already has a landing page with that address')
            ->assertFailed();
        $this->assertDatabaseCount('landing_pages', 1);

        // Another client may use the same address.
        $this->artisan('lp:create', ['client' => Client::factory()->create()->id, 'name' => 'Other', '--url' => 'https://coach.com/webinar'])->assertSuccessful();
    }

    #[Test]
    public function lp_create_accepts_a_long_page_address(): void
    {
        $url = 'https://coach.com/'.str_repeat('a', 400);

        $this->artisan('lp:create', ['client' => Client::factory()->create()->id, 'name' => 'Long', '--url' => $url])->assertSuccessful();

        $this->assertSame($url, LandingPage::sole()->url);
    }

    #[Test]
    public function migrations_8_and_10_roll_back_and_run_again(): void
    {
        $page = LandingPage::factory()->create();
        $eight = require database_path('migrations/2026_12_17_000008_add_contact_and_indexes_for_low_fixes.php');
        $ten = require database_path('migrations/2026_12_17_000010_add_client_lp_webhook.php');

        // Twice: the index added by the first rollback must not break the second.
        foreach ([1, 2] as $round) {
            $ten->down();
            $eight->down();

            $this->assertFalse(Schema::hasColumn('landing_pages', 'url_key'));
            $this->assertFalse(Schema::hasColumn('lead_sources', 'email'));
            // The foreign keys keep an index of their own (MySQL requires one).
            $this->assertTrue(Schema::hasIndex('landing_pages', ['client_id']));
            $this->assertTrue(Schema::hasIndex('webhook_logs', ['client_id']));

            $eight->up();
            $ten->up();

            $this->assertTrue(Schema::hasIndex('landing_pages', ['client_id', 'url_key'], 'unique'));
            $this->assertTrue(Schema::hasIndex('webhook_logs', ['client_id', 'source', 'created_at']));
        }

        $this->assertModelExists($page);
    }

    #[Test]
    public function both_env_examples_list_every_lead_sync_setting(): void
    {
        preg_match_all("/env\('(LEADSYNC_[A-Z_]+)'/", file_get_contents(config_path('leadsync.php')), $keys);

        foreach (['.env.example', '.env.production.example'] as $file) {
            $example = file_get_contents(base_path($file));

            foreach ($keys[1] as $key) {
                $this->assertMatchesRegularExpression("/^{$key}=/m", $example, "{$key} is missing from {$file}");
            }
        }
    }

    #[Test]
    public function the_deploy_script_reports_any_failed_step(): void
    {
        $script = file_get_contents(base_path('deploy.sh'));

        // An EXIT trap also sees failures inside composer_run; an ERR trap does not.
        $this->assertStringContainsString('trap on_exit EXIT', $script);
        $this->assertStringContainsString('DEPLOY FAILED at step: $STEP', $script);
        // A failed final check is not a failed step: no go-back advice.
        $this->assertMatchesRegularExpression('/The new code is live; fix the listed items\." >&2\s+FINISHED=1/', $script);
    }
}
