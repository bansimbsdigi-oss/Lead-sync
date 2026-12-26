<?php

namespace Tests\Unit;

use App\Services\EngageflowPayloadParser;
use App\Services\LeadNormalizer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class IntakeParsingTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['leadsync.default_country_code' => '91', 'leadsync.local_phone_length' => 10]);
    }

    public static function phones(): array
    {
        return [
            'Singapore' => ['+65 9123 4567', '6591234567'],
            'Denmark, 00 prefix' => ['0045 20 12 34 56', '4520123456'],
            'bracketed trunk zero' => ['+44 (0)7911 123456', '447911123456'],
            'extension' => ['9876543210 ext 12', '919876543210'],
            'extension x' => ['+1 415 555 2671 x99', '14155552671'],
            'own code with plus' => ['+91 09876543210', '919876543210'],
        ];
    }

    #[Test]
    #[DataProvider('phones')]
    public function phones_keep_their_own_country_code_and_drop_extensions(string $input, string $expected): void
    {
        $this->assertSame($expected, (new LeadNormalizer)->phone($input));
    }

    #[Test]
    public function containers_are_unwrapped_up_to_two_levels(): void
    {
        $parser = app(EngageflowPayloadParser::class);
        $read = fn (array $body) => array_map(
            fn (array $r) => [$r['engageflow_id'], $r['email'], $r['lead_ref'], $r['event']],
            $parser->parse($body),
        );

        $this->assertSame([['e1', 'a@x.com', null, null]], $read(['data' => ['contact' => ['id' => 'e1', 'email' => 'a@x.com']]]));
        $this->assertSame(
            [['e1', 'a@x.com', null, 'contact.created'], ['e2', 'b@x.com', null, 'contact.created']],
            $read(['event' => 'contact.created', 'data' => ['contacts' => [['id' => 'e1', 'email' => 'a@x.com'], ['id' => 'e2', 'email' => 'b@x.com']]]]),
        );
        $this->assertSame(
            [['e1', 'a@x.com', null, 'contact.deleted']],
            $read(['event' => 'x', 'data' => ['event' => 'contact.deleted', 'contact' => ['id' => 'e1', 'email' => 'a@x.com']]]),
        );
        // A level with its own id is the lead; its "contact" is part of it.
        $this->assertSame(
            [['e1', 'a@x.com', 5, null]],
            $read(['data' => ['id' => 'e1', 'custom_fields' => ['lead_ref' => '5'], 'contact' => ['id' => 'c9', 'email' => 'a@x.com']]]),
        );
    }

    #[Test]
    public function deleted_events_are_ignored_however_they_are_spelled(): void
    {
        $parser = app(EngageflowPayloadParser::class);

        foreach (['contact_deleted', 'Contact Deleted', 'lead-delete', 'contact.delete'] as $event) {
            $this->assertTrue($parser->parse(['event' => $event, 'data' => ['id' => 1]])[0]['ignored'], $event);
        }

        $this->assertFalse($parser->parse(['event' => 'contact.updated', 'data' => ['id' => 1]])[0]['ignored']);
    }

    #[Test]
    public function another_tools_reference_numbers_are_not_our_lead_id(): void
    {
        [$r] = app(EngageflowPayloadParser::class)->parse([
            'id' => 1, 'external_id' => '45', 'source_lead_id' => '45', 'custom_fields' => ['external_id' => '45'],
        ]);

        $this->assertNull($r['lead_ref']);
    }
}
