<?php

namespace Tests\Unit;

use App\Services\LeadNormalizer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class LeadNormalizerTest extends TestCase
{
    private LeadNormalizer $normalizer;

    protected function setUp(): void
    {
        parent::setUp();
        config(['leadsync.default_country_code' => '91', 'leadsync.local_phone_length' => 10]);
        $this->normalizer = new LeadNormalizer;
    }

    #[Test]
    #[DataProvider('phones')]
    public function it_normalizes_phone_numbers(mixed $input, ?string $expected): void
    {
        $this->assertSame($expected, $this->normalizer->phone($input));
    }

    public static function phones(): array
    {
        return [
            'a date and a number' => ['12/05/1990 9876543210', null],
            'two numbers with a slash' => ['9876543210 / 9123456780', '919876543210'],
            'text then a trunk prefix' => ['na / 09876543210', '919876543210'],
            'plain 10 digits' => ['9876543210', '919876543210'],
            'with +91 and spaces' => ['+91 98765 43210', '919876543210'],
            'with dashes and brackets' => ['(+91) 98765-43210', '919876543210'],
            'leading zero' => ['09876543210', '919876543210'],
            '00 international prefix' => ['0091 9876543210', '919876543210'],
            'already 91 prefixed' => ['919876543210', '919876543210'],
            'other country kept' => ['+1 415 555 2671', '14155552671'],
            'too short' => ['12345', null],
            'empty' => ['', null],
            'null' => [null, null],
            'array' => [['9876543210'], null],
            '+ without 91' => ['+98765 43210', '919876543210'],
            '00 without 91' => ['0098765 43210', '919876543210'],
            '+ without 91, starts 7' => ['+7012345678', '917012345678'],
            '+ without 91, starts 8' => ['+81234 56789', '918123456789'],
            '+91 unspaced' => ['+919876543210', '919876543210'],
            '00 91 spaced' => ['0091 98765 43210', '919876543210'],
            '+91 and trunk zero' => ['+91 09876543210', '919876543210'],
            'Singapore starts 6' => ['+65 9123 4567', '6591234567'],
            'Maldives' => ['+960 771 2345', '9607712345'],
            'Lebanon' => ['+961 3 123 456', '9613123456'],
            'x inside a number' => ['98765 x 43210', '919876543210'],
            'x inside a +91 number' => ['+91 987654 x 3210', '919876543210'],
            'x extension' => ['9876543210 x 12', '919876543210'],
            'ext after foreign number' => ['+45 20 12 34 56 ext 7', '4520123456'],
            'two numbers' => ['9876543210 / 9123456780', '919876543210'],
            'two numbers, first junk' => ['9999999999, 9123456780', '919123456780'],
            'two numbers, neither whole' => ['98765 / 43', null],
            'Devanagari digits' => ['+९१ ९८७६५ ४३२१०', '919876543210'],
            'Arabic-Indic digits' => ['٩٨٧٦٥٤٣٢١٠', '919876543210'],
            'zero width and NBSP' => ["\u{200B}98765\u{00A0}43210\u{FEFF}", '919876543210'],
        ];
    }

    #[Test]
    #[DataProvider('emails')]
    public function it_normalizes_emails(mixed $input, ?string $expected): void
    {
        $this->assertSame($expected, $this->normalizer->email($input));
    }

    public static function emails(): array
    {
        return [
            'mixed case and spaces' => ['  Ravi.Kumar@Example.COM ', 'ravi.kumar@example.com'],
            'invalid' => ['not-an-email', null],
            'invisible characters' => ["\u{200B}ravi@example.com\u{00A0}", 'ravi@example.com'],
            'empty' => ['', null],
            'null' => [null, null],
        ];
    }

    #[Test]
    public function it_cleans_names(): void
    {
        $this->assertSame('Ravi Kumar', $this->normalizer->name("  Ravi   \t Kumar "));
        $this->assertNull($this->normalizer->name('   '));
        $this->assertNull($this->normalizer->name(null));
    }

    #[Test]
    public function it_normalizes_a_whole_lead(): void
    {
        $this->assertSame(
            ['name' => 'Ravi Kumar', 'email' => 'ravi@example.com', 'phone' => '919876543210'],
            $this->normalizer->normalize(['name' => ' Ravi Kumar ', 'email' => 'RAVI@example.com', 'phone' => '98765 43210']),
        );
    }
}
