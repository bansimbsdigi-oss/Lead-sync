<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\LandingPage;
use App\Models\Lead;
use App\Models\WebhookLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/** Intake bugs A-1 to A-17 and B-4: see TEST_REPORT.md. */
class IntakeFixesTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'intake-secret-123';

    private Client $client;

    private LandingPage $webinar;

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake();
        config(['leadsync.auto_pages_per_day' => 20]);
        $this->client = Client::factory()->create(['engageflow_webhook_secret' => self::SECRET]);
        $this->webinar = LandingPage::factory()->for($this->client)->create(['url' => 'https://coach.com/webinar']);
    }

    private function send(array $data, array $headers = [])
    {
        return $this->postJson($this->lpUrl(), $data, $headers);
    }

    private function lpUrl(): string
    {
        return '/api/webhooks/leads/'.$this->client->lp_webhook_key;
    }

    private function efUrl(): string
    {
        return '/api/webhooks/engageflow/'.$this->client->client_key;
    }

    private function raw(string $url, string $body, ?string $type, array $headers = [])
    {
        $server = $this->transformHeadersToServerVars($headers + ['Accept' => 'application/json']);
        $server['CONTENT_TYPE'] = $type ?? '';

        return $this->call('POST', $url, [], [], [], $server, $body);
    }

    #[Test]
    public function an_elementor_advanced_data_submission_is_understood(): void
    {
        $this->post($this->lpUrl(), [
            'form' => ['id' => 'abc', 'name' => 'New Form'],
            'fields' => [
                'name' => ['id' => 'name', 'type' => 'text', 'title' => 'Name', 'value' => 'Ravi Kumar', 'raw_value' => 'Ravi Kumar'],
                'field_1a' => ['id' => 'field_1a', 'type' => 'email', 'title' => 'Where can we write?', 'value' => 'ravi@example.com'],
                'field_2b' => ['id' => 'field_2b', 'type' => 'tel', 'title' => 'Reach you on', 'value' => '9876543210'],
            ],
            'meta' => ['page_url' => ['title' => 'Page URL', 'value' => 'https://coach.com/webinar']],
        ])->assertOk();

        $lead = Lead::sole();
        $this->assertSame(['Ravi Kumar', 'ravi@example.com', '919876543210'], [$lead->name, $lead->email, $lead->phone]);
        $this->assertSame($this->webinar->id, $lead->landing_page_id);
    }

    #[Test]
    public function a_page_mapping_can_name_an_elementor_field_by_id_or_title(): void
    {
        $this->webinar->update(['field_mapping' => ['field_9z' => 'phone', 'your email id' => 'email']]);

        $this->send([
            'fields' => [
                'phone' => ['value' => '9000000001'],
                'field_9z' => ['value' => '9876543210'],
                'field_3c' => ['title' => 'Your Email ID', 'value' => 'a@example.com'],
                'page_url' => ['value' => 'https://coach.com/webinar'],
            ],
        ])->assertOk();

        $lead = Lead::sole();
        $this->assertSame(['a@example.com', '919876543210'], [$lead->email, $lead->phone]);
        $this->assertSame($this->webinar->id, $lead->landing_page_id);
    }

    #[Test]
    public function an_unusable_value_does_not_hide_a_good_one(): void
    {
        $this->send(['phone' => 'na', 'mobile' => '9876543210', 'email' => '-', 'your_email' => 'r@example.com'])->assertOk();

        $this->assertSame(['r@example.com', '919876543210'], [Lead::sole()->email, Lead::sole()->phone]);
    }

    #[Test]
    public function an_unusable_mapped_value_falls_back_to_common_names(): void
    {
        $this->webinar->update(['field_mapping' => ['tel' => 'phone', 'work' => 'email']]);

        $this->postJson('/api/webhooks/lp/'.$this->webinar->lp_key, [
            'tel' => 'na', 'mobile' => '9876543210', 'work' => '-', 'email' => 'a@example.com',
        ])->assertOk();

        $this->assertSame(['a@example.com', '919876543210'], [Lead::sole()->email, Lead::sole()->phone]);
    }

    #[Test]
    public function mapping_keys_match_field_names_loosely_and_literal_dots_first(): void
    {
        $this->webinar->update(['field_mapping' => ['Your Cell' => 'phone', 'mail.id' => 'email']]);

        $this->post('/api/webhooks/lp/'.$this->webinar->lp_key, ['your_cell' => '9876543210', 'mail_id' => 'a@example.com'])->assertOk();

        $this->assertSame(['a@example.com', '919876543210'], [Lead::sole()->email, Lead::sole()->phone]);
    }

    public static function looseTypes(): array
    {
        return ['text/plain' => ['text/plain;charset=UTF-8'], 'none' => [null]];
    }

    #[Test]
    #[DataProvider('looseTypes')]
    public function json_is_accepted_without_a_json_content_type(?string $type): void
    {
        $this->raw($this->lpUrl().'?utm=fb', '{"email":"a@example.com"}', $type)->assertOk();

        $this->assertSame('a@example.com', Lead::sole()->email);
        $this->assertSame(['email' => 'a@example.com'], WebhookLog::sole()->payload);
    }

    #[Test]
    public function a_query_string_never_replaces_an_unreadable_body(): void
    {
        $this->raw($this->lpUrl().'?utm=fb', '{"email":', 'application/json')->assertStatus(422);
        $this->raw('/api/webhooks/lp/'.$this->webinar->lp_key.'?utm=fb', 'oops', 'text/plain')->assertStatus(422);
        $this->raw($this->efUrl().'?a=1', '{"email":', 'application/json', ['X-Webhook-Secret' => self::SECRET])->assertStatus(422);

        $this->assertSame(0, Lead::count());
        $this->assertSame(2, WebhookLog::count()); // the landing page ones, kept for recovery
        $log = WebhookLog::oldest('id')->first();
        $this->assertSame(['_unreadable_body' => '{"email":'], $log->payload);
        $this->assertNotNull($log->processed_at);
        $this->assertNotNull($log->error);
    }

    #[Test]
    public function a_byte_order_mark_and_one_bad_byte_do_not_spoil_a_json_body(): void
    {
        $this->raw($this->lpUrl(), "\xEF\xBB\xBF{\"name\":\"रवि Jos\xE9\",\"email\":\"a@example.com\"}", 'application/json')->assertOk();

        $this->assertSame('रवि José', Lead::sole()->name);
    }

    #[Test]
    public function a_number_too_large_to_store_does_not_crash_either_webhook(): void
    {
        $this->raw($this->lpUrl(), '{"email":"a@example.com","x":1e999}', 'application/json')->assertOk();
        $this->raw($this->efUrl(), '{"email":"b@example.com","x":-1e999}', 'application/json', ['X-Webhook-Secret' => self::SECRET])->assertOk();

        $this->assertSame(1, Lead::count());
    }

    #[Test]
    public function a_very_long_page_address_is_saved_and_cut_to_size(): void
    {
        $this->send(['email' => 'a@example.com', 'page_url' => 'https://coach.com/'.str_repeat('a', 3000)])->assertOk();

        $page = Lead::sole()->landingPage;
        $this->assertSame(2048, strlen($page->url));
        $this->assertSame(191, strlen($page->url_key));
    }

    #[Test]
    public function a_badly_encoded_page_address_is_stored_as_valid_text(): void
    {
        $this->send(['email' => 'a@example.com', 'page_url' => 'https://coach.com/%E9'])->assertOk();

        $page = Lead::sole()->landingPage;
        $this->assertSame('coach.com/é', $page->url_key);
        $this->assertTrue(mb_check_encoding($page->name.$page->url, 'UTF-8'));
    }

    #[Test]
    public function a_failure_while_finding_the_page_does_not_lose_the_lead(): void
    {
        LandingPage::creating(function (LandingPage $page) {
            if ($page->url_key !== LandingPage::UNKNOWN_KEY) {
                throw new \RuntimeException('value too long');
            }
        });

        $this->send(['email' => 'a@example.com', 'page_url' => 'https://coach.com/new'])->assertOk();

        $this->assertSame(LandingPage::UNKNOWN_KEY, Lead::sole()->landingPage->url_key);
    }

    #[Test]
    public function only_web_addresses_are_taken_as_page_addresses(): void
    {
        $this->send(['email' => 'a@example.com', 'page_url' => 'javascript://coach.com/%0aalert(1)'])->assertOk();
        $this->send(['email' => 'b@example.com', 'page_url' => 'data://text.html/x'])->assertOk();

        $this->assertSame(0, LandingPage::where('url', 'not like', 'http%')->count());
        $this->assertSame(2, LandingPage::where('url_key', LandingPage::UNKNOWN_KEY)->sole()->leads()->count());
    }

    #[Test]
    public function url_and_referrer_fields_only_count_for_the_clients_own_sites(): void
    {
        $this->send(
            ['email' => 'a@example.com', 'referrer' => 'https://l.facebook.com/', 'url' => 'www.mybakery.com'],
            ['Referer' => 'https://coach.com/webinar'],
        )->assertOk();
        $this->send(['email' => 'b@example.com', 'url' => 'https://coach.com/webinar'], ['Referer' => 'https://coach.com/'])->assertOk();

        $this->assertSame(2, $this->webinar->leads()->count());
        $this->assertSame(1, LandingPage::count());
    }

    #[Test]
    public function a_home_page_lead_is_not_filed_under_the_only_sub_page(): void
    {
        $this->send(['email' => 'a@example.com', 'page_url' => 'https://coach.com/'])->assertOk();

        $this->assertSame('coach.com', Lead::sole()->landingPage->url_key);
    }

    #[Test]
    public function a_url_field_counts_when_it_is_on_the_site_that_posted(): void
    {
        $this->send(['email' => 'a@example.com', 'url' => 'https://new.com/offer'], ['Referer' => 'https://www.new.com/'])->assertOk();
        $this->send(['email' => 'b@example.com', 'url' => 'https://new2.com/offer'], ['Origin' => 'https://new2.com'])->assertOk();

        $this->assertSame(['new.com/offer', 'new2.com/offer'], Lead::orderBy('id')->get()->map(fn ($l) => $l->landingPage->url_key)->all());
    }

    #[Test]
    public function an_automatic_home_page_does_not_take_header_only_leads_from_the_set_up_page(): void
    {
        $this->send(['email' => 'a@example.com', 'page_url' => 'https://coach.com/'])->assertOk();
        $this->send(['email' => 'b@example.com'], ['Origin' => 'https://coach.com'])->assertOk();

        $this->assertSame('b@example.com', $this->webinar->leads()->sole()->email);
    }

    #[Test]
    public function calls_with_a_wrong_secret_do_not_use_up_the_engageflow_limit(): void
    {
        config(['leadsync.engageflow_rate_limit' => 2, 'leadsync.webhook_rate_limit' => 3]);

        foreach (range(1, 3) as $i) {
            $this->postJson($this->efUrl(), ['id' => 1])->assertUnauthorized();
        }
        $this->postJson($this->efUrl(), ['id' => 1])->assertTooManyRequests(); // guessing is still limited

        $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.2'])
            ->postJson($this->efUrl(), ['id' => 1], ['X-Webhook-Secret' => self::SECRET])->assertOk();
    }

    #[Test]
    public function an_array_as_the_query_secret_is_refused(): void
    {
        config(['leadsync.engageflow.allow_query_secret' => true]);

        $this->postJson($this->efUrl().'?secret[]=x', ['id' => 1])->assertUnauthorized();
    }
}
