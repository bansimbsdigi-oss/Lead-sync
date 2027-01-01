<?php

namespace Tests\Feature;

use App\Enums\LeadStatus;
use App\Filament\Resources\LeadEvents\Pages\ListLeadEvents;
use App\Filament\Resources\Leads\Pages\ListLeads;
use App\Filament\Resources\Leads\Schemas\LeadNotice;
use App\Models\Client;
use App\Models\LandingPage;
use App\Models\Lead;
use App\Models\User;
use App\Models\WebhookLog;
use App\Notifications\PabblyWebhookBrokenNotification;
use App\Services\FieldMapper;
use App\Services\LeadNormalizer;
use App\Support\PayloadRedactor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/** Problems the second review found in the fixes. */
class ReviewRoundTwoTest extends TestCase
{
    use RefreshDatabase;

    private Client $client;

    private LandingPage $page;

    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeSecond();
        $this->client = Client::factory()->create();
        $this->page = LandingPage::factory()->for($this->client)->create();
    }

    private function lead(array $attributes = []): Lead
    {
        return Lead::factory()->for($this->page)->create(['client_id' => $this->client->id, ...$attributes]);
    }

    /** This page has no address; another of the client's pages does, so the client isn't held. */
    private function removeAddress(): void
    {
        LandingPage::factory()->for($this->client)->create(['pabbly_webhook_url' => 'https://connect.pabbly.com/workflow/other']);
        $this->client->update(['pabbly_webhook_url' => null]);
        $this->page->update(['pabbly_webhook_url' => null]);
    }

    // --- F1 ---------------------------------------------------------------------

    #[Test]
    public function a_missing_pabbly_address_is_reported_once_a_day_not_every_hour(): void
    {
        config(['leadsync.alerts.mail_to' => ['team@example.com']]);
        Notification::fake();
        $this->removeAddress();
        $this->lead(['next_check_at' => now()->subSecond()]);

        for ($hour = 0; $hour < 48; $hour++) {
            $this->artisan('leads:reconcile')->assertSuccessful();
            $this->travel(61)->minutes();
        }

        // 48 runs, 61 minutes apart: one at the start, one a day later. It was 48.
        Notification::assertSentTimes(PabblyWebhookBrokenNotification::class, 2);
    }

    // --- F2 ---------------------------------------------------------------------

    /** @return array<string, array{array<string, string>, string, string}> */
    public static function oldNames(): array
    {
        return [
            'e-mail and email' => [['e-mail' => 'friend@x.com', 'email' => 'me@x.com'], 'email', 'me@x.com'],
            '_email' => [['_email' => 'bot@x.com', 'email_address' => 'me@x.com'], 'email', 'me@x.com'],
            '_name' => [['_name' => 'bot', 'full_name' => 'Ravi'], 'name', 'Ravi'],
            'phone_' => [['phone_' => '9123456780', 'mobile' => '9876543210'], 'phone', '9876543210'],
            'your-name' => [['full-name' => 'F', 'your-name' => 'Y'], 'name', 'Y'],
            'first name beats a loose name' => [['_name' => 'bot', 'first_name' => 'Ravi', 'last_name' => 'K'], 'name', 'Ravi K'],
            'loose name when nothing else' => [['Full Name.' => 'Ravi'], 'name', 'Ravi'],
            'loose phone when the exact one is junk' => [['phone' => 'na', 'Mobile No.' => '9876543210'], 'phone', '9876543210'],
        ];
    }

    #[Test]
    #[DataProvider('oldNames')]
    public function names_that_worked_before_still_pick_the_same_value(array $payload, string $field, string $expected): void
    {
        $this->assertSame($expected, app(FieldMapper::class)->map($payload)[$field]);
    }

    // --- F3 ---------------------------------------------------------------------

    /** @return array<string, array{string}> */
    public static function secretBodies(): array
    {
        return [
            'xml' => ['<lead><city>Pune</city><password>hunter2</password></lead>'],
            'xml cdata' => ['<lead><city>Pune</city><Password type="x"><![CDATA[hunter2]]></Password></lead>'],
            'plain lines' => ["City: Pune\nPassword: hunter2\n"],
            'plain, one line' => ['City: Pune, Your Password: hunter2'],
            'list value' => ['{"city":"Pune","password":["hunter2"],}'],
            'object value' => ['{"password":{"v":"hunter2","w":["}"]},"city":"Pune",}'],
            'cut off object' => ['{"city":"Pune","password":{"v":"hunter2'],
            'dotted card' => ['city=Pune&note=4111.1111.1111.1111'],
            'card then cvv' => ['city=Pune note 4111 1111 1111 1111 123'],
            'card after an encoded space' => ['city=Pune&note=%204111111111111111'],
        ];
    }

    #[Test]
    #[DataProvider('secretBodies')]
    public function secrets_in_odd_bodies_are_masked(string $body): void
    {
        $masked = PayloadRedactor::redactText($body);

        $this->assertStringNotContainsString('hunter2', $masked);
        $this->assertStringNotContainsString('1111', $masked);
        $this->assertStringContainsString('Pune', $masked);
        $this->assertSame($masked, PayloadRedactor::redactText($masked));
    }

    #[Test]
    public function a_password_inside_json_sent_twice_encoded_is_not_stored(): void
    {
        $body = json_encode(json_encode(['email' => 'a@x.com', 'password' => 'hunter2']));

        $this->call('POST', route('webhooks.lp', $this->page->lp_key), server: ['CONTENT_TYPE' => 'application/json'], content: $body);

        $stored = json_encode(WebhookLog::latest('id')->firstOrFail()->payload);
        $this->assertStringNotContainsString('hunter2', $stored);
        $this->assertStringContainsString('a@x.com', $stored);

        $broken = PayloadRedactor::redact(['data' => '{"password":"hunter2",}']);
        $this->assertStringNotContainsString('hunter2', $broken['data']);

        $clean = ['message' => '{"city": "Pune"}', 'note' => '[call after 5]'];
        $this->assertSame($clean, PayloadRedactor::redact($clean));
    }

    #[Test]
    public function large_odd_bodies_are_masked_without_being_thrown_away(): void
    {
        foreach ([str_repeat('1 ', 125000), str_repeat('{"password":[', 20000), str_repeat('<a>', 80000), str_repeat('a,', 125000)] as $body) {
            $masked = PayloadRedactor::redactText('Pune '.$body);

            $this->assertStringStartsWith('Pune ', $masked);
        }
    }

    // --- F4 ---------------------------------------------------------------------

    #[Test]
    public function phone_numbers_are_not_taken_for_card_numbers(): void
    {
        foreach (['"phone":"0091 98765 43210",', '"note":"9876543210 411001",'] as $body) {
            $this->assertSame($body, PayloadRedactor::redactText($body));
        }

        $this->assertSame('card '.PayloadRedactor::MASK.' end', PayloadRedactor::redactText('card 378282246310005 end'));
    }

    // --- F6 ---------------------------------------------------------------------

    private function popUp(Lead $lead): string
    {
        $this->actingAs(User::factory()->create());

        return (string) Livewire::test(ListLeads::class)->mountTableAction('retry', $lead)
            ->instance()->getMountedAction()->getModalDescription();
    }

    /** @return array<string, array{string, string, string}> */
    public static function blocks(): array
    {
        return [
            'no address' => ['address', 'No Pabbly webhook address is set', 'Add a Pabbly webhook address'],
            'on hold' => ['hold', 'The client is on hold', 'Release the hold'],
            'turned off' => ['off', 'The client is turned off', 'Turn the client on'],
        ];
    }

    #[Test]
    #[DataProvider('blocks')]
    public function a_failed_lead_that_cannot_be_sent_says_what_to_fix(string $block, string $popUp, string $notice): void
    {
        match ($block) {
            'address' => $this->removeAddress(),
            'hold' => $this->client->update(['hold_sends' => true]),
            'off' => $this->client->update(['is_active' => false]),
        };
        $lead = $this->lead(['status' => LeadStatus::Failed]);

        $this->assertStringContainsString($popUp, $this->popUp($lead));
        $this->assertStringNotContainsString('within a minute', $this->popUp($lead));

        $text = LeadNotice::text($lead->fresh());
        $this->assertStringContainsString($notice, $text);
        $this->assertStringNotContainsString('to send it straight away', $text);
    }

    // --- F7 ---------------------------------------------------------------------

    #[Test]
    public function a_link_with_a_tab_and_a_filter_shows_the_filter(): void
    {
        $this->actingAs(User::factory()->create());
        $this->lead(['status' => LeadStatus::Failed]);

        Livewire::withQueryParams(['tab' => 'sent', 'filters' => ['status' => ['values' => ['failed']]]])
            ->test(ListLeads::class)->assertSet('activeTab', 'all')->assertCountTableRecords(1);

        Livewire::withQueryParams(['tab' => 'sent', 'filters' => ['event' => ['values' => ['received']]]])
            ->test(ListLeadEvents::class)->assertSet('activeTab', 'all');

        Livewire::withQueryParams(['tab' => 'failed'])->test(ListLeads::class)->assertSet('activeTab', 'failed');
    }

    #[Test]
    public function a_year_and_a_pincode_are_not_a_phone_number(): void
    {
        $normalizer = app(LeadNormalizer::class);

        $this->assertNotSame('911990411001', $normalizer->phone('12/05/1990 411001, 9876543210'));
        $this->assertNotSame('914110012024', $normalizer->phone('Pune 411001 2024 / 9876543210'));
        $this->assertNotSame('912345678012', $normalizer->phone('9123456780 12 / 9876543210'));
        $this->assertSame('919876543210', $normalizer->phone('9876543210 / 9123456780'));
    }

    #[Test]
    public function an_ordinary_message_in_brackets_is_not_cut(): void
    {
        $clean = PayloadRedactor::redact([
            'message' => '[Token: paid] call me',
            'note' => '[call] my UTM id 4111111111111111',
        ]);

        $this->assertSame('[Token: paid] call me', $clean['message']);
        $this->assertSame('[call] my UTM id 4111111111111111', $clean['note']);
    }
}
