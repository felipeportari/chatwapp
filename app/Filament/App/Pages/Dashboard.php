<?php

namespace App\Filament\App\Pages;

use App\Support\ReportPeriod;
use Filament\Forms\Components\Select;
use Filament\Pages\Dashboard as BaseDashboard;
use Filament\Pages\Dashboard\Concerns\HasFiltersForm;
use Filament\Schemas\Schema;

/**
 * Company dashboard. Every number is computed over the conversations the user
 * may see (admin: all; supervisor: their departments; agent: their own and
 * their queues).
 */
class Dashboard extends BaseDashboard
{
    use HasFiltersForm;

    public function filtersForm(Schema $schema): Schema
    {
        return $schema->components([
            Select::make('period')
                ->label('Período')
                ->options(ReportPeriod::OPTIONS)
                ->default('today')
                ->selectablePlaceholder(false),
        ]);
    }

    public function getColumns(): int|array
    {
        return ['default' => 1, 'xl' => 2];
    }
}
