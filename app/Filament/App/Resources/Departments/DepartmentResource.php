<?php

namespace App\Filament\App\Resources\Departments;

use App\Filament\App\Resources\Departments\Pages\ManageDepartments;
use App\Models\Conversation;
use App\Models\Department;
use App\Models\Instance;
use BackedEnum;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use UnitEnum;

class DepartmentResource extends Resource
{
    protected static ?string $model = Department::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedRectangleGroup;

    protected static string|UnitEnum|null $navigationGroup = 'Cadastros';

    protected static ?int $navigationSort = 20;

    protected static ?string $modelLabel = 'setor';

    protected static ?string $pluralModelLabel = 'setores';

    protected static ?string $recordTitleAttribute = 'name';

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                TextInput::make('name')
                    ->label('Nome')
                    ->required()
                    ->maxLength(120)
                    ->scopedUnique(),
                Select::make('users')
                    ->label('Usuários')
                    ->relationship('users', 'name')
                    ->multiple()
                    ->preload(),
            ])->columns(1);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')->label('Nome')->searchable()->sortable(),
                TextColumn::make('users_count')->label('Usuários')->counts('users'),
            ])
            ->defaultSort('name')
            ->recordActions([
                EditAction::make(),
                DeleteAction::make()
                    // Connections and conversations keep their department (history and reports).
                    ->before(function (DeleteAction $action, Department $record): void {
                        $reason = match (true) {
                            Instance::withTrashed()->where('department_id', $record->id)->exists() => 'Há conexões que usam este setor. Troque o setor delas antes.',
                            Conversation::query()->where('department_id', $record->id)->exists() => 'Este setor tem atendimentos registrados e não pode ser excluído.',
                            default => null,
                        };

                        if ($reason) {
                            Notification::make()->warning()->title('Não foi possível excluir o setor')->body($reason)->send();
                            $action->cancel();
                        }
                    }),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ManageDepartments::route('/'),
        ];
    }
}
