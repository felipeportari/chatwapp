<?php

namespace App\Filament\Admin\Widgets;

use App\Models\Tenant;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget;
use Illuminate\Database\Eloquent\Builder;

/**
 * Usage of each company against its limits.
 */
class TenantUsage extends TableWidget
{
    protected static ?int $sort = 3;

    protected int|string|array $columnSpan = 'full';

    protected static ?string $heading = 'Uso por empresa';

    public function table(Table $table): Table
    {
        return $table
            ->query(fn () => Tenant::query()->withCount([
                'users',
                'instances',
                'messages as messages_30d_count' => fn (Builder $query) => $query->where('created_at', '>=', now()->subDays(30)),
            ]))
            ->defaultSort('name')
            ->columns([
                TextColumn::make('name')->label('Empresa')->searchable()->weight('medium'),
                TextColumn::make('status')->label('Status')->badge(),
                TextColumn::make('users_count')
                    ->label('Usuários')
                    ->formatStateUsing(fn (int $state, Tenant $record) => "{$state} / {$record->max_users}")
                    ->color(fn (int $state, Tenant $record) => $state >= $record->max_users ? 'warning' : null),
                TextColumn::make('instances_count')
                    ->label('Conexões')
                    ->formatStateUsing(fn (int $state, Tenant $record) => "{$state} / {$record->max_instances}")
                    ->color(fn (int $state, Tenant $record) => $state >= $record->max_instances ? 'warning' : null),
                TextColumn::make('messages_30d_count')->label('Mensagens (30 dias)')->numeric(thousandsSeparator: '.')->sortable()->visibleFrom('md'),
            ]);
    }
}
