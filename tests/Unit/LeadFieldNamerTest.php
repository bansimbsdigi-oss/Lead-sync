<?php

namespace Tests\Unit;

use App\Services\LeadFieldNamer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

class LeadFieldNamerTest extends TestCase
{
    public static function keys(): array
    {
        return [
            'spaces' => ['UTM Source', 'utm_source'],
            'snake' => ['utm_source', 'utm_source'],
            'camel' => ['utmSource', 'utm_source'],
            'acronym' => ['UTMSource', 'utm_source'],
            'dashes' => ['Utm-Source', 'utm_source'],
            'punctuation' => ['  What is your goal?  ', 'what_is_your_goal'],
            'digit then capital' => ['step2Answer', 'step2_answer'],
            'hindi keeps its vowel signs' => ['आपका शहर', 'आपका_शहर'],
            'accents' => ['Ville Préférée', 'ville_préférée'],
            'nothing left' => ['*** ?', ''],
            'empty' => ['', ''],
        ];
    }

    #[Test]
    #[DataProvider('keys')]
    public function it_cleans_field_names(string $raw, string $key): void
    {
        $this->assertSame($key, LeadFieldNamer::key($raw));
    }

    #[Test]
    public function different_spellings_match(): void
    {
        foreach (['UTM Source', 'utm_source', 'utmSource', 'Utm-Source', 'utmsource', 'UTMSource', 'UTM_SOURCE'] as $raw) {
            $this->assertSame('utmsource', LeadFieldNamer::matchKey($raw), $raw);
        }
    }

    #[Test]
    public function long_names_are_cut_and_bad_bytes_do_not_break_it(): void
    {
        $this->assertSame(64, mb_strlen(LeadFieldNamer::key(str_repeat('é', 200))));
        $this->assertSame(
            str_repeat('a', 55).'_'.substr(sha1(str_repeat('a', 63).'b'), 0, 8),
            LeadFieldNamer::key(str_repeat('a', 63).' b'),
        );
        $this->assertSame('josé', LeadFieldNamer::key("Jos\xE9"));
    }

    #[Test]
    public function long_names_that_start_the_same_stay_apart(): void
    {
        $budget = 'Which of the following best describes your current monthly marketing budget';
        $goal = 'Which of the following best describes your current monthly marketing goal';

        foreach (['key', 'matchKey'] as $method) {
            $this->assertNotSame(LeadFieldNamer::$method($budget), LeadFieldNamer::$method($goal));
            $this->assertSame(64, mb_strlen(LeadFieldNamer::$method($budget)));
        }

        $this->assertSame(LeadFieldNamer::matchKey($budget), LeadFieldNamer::matchKey(str_replace(' ', '_', strtoupper($budget))));
    }

    #[Test]
    public function numbered_fields_stay_apart(): void
    {
        $this->assertNotSame(LeadFieldNamer::matchKey('q1_1'), LeadFieldNamer::matchKey('q11'));
        $this->assertNotSame(LeadFieldNamer::matchKey('answers_1_1'), LeadFieldNamer::matchKey('answers_11'));
        $this->assertSame('step2answer', LeadFieldNamer::matchKey('step_2_answer'));
    }

    #[Test]
    public function an_accent_typed_two_ways_is_one_field(): void
    {
        $this->assertSame(LeadFieldNamer::key("Pr\u{00E9}nom"), LeadFieldNamer::key("Pre\u{0301}nom"));
    }
}
