<?php

namespace App\Filament\App\Widgets;

use App\Filament\App\Widgets\Concerns\ReportsOnConversations;
use App\Models\Contact;
use App\Models\Instance;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget;

/**
 * The company's WhatsApp connections and their status. Admins and supervisors only.
 */
class ConnectionsStatus extends TableWidget
{
    use ReportsOnConversations;

    protected static ?int $sort = 4;

    protected int|string|array $columnSpan = 'full';

    protected static ?string $heading = 'Conexões';

    public static function canView(): bool
    {
        return static::canViewManagerReports();
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(fn () => Instance::query()->with('department:id,name'))
            ->defaultSort('label')
            ->paginated(false)
            ->emptyStateHeading('Nenhuma conexão cadastrada')
            ->columns([
                TextColumn::make('label')->label('Conexão')->weight('medium'),
                TextColumn::make('phone_number')->label('Número')->formatStateUsing(fn (?string $state) => $state ? Contact::formatPhone($state) : null)->placeholder('—')->visibleFrom('md'),
                TextColumn::make('department.name')->label('Setor padrão')->visibleFrom('lg'),
                TextColumn::make('status')->label('Status')->badge(),
                TextColumn::make('connected_at')->label('Conectada desde')->since()->placeholder('—')->visibleFrom('lg'),
            ]);
    }
}
