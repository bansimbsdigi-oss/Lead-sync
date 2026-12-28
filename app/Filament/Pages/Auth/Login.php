<?php

namespace App\Filament\Pages\Auth;

use App\Models\User;
use DanHarrin\LivewireRateLimiting\Exceptions\TooManyRequestsException;
use Filament\Auth\Http\Responses\Contracts\LoginResponse;
use Filament\Auth\Pages\Login as BaseLogin;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Component;
use Filament\Support\Components\Attributes\Exposed;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use SensitiveParameter;

/** Sign in with a username or an email address. */
class Login extends BaseLogin
{
    /** Attempts allowed per name entered, from any address, in the window below. */
    private const ATTEMPTS_PER_LOGIN = 10;

    private const WINDOW_SECONDS = 300;

    /**
     * Filament limits attempts per IP address, which a proxy header can fake.
     * Also limit them per username or email entered.
     */
    #[Exposed]
    public function authenticate(): ?LoginResponse
    {
        $key = $this->attemptsKey($this->data['email'] ?? null);

        if (RateLimiter::tooManyAttempts($key, self::ATTEMPTS_PER_LOGIN)) {
            $this->getRateLimitedNotification(new TooManyRequestsException(
                static::class, 'authenticate', (string) request()->ip(), RateLimiter::availableIn($key),
            ))?->send();

            return null;
        }

        RateLimiter::hit($key, self::WINDOW_SECONDS);

        $response = parent::authenticate();

        if ($response) {
            RateLimiter::clear($key);
        }

        return $response;
    }

    /**
     * By the account found, as the database may match "ádmin" to "admin"; for
     * unknown names, accents and case are folded away.
     */
    private function attemptsKey(mixed $login): string
    {
        $login = trim(is_string($login) ? $login : '');
        $user = $login === '' ? null : (User::where('email', $login)->first() ?? User::where('username', $login)->first());

        return 'admin-login:'.($user ? 'user:'.$user->getKey() : sha1(Str::lower(Str::ascii($login))));
    }

    protected function getEmailFormComponent(): Component
    {
        return TextInput::make('email')
            ->label('Username or email')
            ->required()
            ->autocomplete('username')
            ->autofocus();
    }

    protected function getCredentialsFromFormData(#[SensitiveParameter] array $data): array
    {
        $login = trim((string) $data['email']);

        // A username may contain "@" too: it is an email only if someone has it as one.
        // Capital letters don't matter ("sabhiadmin" = "Sabhiadmin"), on any database:
        // the name is looked up in lower case and the saved spelling is used.
        $lower = Str::lower($login);
        $email = User::whereRaw('LOWER(email) = ?', [$lower])->value('email');

        return [
            ...($email !== null
                ? ['email' => $email]
                : ['username' => User::whereRaw('LOWER(username) = ?', [$lower])->value('username') ?? $login]),
            'password' => $data['password'],
        ];
    }

    protected function throwFailureValidationException(): never
    {
        throw ValidationException::withMessages([
            'data.email' => __('filament-panels::auth/pages/login.messages.failed'),
        ]);
    }
}
