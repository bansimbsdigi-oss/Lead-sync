<?php

namespace Tests\Feature;

use App\Jobs\ProcessLpLead;
use App\Models\Client;
use App\Models\LandingPage;
use App\Models\Lead;
use App\Models\WebhookLog;
use App\Services\LeadFieldExtractor;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/** Audit findings S1-S4, S6, S7 and S9. */
class AuditSecurityIntakeTest extends TestCase
{
    use RefreshDatabase;

    private Client $client;

    private LandingPage $page;

    protected function setUp(): void
    {
        parent::setUp();
        config(['leadsync.grace_minutes' => 5]);
        $this->client = Client::factory()->create();
        $this->page = LandingPage::factory()->for($this->client)->create();
    }

    private function url(): string
    {
        return '/api/webhooks/lp/'.$this->page->lp_key;
    }

    private function raw(string $body, string $type, array $server = [])
    {
        return $this->call('POST', $this->url(), [], [], [], ['CONTENT_TYPE' => $type, ...$server], $body);
    }

    #[Test]
    public function json_posted_as_a_urlencoded_body_is_read(): void
    {
        $this->raw('{"name":"Ravi","email":"ravi@example.com","msg":"a=b&c.d"}', 'application/x-www-form-urlencoded; charset=UTF-8')->assertOk();

        $this->assertSame('ravi@example.com', Lead::sole()->email);
        $this->assertSame('Ravi', WebhookLog::sole()->payload['name']);
    }

    #[Test]
    public function secrets_are_masked_at_any_depth_before_the_submission_is_saved(): void
    {
        $this->postJson($this->url(), [
            'name' => 'Ravi', 'email' => 'ravi@example.com', 'phone' => '9876543210',
            'Confirm Password' => 'hunter2', 'card' => ['number' => '4111111111111111', 'cvv' => '123'],
            'fields' => [
                'field_1' => ['id' => 'field_1', 'type' => 'password', 'title' => 'Secret', 'value' => 'hunter2', 'raw_value' => 'hunter2'],
                'field_2' => ['id' => 'city', 'type' => 'text', 'title' => 'City', 'value' => 'Pune'],
            ],
            'form' => [['name' => 'otp', 'value' => '998877']],
        ])->assertOk();

        $lead = Lead::sole();

        foreach ([WebhookLog::sole()->payload, $lead->raw_payload] as $stored) {
            $json = json_encode($stored);
            $this->assertStringNotContainsString('hunter2', $json);
            $this->assertStringNotContainsString('4111', $json);
            $this->assertStringNotContainsString('998877', $json);
            $this->assertSame('[removed]', $stored['card']['cvv']);
            $this->assertSame('Pune', $stored['fields']['field_2']['value']);
        }

        $this->assertSame(['Ravi', 'ravi@example.com', '919876543210'], [$lead->name, $lead->email, $lead->phone]);
        $fields = app(LeadFieldExtractor::class)->extract($lead->raw_payload);
        $this->assertArrayNotHasKey('confirm_password', $fields);
        $this->assertArrayNotHasKey('card_cvv', $fields);
    }

    #[Test]
    public function stored_payloads_can_be_cleaned_and_again(): void
    {
        $dirty = ['email' => 'a@x.com', 'password' => 'hunter2'];
        $log = WebhookLog::create(['source' => WebhookLog::SOURCE_LP, 'client_id' => $this->client->id, 'payload' => $dirty]);
        $lead = Lead::factory()->create(['client_id' => $this->client->id, 'raw_payload' => $dirty]);
        $updated = $log->updated_at;
        $this->travel(1)->hours();

        $this->artisan('leadsync:redact-stored-payloads')->expectsOutputToContain('1 webhook log(s) and 1 lead(s)')->assertSuccessful();
        $this->artisan('leadsync:redact-stored-payloads')->expectsOutputToContain('0 webhook log(s) and 0 lead(s)')->assertSuccessful();

        $this->assertSame('[removed]', $log->fresh()->payload['password']);
        $this->assertSame('[removed]', $lead->fresh()->raw_payload['password']);
        $this->assertEquals($updated, $log->fresh()->updated_at);
    }

    #[Test]
    public function an_oversized_body_is_refused_and_not_stored(): void
    {
        Queue::fake();
        config(['leadsync.max_lp_body_kb' => 1]);

        $this->postJson($this->url(), ['email' => 'a@x.com', 'note' => str_repeat('x', 2000)])->assertStatus(413);

        $this->assertSame(['_refused' => 'Submission too large.'], WebhookLog::sole()->payload);
        Queue::assertNothingPushed();
    }

    #[Test]
    public function too_many_keys_or_levels_are_refused(): void
    {
        Queue::fake();
        config(['leadsync.max_lp_keys' => 50, 'leadsync.max_lp_depth' => 4]);

        $this->postJson($this->url(), ['email' => 'a@x.com', 'many' => array_fill(0, 60, '')])->assertStatus(422);
        $this->postJson($this->url(), ['email' => 'a@x.com', 'a' => ['b' => ['c' => ['d' => ['e' => 1]]]]])->assertStatus(422);
        $this->postJson('/api/webhooks/leads/'.$this->client->lp_webhook_key, ['many' => array_fill(0, 60, '')])->assertStatus(422);

        Queue::assertNothingPushed();
    }

    #[Test]
    public function an_uploaded_file_does_not_count_towards_the_size_limit(): void
    {
        Queue::fake();
        config(['leadsync.max_lp_body_kb' => 1]);

        $this->call('POST', $this->url(), ['email' => 'a@x.com'], [], ['cv' => UploadedFile::fake()->create('cv.pdf', 500)],
            ['CONTENT_TYPE' => 'multipart/form-data; boundary=x', 'CONTENT_LENGTH' => 600000])->assertOk();

        Queue::assertPushed(ProcessLpLead::class);
    }

    #[Test]
    public function a_webhook_key_in_another_letter_case_is_not_accepted(): void
    {
        // sqlite compares case exactly; make the lookups find any case, as MySQL does.
        LandingPage::addGlobalScope('any-case', fn ($q) => $q->orWhereRaw('lower(lp_key) = ?', [strtolower($this->page->lp_key)]));
        Client::addGlobalScope('any-case', fn ($q) => $q->orWhereRaw('lower(lp_webhook_key) = ?', [strtolower($this->client->lp_webhook_key)]));
        $this->assertNotNull(LandingPage::where('lp_key', strtoupper($this->page->lp_key))->first());

        $this->postJson('/api/webhooks/lp/'.strtoupper($this->page->lp_key), ['email' => 'a@x.com'])->assertNotFound();
        $this->postJson('/api/webhooks/leads/'.strtoupper($this->client->lp_webhook_key), ['email' => 'a@x.com'])->assertNotFound();
        $this->postJson($this->url(), ['email' => 'a@x.com'])->assertOk();
    }

    #[Test]
    public function a_method_field_in_a_form_does_not_change_the_request(): void
    {
        $this->post($this->url(), ['_method' => 'PUT', 'email' => 'a@x.com'])->assertOk();
        $this->raw('{"_method":"DELETE","email":"b@x.com"}', 'application/json')->assertOk();
        $this->post($this->url(), ['email' => 'c@x.com'], ['X-HTTP-Method-Override' => 'PATCH'])->assertOk();

        foreach (WebhookLog::all() as $log) {
            $this->assertArrayNotHasKey('_method', $log->payload);
        }
    }

    #[Test]
    public function half_an_emoji_does_not_make_the_submission_unreadable(): void
    {
        $this->raw('{"name":"Ravi \ud83d","email":"ravi@example.com","ok":"\ud83d\ude00","lit":"\\\\ud83d","low":"\udc00x"}', 'application/json')->assertOk();

        $payload = WebhookLog::sole()->payload;
        $this->assertSame("Ravi \u{FFFD}", $payload['name']);
        $this->assertSame("\u{1F600}", $payload['ok']);
        $this->assertSame('\\ud83d', $payload['lit']);
        $this->assertSame("\u{FFFD}x", $payload['low']);
    }

    #[Test]
    public function a_failed_query_does_not_put_its_values_in_the_error_message(): void
    {
        try {
            DB::insert('insert into no_such_table (email) values (?)', ['secret@example.com']);
            $this->fail('expected a query error');
        } catch (QueryException $e) {
            $this->assertStringNotContainsString('secret@example.com', $e->getMessage());
            $this->assertStringContainsString('no_such_table', $e->getMessage());
        }
    }
}
