<?php

namespace App\Providers\Filament;

use Filament\Panel;
use Filament\Support\Colors\Color;

/**
 * Shared ChatWapp identity for both panels (no per-tenant branding).
 */
final class Branding
{
    public static function apply(Panel $panel): Panel
    {
        return $panel
            ->brandName('ChatWapp')
            ->brandLogo(fn () => view('filament.brand.logo'))
            ->brandLogoHeight('2rem')
            ->favicon(asset('favicon.svg'))
            ->colors([
                'primary' => Color::Green,
                'gray' => Color::Zinc,
            ])
            ->darkMode(true)
            ->viteTheme('resources/css/filament/app/theme.css')
            ->sidebarCollapsibleOnDesktop()
            ->databaseNotifications(false)
            ->spa();
    }
}
