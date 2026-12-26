<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\LandingPage;
use App\Models\Lead;
use App\Models\LeadField;
use App\Models\LeadSource;
use App\Services\PabblyClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Sleep;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/** Every field a landing page sends is kept, listed once, and sent to Pabbly. */
class LeadFieldsTest extends TestCase
{
    use RefreshDatabase;

    private Client $client;

    private LandingPage $page;

    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeSecond();
        config(['leadsync.grace_minutes' => 5]);
        $this->client = Client::factory()->create();
        $this->page = LandingPage::factory()->for($this->client)->create();
    }

    private function submit(array $data, ?LandingPage $page = null): void
    {
        $this->postJson('/api/webhooks/lp/'.($page ?? $this->page)->lp_key, $data)->assertOk();
    }

    /** @return array<string, string> the fields of a lead made from this submission */
    private function fieldsOf(array $data): array
    {
        $this->submit(['email' => 'a@x.com', ...$data]);

        return Lead::sole()->fields ?? [];
    }

    #[Test]
    public function the_utm_fields_are_listed_from_the_start(): void
    {
        $this->assertSame(LeadField::defaults(), LeadField::orderBy('id')->pluck('key')->all());

        $this->assertSame(['utm_source' => 'fb', 'utm_id' => '7'], $this->fieldsOf(['utmsource' => 'fb', 'UTM ID' => '7']));
        $this->assertDatabaseCount('lead_fields', 8);
    }

    #[Test]
    public function spellings_of_one_field_make_one_registry_row_across_clients_and_pages(): void
    {
        $other = LandingPage::factory()->create();

        foreach (['Business Type', 'business_type', 'businessType', 'Business-Type', 'businesstype'] as $i => $name) {
            $this->submit(['email' => "a{$i}@x.com", $name => 'coach'], $i % 2 ? $other : $this->page);
        }

        $field = LeadField::where('match_key', 'businesstype')->sole();
        $this->assertSame('business_type', $field->key);
        $this->assertSame('Business Type', $field->label);
        $this->assertDatabaseCount('lead_fields', 9);
        $this->assertSame(5, Lead::all()->filter(fn (Lead $lead) => $lead->fieldValue('business_type') === 'coach')->count());
    }

    #[Test]
    public function fields_are_stored_on_the_lead_and_on_the_sign_up(): void
    {
        $this->submit(['name' => 'Ravi', 'email' => 'a@x.com', 'phone' => '9876543210', 'utm_source' => 'fb', 'City' => ' Pune ']);

        $expected = ['utm_source' => 'fb', 'city' => 'Pune'];
        $this->assertEquals($expected, Lead::sole()->fields);
        $this->assertEquals($expected, LeadSource::sole()->fields);
        $this->assertSame('Pune', Lead::sole()->fieldValue('city'));
        $this->assertNull(Lead::sole()->fieldValue('missing'));
    }

    #[Test]
    public function a_lead_without_email_or_phone_keeps_its_fields(): void
    {
        $this->submit(['city' => 'Pune']);

        $this->assertSame(['city' => 'Pune'], Lead::sole()->fields);
    }

    #[Test]
    public function form_urlencoded_posts_are_read(): void
    {
        $this->post('/api/webhooks/lp/'.$this->page->lp_key, [
            'your_email' => 'a@x.com', 'utm_campaign' => 'dec', 'goals' => ['fitness', 'sleep'],
            // A real upload object: Laravel's fake one can't be saved as JSON.
            'resume' => new UploadedFile(__FILE__, 'cv.pdf', null, null, true),
        ])->assertOk();

        $this->assertEquals(['utm_campaign' => 'dec', 'goals' => 'fitness, sleep'], Lead::sole()->fields);
    }

    #[Test]
    public function elementor_advanced_data_is_read_by_title(): void
    {
        $entry = fn (string $id, string $type, string $title, mixed $value) => compact('id', 'type', 'title', 'value') + ['raw_value' => $value];

        $this->submit(['fields' => [
            'email' => $entry('email', 'email', 'Email', 'a@x.com'),
            'field_1' => $entry('field_1', 'text', 'Your City', 'Pune'),
            'field_2' => $entry('field_2', 'text', '', 'no title'),
            'field_3' => $entry('field_3', 'password', 'Secret word', 'hunter2'),
            'first' => $entry('first_name', 'text', 'First Name', 'Ravi'),
        ]]);

        $this->assertSame('a@x.com', Lead::sole()->email);
        $this->assertEquals(['your_city' => 'Pune', 'field_2' => 'no title', 'first_name' => 'Ravi'], Lead::sole()->fields);
    }

    #[Test]
    public function nested_data_is_flattened(): void
    {
        $this->assertEquals(
            ['meta_page_url' => 'https://a.example/x', 'answers_0_q' => 'yes', 'agreed' => 'true', 'newsletter' => 'false', 'count' => '0'],
            $this->fieldsOf([
                'meta' => ['page_url' => 'https://a.example/x'], 'answers' => [['q' => 'yes']],
                'agreed' => true, 'newsletter' => false, 'count' => 0, 'empty' => '', 'nothing' => null, 'none' => [], '???' => 'x',
            ]),
        );
    }

    #[Test]
    public function secrets_and_captchas_are_not_kept(): void
    {
        $fields = $this->fieldsOf([
            'Password' => 'x', '_token' => 'x', 'CSRF Token' => 'x', 'g-recaptcha-response' => 'x', 'CVV' => 'x',
            'card' => ['number' => '4111'], 'user' => ['password' => 'x'], 'cardNumber' => '4111', 'city' => 'Pune',
        ]);

        $this->assertSame(['city' => 'Pune'], $fields);
    }

    #[Test]
    public function the_keys_that_gave_name_email_and_phone_are_not_repeated(): void
    {
        $this->page->update(['field_mapping' => ['contact.mobile' => 'phone', 'who' => 'name']]);

        $this->submit(['who' => 'Ravi', 'your_email' => 'a@x.com', 'contact' => ['mobile' => '9876543210', 'city' => 'Pune'], 'whatsapp' => '9123456780']);

        $this->assertEquals(['contact_city' => 'Pune', 'whatsapp' => '9123456780'], Lead::sole()->fields);
    }

    #[Test]
    public function first_and_last_name_are_kept_and_so_is_an_unusable_phone(): void
    {
        $fields = $this->fieldsOf(['first_name' => 'Ravi', 'last_name' => 'Kumar', 'phone' => 'call me']);

        $this->assertEquals(['first_name' => 'Ravi', 'last_name' => 'Kumar', 'phone' => 'call me'], $fields);
    }

    #[Test]
    public function the_first_non_empty_spelling_wins(): void
    {
        $this->assertSame(['city' => 'Pune'], $this->fieldsOf(['City' => '', 'city' => 'Pune', 'CITY' => 'Delhi']));
    }

    #[Test]
    public function long_values_and_long_forms_are_limited(): void
    {
        $data = ['story' => str_repeat('é', 3000)];

        for ($i = 1; $i <= 150; $i++) {
            $data["q{$i}"] = 'a';
        }

        $fields = $this->fieldsOf($data);

        $this->assertCount(100, $fields);
        $this->assertSame(2000, mb_strlen($fields['story']));
    }

    #[Test]
    public function a_full_registry_still_keeps_the_value(): void
    {
        config(['leadsync.max_lead_fields' => 9]);

        $fields = $this->fieldsOf(['City Name' => 'Pune', 'Job Title' => 'Coach', 'utm_source' => 'fb']);

        $this->assertEquals(['city_name' => 'Pune', 'job_title' => 'Coach', 'utm_source' => 'fb'], $fields);
        $this->assertDatabaseCount('lead_fields', 9);
        $this->assertDatabaseMissing('lead_fields', ['key' => 'job_title']);
    }

    #[Test]
    public function a_full_registry_uses_the_key_the_field_would_have_when_listed(): void
    {
        config(['leadsync.max_lead_fields' => 8]);

        $this->submit(['email' => 'a@x.com', 'jobTitle' => 'Coach']);
        $this->submit(['email' => 'b@x.com', 'job_title' => 'Chef']);

        $this->assertSame(['job_title', 'job_title'], Lead::all()->flatMap(fn (Lead $lead) => array_keys($lead->fields))->all());
    }

    #[Test]
    public function merged_fields_do_not_count_toward_the_registry_limit(): void
    {
        LeadField::where('key', 'gclid')->sole()->mergeInto(LeadField::where('key', 'fbclid')->sole());
        config(['leadsync.max_lead_fields' => 8]);

        LeadField::keyFor('City');

        $this->assertDatabaseHas('lead_fields', ['key' => 'city']);
    }

    #[Test]
    public function a_lead_never_holds_more_fields_than_the_limit(): void
    {
        config(['leadsync.max_lead_fields' => 2]);

        $this->submit(['email' => 'a@x.com', 'a' => '1', 'b' => '2', 'c' => '3']);
        $this->assertEquals(['a' => '1', 'b' => '2'], Lead::sole()->fields);

        $this->travel(10)->minutes();
        $this->submit(['email' => 'a@x.com', 'a' => 'new', 'd' => '4']);

        $this->assertEquals(['a' => 'new', 'b' => '2'], Lead::sole()->fields);
    }

    #[Test]
    public function long_names_and_numbered_fields_keep_every_value(): void
    {
        $start = 'Which of the following best describes your current monthly marketing ';
        $fields = $this->fieldsOf([$start.'budget' => '100', $start.'goal' => 'sales', 'q1_1' => 'x', 'q11' => 'y']);

        $this->assertSame(['100', 'sales', 'x', 'y'], array_values($fields));
    }

    #[Test]
    public function two_elementor_fields_with_one_title_keep_both_values(): void
    {
        $entry = fn (string $id, string $value) => ['id' => $id, 'type' => 'text', 'title' => 'Name of child', 'value' => $value];

        $fields = $this->fieldsOf(['fields' => ['f1' => $entry('f1', 'A'), 'f2' => $entry('f2', 'B'), 'f3' => $entry('f3', 'A')]]);

        $this->assertEquals(['name_of_child' => 'A', 'name_of_child_f2' => 'B'], $fields);
    }

    #[Test]
    public function elementor_metadata_is_one_field_each(): void
    {
        $meta = fn (string $title, string $value) => compact('title', 'value');

        $fields = $this->fieldsOf(['meta' => [
            'date' => $meta('Date', 'today'), 'page_url' => $meta('Page URL', 'https://a.example'),
            'user_agent' => $meta('User Agent', 'Firefox'), 'remote_ip' => $meta('Remote IP', '1.2.3.4'),
            'credit' => $meta('Powered by', 'Elementor'),
        ], 'form' => ['id' => 'f1', 'name' => 'Signup']]);

        $this->assertEquals([
            'meta_date' => 'today', 'meta_page_url' => 'https://a.example', 'meta_user_agent' => 'Firefox',
            'meta_remote_ip' => '1.2.3.4', 'form_id' => 'f1', 'form_name' => 'Signup',
        ], $fields);
    }

    #[Test]
    public function more_password_and_card_names_are_not_kept(): void
    {
        $names = ['password_confirmation', 'Confirm Password', 'userPassword', 'new_password', 'passwd', 'CVC', 'card_no',
            'cc_number', 'cc_cvv', 'card_cvc', 'OTP', 'access_token', 'API Key'];

        $this->assertSame(['city' => 'Pune'], $this->fieldsOf(array_fill_keys($names, 'x') + ['city' => 'Pune']));
    }

    #[Test]
    public function a_phone_only_sign_up_does_not_overwrite_the_fields_of_a_lead_with_an_email(): void
    {
        $this->submit(['name' => 'Ravi', 'email' => 'a@x.com', 'phone' => '9876543210', 'city' => 'Pune']);
        $this->travel(10)->minutes();
        $this->submit(['name' => 'Sita', 'phone' => '9876543210', 'city' => 'Delhi', 'job' => 'coach']);

        $this->assertSame('Ravi', Lead::sole()->name);
        $this->assertEquals(['city' => 'Pune', 'job' => 'coach'], Lead::sole()->fields);
        $this->assertEquals(['city' => 'Delhi', 'job' => 'coach'], LeadSource::latest('id')->first()->fields);
    }

    #[Test]
    public function a_form_cannot_fake_our_lead_number(): void
    {
        $this->submit(['email' => 'a@x.com']);
        $lead = Lead::sole();
        $lead->update(['fields' => [
            'lead_ref' => '1', 'leadref' => '1', 'leadsync_id' => '2', 'lead_id' => '3', 'lp_lead_id' => '4',
            'lead_sync_id' => '5', 'form_lead_id' => 'own',
        ]]);

        $payload = app(PabblyClient::class)->payload($lead, 1);

        $this->assertSame($lead->id, $payload['lead_id']);
        $this->assertSame('own', $payload['form_lead_id']);
        $this->assertSame('3', $payload['form_form_lead_id']);
        $this->assertSame('4', $payload['form_lp_lead_id']);

        foreach (['lead_ref', 'leadref', 'leadsync_id', 'lead_sync_id', 'lp_lead_id'] as $name) {
            $this->assertArrayNotHasKey($name, $payload);
        }
    }

    #[Test]
    public function a_merge_waits_for_the_one_already_running(): void
    {
        Sleep::fake(syncWithCarbon: true);
        $from = LeadField::where('key', 'gclid')->sole();
        Cache::lock('lead-fields:merge', 600)->get();

        try {
            $from->mergeInto(LeadField::where('key', 'fbclid')->sole());
            $this->fail('The merge should have been refused.');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('Another merge', $e->getMessage());
        }

        $this->assertNull($from->fresh()->merged_into_id);
    }

    #[Test]
    public function numeric_field_names_keep_their_key(): void
    {
        $this->submit(['email' => 'a@x.com', '7' => 'seven']);
        $this->travel(10)->minutes();
        $this->submit(['email' => 'a@x.com', '9' => 'nine']);

        $lead = Lead::sole();
        $this->assertSame('seven', $lead->fieldValue('7'));
        $this->assertSame('nine', $lead->fieldValue('9'));

        $payload = app(PabblyClient::class)->payload($lead, 1);
        $this->assertSame(['seven', 'nine'], [$payload[7], $payload[9]]);
    }

    #[Test]
    public function on_a_repeat_sign_up_the_newest_values_win(): void
    {
        $this->submit(['email' => 'a@x.com', 'utm_source' => 'fb', 'city' => 'Pune']);
        $this->travel(10)->minutes();
        $this->submit(['email' => 'a@x.com', 'utm_source' => 'google', 'city' => '', 'job' => 'coach']);

        $this->assertEquals(['utm_source' => 'google', 'city' => 'Pune', 'job' => 'coach'], Lead::sole()->fields);
        $this->assertEquals(['utm_source' => 'google', 'job' => 'coach'], LeadSource::latest('id')->first()->fields);
    }

    #[Test]
    public function an_older_sign_up_processed_late_only_fills_gaps(): void
    {
        $this->submit(['email' => 'a@x.com', 'utm_source' => 'fb']);
        $this->travel(-10)->minutes();
        $this->submit(['email' => 'a@x.com', 'utm_source' => 'old', 'city' => 'Pune']);

        $this->assertEquals(['utm_source' => 'fb', 'city' => 'Pune'], Lead::sole()->fields);
    }

    #[Test]
    public function a_duplicate_delivery_only_fills_gaps(): void
    {
        $this->submit(['email' => 'a@x.com', 'utm_source' => 'fb']);
        $this->submit(['email' => 'a@x.com', 'utm_source' => 'other', 'city' => 'Pune']);

        $this->assertDatabaseCount('lead_sources', 1);
        $this->assertEquals(['utm_source' => 'fb', 'city' => 'Pune'], Lead::sole()->fields);
    }

    #[Test]
    public function pabbly_gets_the_fields_after_the_fixed_keys(): void
    {
        $this->submit(['email' => 'a@x.com', 'utm_source' => 'fb', 'city' => 'Pune', 'List' => 'mine', 'test' => 'no', 'lp_test' => 'kept']);

        $payload = app(PabblyClient::class)->payload(Lead::sole(), 1);
        $fixed = ['lead_id', 'client', 'landing_page', 'landing_page_url', 'name', 'email', 'phone', 'list', 'tag', 'campaign', 'attempt', 'submitted_at'];

        $this->assertSame([...$fixed, 'city', 'lp_list', 'lp_test', 'lp_lp_test', 'utm_source'], array_keys($payload));
        $this->assertSame($this->page->list, $payload['list']);
        $this->assertSame(['mine', 'kept', 'no'], [$payload['lp_list'], $payload['lp_test'], $payload['lp_lp_test']]);
    }

    #[Test]
    public function without_fields_the_payload_has_only_the_fixed_keys(): void
    {
        $this->submit(['email' => 'a@x.com']);

        $this->assertNull(Lead::sole()->fields);
        $this->assertCount(12, app(PabblyClient::class)->payload(Lead::sole(), 1));
    }

    #[Test]
    public function merging_moves_stored_values_and_later_sign_ups(): void
    {
        $this->submit(['email' => 'a@x.com', 'town' => 'Pune']);
        $this->submit(['email' => 'b@x.com', 'town' => 'Agra', 'city' => 'Delhi']);
        $town = LeadField::where('key', 'town')->sole();
        $city = LeadField::where('key', 'city')->sole();
        $updatedAt = Lead::first()->updated_at;

        $this->travel(10)->minutes();
        $town->mergeInto($city);

        $this->assertSame($city->id, $town->fresh()->merged_into_id);
        // The second lead had both: the target's value is kept and the other stays under its old name.
        $both = ['town' => 'Agra', 'city' => 'Delhi'];
        $this->assertEquals([['city' => 'Pune'], $both], Lead::orderBy('id')->get()->pluck('fields')->all());
        $this->assertEquals([['city' => 'Pune'], $both], LeadSource::orderBy('id')->get()->pluck('fields')->all());
        $this->assertTrue(Lead::first()->updated_at->equalTo($updatedAt));
        $this->assertNotContains('town', LeadField::unmerged()->pluck('key')->all());

        $this->submit(['email' => 'c@x.com', 'Town' => 'Surat']);
        $this->assertSame(['city' => 'Surat'], Lead::where('email', 'c@x.com')->sole()->fields);

        $town->fresh()->mergeInto($city); // running it again is harmless
    }

    #[Test]
    public function merging_follows_chains_and_refuses_loops(): void
    {
        $this->submit(['email' => 'a@x.com', 'a' => '1', 'b' => '2', 'c' => '3']);
        [$a, $b, $c] = LeadField::whereIn('key', ['a', 'b', 'c'])->orderBy('key')->get()->all();
        $a->mergeInto($b);
        $b->mergeInto($c);

        $this->assertSame('c', LeadField::keyFor('A'));

        foreach ([[$c, $c], [$c, $a], [$a, LeadField::where('key', 'gclid')->sole()]] as [$from, $to]) {
            try {
                $from->fresh()->mergeInto($to);
                $this->fail('The merge should have been refused.');
            } catch (InvalidArgumentException) {
                $this->assertSame($from->is($c) ? null : $b->id, $from->fresh()->merged_into_id);
            }
        }
    }

    #[Test]
    public function a_field_added_by_another_job_at_the_same_moment_is_reused(): void
    {
        LeadField::create(['key' => 'city', 'match_key' => 'city', 'label' => 'City']);

        // The list was read before the other job added the field.
        $this->assertSame('city', LeadField::keyFor('City', collect()));
        $this->assertSame(1, LeadField::where('match_key', 'city')->count());
    }
}
