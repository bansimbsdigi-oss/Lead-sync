<?php

namespace Tests\Feature;

use App\Filament\Pages\Auth\Login;
use App\Jobs\ProcessEngageflowLead;
use App\Models\Client;
use App\Models\User;
use App\Models\WebhookLog;
use App\Notifications\AlertNotification;
use App\Rules\SafeWebhookUrl;
use App\Support\HostResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Validator;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/** Audit findings S3 (EngageFlow), S5, S11-S15 and R8. */
class AuditSecurityAccessTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'audit-secret-123456';

    private Client $client;

    protected function setUp(): void
    {
        parent::setUp();
        $this->client = Client::factory()->create(['engageflow_webhook_secret' => self::SECRET]);
    }

    private function url(): string
    {
        return '/api/webhooks/engageflow/'.$this->client->client_key;
    }

    private function signed(string $body)
    {
        return $this->call('POST', $this->url(), [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_ENGAGEFLOW_SIGNATURE' => 'sha256='.hash_hmac('sha256', $body, self::SECRET),
        ], $body);
    }

    #[Test]
    public function an_oversized_engageflow_body_is_refused(): void
    {
        config(['leadsync.engageflow.max_body_kb' => 1]);

        $this->signed(json_encode(['id' => 'x', 'note' => str_repeat('x', 2000)]))->assertStatus(413);
        $this->assertDatabaseCount('webhook_logs', 0);
    }

    #[Test]
    public function a_multipart_post_cannot_be_vouched_for_by_a_signature_of_nothing(): void
    {
        foreach (['multipart/form-data; boundary=x', 'application/x-www-form-urlencoded'] as $type) {
            $this->call('POST', $this->url(), ['id' => 'forged', 'email' => 'a@x.com'], [], [], [
                'CONTENT_TYPE' => $type,
                'HTTP_X_ENGAGEFLOW_SIGNATURE' => hash_hmac('sha256', '', self::SECRET),
            ])->assertUnauthorized();
        }

        $this->call('POST', $this->url(), ['id' => 'ok'], [], [], [
            'CONTENT_TYPE' => 'multipart/form-data; boundary=x', 'HTTP_X_WEBHOOK_SECRET' => self::SECRET,
        ])->assertOk();
    }

    #[Test]
    public function a_replayed_signed_webhook_is_ignored_until_the_window_ends(): void
    {
        $body = '{"id":"ef_1","email":"a@x.com","updated_at":"2026-12-17T10:00:00Z"}';

        $this->signed($body)->assertOk()->assertJson(['status' => 'received']);
        $this->signed($body)->assertOk()->assertJson(['status' => 'duplicate ignored']);
        $this->assertDatabaseCount('webhook_logs', 1);

        $this->travel(25)->hours();
        $this->signed($body)->assertJson(['status' => 'received']);
    }

    #[Test]
    public function a_retry_is_taken_while_the_first_delivery_is_unprocessed(): void
    {
        Queue::fake();
        $body = '{"id":"ef_1","email":"a@x.com"}';

        $this->signed($body)->assertJson(['status' => 'received']);
        $this->signed($body)->assertJson(['status' => 'received']);

        Queue::assertPushed(ProcessEngageflowLead::class, 2);
        $this->assertSame(2, WebhookLog::count());
    }

    #[Test]
    public function refused_calls_from_the_same_address_never_block_the_right_secret(): void
    {
        config(['leadsync.webhook_rate_limit' => 3]);

        for ($i = 0; $i < 3; $i++) {
            $this->postJson($this->url(), ['id' => 1], ['X-Webhook-Secret' => 'wrong'])->assertUnauthorized();
        }

        $this->postJson($this->url(), ['id' => 1], ['X-Webhook-Secret' => 'wrong'])->assertStatus(429);
        $this->postJson($this->url(), ['id' => 2], ['X-Webhook-Secret' => self::SECRET])->assertOk();
        $this->signed('{"id":3}')->assertOk();
    }

    #[Test]
    public function setup_check_warns_about_trusting_every_proxy_and_fails_without_secrets(): void
    {
        $this->app->detectEnvironment(fn () => 'production');
        config(['app.trusted_proxies' => '*', 'leadsync.engageflow.require_secret' => false]);

        $this->artisan('leadsync:check')
            ->expectsOutputToContain('Trusted proxies are limited')
            ->expectsOutputToContain('LEADSYNC_ENGAGEFLOW_REQUIRE_SECRET=true')
            ->assertFailed();
    }

    public static function requireSecretValues(): array
    {
        return [['', true], ['true', true], ['yes', true], ['false', false], ['0', false], ['off', false]];
    }

    #[Test]
    #[DataProvider('requireSecretValues')]
    public function a_blank_require_secret_setting_means_on(string $value, bool $expected): void
    {
        $name = 'LEADSYNC_ENGAGEFLOW_REQUIRE_SECRET';
        $_SERVER[$name] = $_ENV[$name] = $value;

        try {
            $this->assertSame($expected, (require config_path('leadsync.php'))['engageflow']['require_secret']);
        } finally {
            unset($_SERVER[$name], $_ENV[$name]);
        }
    }

    #[Test]
    public function accented_spellings_of_a_name_share_one_login_allowance(): void
    {
        User::factory()->create(['username' => 'admin', 'email' => 'boss@example.com', 'password' => 'right-password']);
        $attempt = fn (string $login, string $password = 'wrong') => Livewire::test(Login::class)
            ->fillForm(['email' => $login, 'password' => $password])->call('authenticate');

        // Ten in total for names that are one account, or fold to one unknown name.
        foreach (['ghost' => 'ghóst', 'admin' => 'boss@example.com'] as $first => $second) {
            for ($i = 0; $i < 10; $i++) {
                $this->app['cache']->forget('livewire-rate-limiter:'.sha1(Login::class.'|authenticate|127.0.0.1'));
                $this->app['cache']->forget('livewire-rate-limiter:'.sha1(Login::class.'|authenticate|127.0.0.1').':timer');
                $attempt($i % 2 ? $second : $first);
            }
        }

        $this->app['cache']->forget('livewire-rate-limiter:'.sha1(Login::class.'|authenticate|127.0.0.1'));
        $attempt('admin', 'right-password');
        $this->assertGuest();
    }

    public static function insideAddresses(): array
    {
        return [
            ['https://connect.pabbly.com:8443/x'], ['https://8.8.8.8:80/x'], ['https://224.0.0.1/x'], ['https://239.255.255.250/x'],
            ['https://[ff02::1]/x'], ['https://[64:ff9b::a00:1]/x'], ['https://[64:ff9b::7f00:1]/x'], ['https://[::ffff:10.0.0.1]/x'],
            ['https://[2002:c0a8:101::]/x'], ['https://inside.example.com/x'],
        ];
    }

    #[Test]
    #[DataProvider('insideAddresses')]
    public function webhook_addresses_that_lead_inside_are_refused(string $url): void
    {
        $this->resolveTo(['93.184.216.34', '127.0.0.1']);

        $this->assertTrue(Validator::make(['url' => $url], ['url' => new SafeWebhookUrl])->fails(), $url);
    }

    #[Test]
    public function public_addresses_and_names_that_cannot_be_looked_up_are_accepted(): void
    {
        foreach ([['93.184.216.34', '2606:2800:220:1::1'], []] as $addresses) {
            $this->resolveTo($addresses);

            foreach (['https://connect.pabbly.com/x', 'https://hooks.example.com:443/x'] as $url) {
                $this->assertTrue(Validator::make(['url' => $url], ['url' => new SafeWebhookUrl])->passes(), $url);
            }
        }
    }

    private function resolveTo(array $addresses): void
    {
        $this->app->instance(HostResolver::class, new class($addresses) extends HostResolver
        {
            public function __construct(private array $addresses) {}

            public function resolve(string $host): array
            {
                return $this->addresses;
            }
        });
    }

    #[Test]
    public function any_domain_looking_name_is_broken_in_alerts(): void
    {
        foreach (['evil.page', 'get.zip', 'x.tech', 'my.pro', 'seite.de', 'EVIL.PAGE', 'сайт.рф', 'a.xn--p1ai', 'Go.Com/x'] as $text) {
            $this->assertStringContainsString('[.]', AlertNotification::neutraliseLinks($text), $text);
        }

        foreach (['K.Raman', 'Dr.Sharma', 'Ravi Kumar.', 'Version 2.5', 'e.g. this'] as $text) {
            $this->assertSame($text, AlertNotification::neutraliseLinks($text));
        }
    }
}
