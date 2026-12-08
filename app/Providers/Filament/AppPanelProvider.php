<?php

namespace App\Providers\Filament;

use App\Http\Middleware\ApplyTenantTimezone;
use App\Http\Middleware\EnsureTenantIsActive;
use App\Http\Middleware\ForbidCrossTenantAccess;
use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Support\Assets\Js;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\View\Middleware\ShareErrorsFromSession;

/**
 * Tenant panel. The tenant comes from the authenticated user (no slug in URL,
 * no Filament ->tenant()).
 */
class AppPanelProvider extends PanelProvider
{
    public function panel(Panel $panel): Panel
    {
        return Branding::apply($panel)
            ->default()
            ->id('app')
            ->path('app')
            ->authGuard('web')
            ->authPasswordBroker('users')
            ->login()
            ->passwordReset()
            ->profile(isSimple: false)
            ->assets([Js::make('inbox', resource_path('js/filament/inbox.js'))])
            ->discoverResources(in: app_path('Filament/App/Resources'), for: 'App\\Filament\\App\\Resources')
            ->discoverPages(in: app_path('Filament/App/Pages'), for: 'App\\Filament\\App\\Pages')
            ->discoverWidgets(in: app_path('Filament/App/Widgets'), for: 'App\\Filament\\App\\Widgets')
            ->middleware([
                EncryptCookies::class,
                AddQueuedCookiesToResponse::class,
                StartSession::class,
                AuthenticateSession::class,
                ShareErrorsFromSession::class,
                PreventRequestForgery::class,
                SubstituteBindings::class,
                DisableBladeIconComponents::class,
                DispatchServingFilamentEvent::class,
            ])
            ->authMiddleware([
                // First: company code never runs inside a crossing left open earlier in the request.
                ForbidCrossTenantAccess::class,
                // Before Authenticate so a suspended company is logged out with a message, not a 403.
                EnsureTenantIsActive::class,
                Authenticate::class,
                ApplyTenantTimezone::class,
            ], isPersistent: true);
    }
}
