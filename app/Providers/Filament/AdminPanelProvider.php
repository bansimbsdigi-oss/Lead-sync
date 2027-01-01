<?php

namespace App\Providers\Filament;

use App\Filament\Pages\Auth\Login;
use App\Filament\Support\InitialsAvatar;
use App\Notifications\AlertNotification;
use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Pages\Dashboard;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Support\Colors\Color;
use Filament\Support\Enums\Width;
use Filament\Support\Facades\FilamentTimezone;
use Filament\View\PanelsRenderHook;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\View\Middleware\ShareErrorsFromSession;

class AdminPanelProvider extends PanelProvider
{
    public function boot(): void
    {
        // Show dates and times in the team's timezone. They are still stored as UTC.
        FilamentTimezone::set(fn () => AlertNotification::timezone());
    }

    public function panel(Panel $panel): Panel
    {
        return $panel
            ->default()
            ->id('admin')
            ->path('admin')
            ->login(Login::class)
            ->brandName('Lead Sync')
            ->brandLogo(fn () => asset('images/logo.svg'))
            ->darkModeBrandLogo(fn () => asset('images/logo-dark.svg'))
            ->brandLogoHeight('2rem')
            ->favicon(fn () => asset('favicon.svg'))
            ->colors([
                'primary' => Color::Teal,
                'gray' => Color::Stone,
                'success' => Color::Green,
                'warning' => Color::Amber,
                'danger' => Color::Red,
                'info' => Color::Blue,
            ])
            ->font('Plus Jakarta Sans')
            ->defaultAvatarProvider(InitialsAvatar::class)
            ->sidebarWidth('17rem')
            ->sidebarCollapsibleOnDesktop()
            // Full width for tables; create, edit and view pages set their own, narrower width.
            ->maxContentWidth(Width::Full)
            ->unsavedChangesAlerts()
            ->globalSearchDebounce('500ms')
            // A small static stylesheet: no build step. The version changes when the file does.
            ->renderHook(PanelsRenderHook::STYLES_AFTER, fn () => sprintf(
                // Filament loads the font up to bold; the headings also use extra bold.
                '<link rel="stylesheet" href="https://fonts.bunny.net/css?family=plus-jakarta-sans:800&display=swap">'
                .'<link rel="stylesheet" href="%s?v=%s">',
                e(asset('css/admin.css')),
                filemtime(public_path('css/admin.css')),
            ))
            ->navigationGroups(['Leads', 'Setup', 'Logs'])
            ->discoverResources(in: app_path('Filament/Resources'), for: 'App\Filament\Resources')
            ->discoverPages(in: app_path('Filament/Pages'), for: 'App\Filament\Pages')
            ->pages([
                Dashboard::class,
            ])
            ->discoverWidgets(in: app_path('Filament/Widgets'), for: 'App\Filament\Widgets')
            ->middleware([
                DisableBladeIconComponents::class,
                EncryptCookies::class,
                AddQueuedCookiesToResponse::class,
                StartSession::class,
                ShareErrorsFromSession::class,
                PreventRequestForgery::class,
                AuthenticateSession::class,
                SubstituteBindings::class,
                DispatchServingFilamentEvent::class,
            ])
            ->authMiddleware([
                Authenticate::class,
            ]);
    }
}
