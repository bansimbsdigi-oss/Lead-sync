<?php

namespace Tests\Feature;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class UiErrorPagesTest extends TestCase
{
    public static function codes(): array
    {
        return [[403], [404], [419], [429], [500], [503]];
    }

    #[Test]
    #[DataProvider('codes')]
    public function each_error_page_renders_on_its_own(int $code): void
    {
        $html = view("errors.{$code}")->render();

        $this->assertStringContainsString("<p class=\"code\">{$code}</p>", $html);
        $this->assertStringContainsString('Lead Sync', $html);
        $this->assertStringContainsString('href="'.url('/admin').'"', $html);
    }

    #[Test]
    public function a_browser_gets_the_branded_page_and_the_api_keeps_json(): void
    {
        $this->get('/nowhere')->assertNotFound()->assertSee('Back to the admin');
        $this->get('/api/nowhere')->assertNotFound()->assertHeader('content-type', 'application/json');
    }

    #[Test]
    public function the_favicons_are_not_empty(): void
    {
        $this->assertGreaterThan(0, filesize(public_path('favicon.ico')));
        $this->assertNotFalse(simplexml_load_file(public_path('favicon.svg')));
        $this->assertNotFalse(simplexml_load_file(public_path('images/logo.svg')));
        $this->assertNotFalse(simplexml_load_file(public_path('images/logo-dark.svg')));
    }
}
