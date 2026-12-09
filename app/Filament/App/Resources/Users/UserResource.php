<?php

namespace App\Filament\App\Resources\Users;

use App\Enums\UserRole;
use App\Filament\App\Resources\Users\Pages\ManageUsers;
use App\Models\User;
use App\Services\UserInvitation;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Support\Facades\Auth;
use UnitEnum;

class UserResource extends Resource
{
    protected static ?string $model = User::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedUsers;

    protected static string|UnitEnum|null $navigationGroup = 'Cadastros';

    protected static ?int $navigationSort = 30;

    protected static ?string $modelLabel = 'usuário';

    protected static ?string $pluralModelLabel = 'usuários';

    protected static ?string $recordTitleAttribute = 'name';

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                TextInput::make('name')
                    ->label('Nome')
                    ->required()
                    ->maxLength(120),
                TextInput::make('email')
                    ->label('E-mail')
                    ->email()
                    ->required()
                    ->maxLength(190)
                    // E-mail is unique on the whole platform (login has no tenant).
                    ->unique(table: 'users', column: 'email', ignoreRecord: true),
                Select::make('role')
                    ->label('Papel')
                    ->options(UserRole::class)
                    ->default(UserRole::Agent)
                    ->required()
                    ->disabled(fn (?User $record) => $record?->is(Auth::user()))
                    ->dehydrated(fn (?User $record) => ! $record?->is(Auth::user())),
                Select::make('departments')
                    ->label('Setores')
                    ->relationship('departments', 'name')
                    ->multiple()
                    ->preload(),
            ])->columns(1);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')->label('Nome')->searchable()->sortable(),
                TextColumn::make('email')->label('E-mail')->searchable()->visibleFrom('md'),
                TextColumn::make('role')->label('Papel')->badge(),
                TextColumn::make('departments.name')->label('Setores')->badge()->color('gray')->visibleFrom('lg'),
            ])
            ->defaultSort('name')
            ->filters([
                SelectFilter::make('role')->label('Papel')->options(UserRole::class),
            ])
            ->recordActions([
                EditAction::make(),
                Action::make('resendInvitation')
                    ->label('Reenviar convite')
                    ->icon(Heroicon::OutlinedEnvelope)
                    ->color('gray')
                    ->requiresConfirmation()
                    ->authorize(fn (User $record) => Auth::user()->can('update', $record))
                    ->action(function (User $record) {
                        app(UserInvitation::class)->send($record);
                        Notification::make()->title('Convite reenviado')->success()->send();
                    }),
                DeleteAction::make(),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ManageUsers::route('/'),
        ];
    }
}
