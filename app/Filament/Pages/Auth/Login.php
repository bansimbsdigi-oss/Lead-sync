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
    /** Attempts allowed per name entered from one address, in the window below. */
    private const ATTEMPTS_PER_LOGIN = 10;

    /**
     * ...and per name from all addresses together. Higher, so someone who only
     * knows the username can't lock its owner out with ten wrong tries.
     */
    private const ATTEMPTS_PER_LOGIN_ANYWHERE = 30;

    private const WINDOW_SECONDS = 300;

    /**
     * Filament limits attempts per IP address, which a proxy header can fake.
     * Also limit them per username or email entered.
     */
    #[Exposed]
    public function authenticate(): ?LoginResponse
    {
        [$here, $anywhere] = self::attemptKeys($this->data['email'] ?? null, (string) request()->ip());

        foreach ([[$here, self::ATTEMPTS_PER_LOGIN], [$anywhere, self::ATTEMPTS_PER_LOGIN_ANYWHERE]] as [$key, $limit]) {
            if (RateLimiter::tooManyAttempts($key, $limit)) {
                $this->getRateLimitedNotification(new TooManyRequestsException(
                    static::class, 'authenticate', (string) request()->ip(), RateLimiter::availableIn($key),
                ))?->send();

                return null;
            }
        }

        RateLimiter::hit($here, self::WINDOW_SECONDS);
        RateLimiter::hit($anywhere, self::WINDOW_SECONDS);

        $response = parent::authenticate();

        if ($response) {
            // Only this address's count: other addresses' wrong tries still count against them.
            RateLimiter::clear($here);
        }

        return $response;
    }

    /**
     * The two counters for a sign-in try: this name from this address, and this name from anywhere.
     *
     * @return array{string, string}
     */
    public static function attemptKeys(mixed $login, string $ip): array
    {
        $anywhere = self::attemptsKey($login);

        return [$anywhere.':'.sha1($ip), $anywhere];
    }

    /**
     * By the account found, as the database may match "ádmin" to "admin"; for
     * unknown names, accents and case are folded away.
     */
    private static function attemptsKey(mixed $login): string
    {
        $login = trim(is_string($login) ? $login : '');
        // The same lookup as signing in (capitals don't matter), so one account has one counter.
        $lower = Str::lower($login);
        $user = $login === '' ? null : (User::whereRaw('LOWER(email) = ?', [$lower])->first()
            ?? User::whereRaw('LOWER(username) = ?', [$lower])->first());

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
