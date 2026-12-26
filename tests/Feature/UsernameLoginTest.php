<?php

namespace Tests\Feature;

use App\Filament\Pages\Auth\Login;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/** The admin panel accepts a username or an email address. */
class UsernameLoginTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        User::factory()->create(['username' => 'teamadmin', 'email' => 'admin@example.com', 'password' => 'Right-pass-1']);
    }

    #[Test]
    public function the_admin_can_sign_in_with_the_username(): void
    {
        Livewire::test(Login::class)
            ->fillForm(['email' => 'teamadmin', 'password' => 'Right-pass-1'])
            ->call('authenticate')
            ->assertHasNoFormErrors();

        $this->assertAuthenticated();
    }

    #[Test]
    public function the_email_still_works(): void
    {
        Livewire::test(Login::class)
            ->fillForm(['email' => 'admin@example.com', 'password' => 'Right-pass-1'])
            ->call('authenticate')
            ->assertHasNoFormErrors();

        $this->assertAuthenticated();
    }

    #[Test]
    public function a_wrong_password_or_username_is_refused(): void
    {
        Livewire::test(Login::class)
            ->fillForm(['email' => 'teamadmin', 'password' => 'wrong'])
            ->call('authenticate')
            ->assertHasFormErrors(['email']);

        Livewire::test(Login::class)
            ->fillForm(['email' => 'nobody', 'password' => 'Right-pass-1'])
            ->call('authenticate')
            ->assertHasFormErrors(['email']);

        $this->assertGuest();
    }

    #[Test]
    public function the_login_page_asks_for_a_username_or_email(): void
    {
        $this->get('/admin/login')->assertOk()->assertSee('Username or email');
    }
}
