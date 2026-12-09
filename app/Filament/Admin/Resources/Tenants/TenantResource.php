<?php

namespace App\Filament\Admin\Resources\Tenants;

use App\Enums\TenantStatus;
use App\Filament\Admin\Resources\Tenants\Pages\CreateTenant;
use App\Filament\Admin\Resources\Tenants\Pages\EditTenant;
use App\Filament\Admin\Resources\Tenants\Pages\ListTenants;
use App\Jobs\Platform\PurgeTenant;
use App\Models\Tenant;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;

class TenantResource extends Resource
{
    protected static ?string $model = Tenant::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBuildingOffice2;

    protected static ?string $modelLabel = 'empresa';

    protected static ?string $pluralModelLabel = 'empresas';

    protected static ?string $recordTitleAttribute = 'name';

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Empresa')
                    ->columns(2)
                    ->schema([
                        TextInput::make('name')->label('Nome')->required()->maxLength(160)->columnSpanFull(),
                        TextInput::make('max_users')->label('Máximo de usuários')->integer()->minValue(1)->default(5)->required(),
                        TextInput::make('max_instances')->label('Máximo de conexões')->integer()->minValue(0)->default(1)->required(),
                        Select::make('timezone')
                            ->label('Fuso horário')
                            ->options(fn () => array_combine(timezone_identifiers_list(), timezone_identifiers_list()))
                            ->searchable()
                            ->default('America/Sao_Paulo')
                            ->required(),
                    ]),
                Section::make('Primeiro administrador')
                    ->description('Recebe um e-mail para definir a senha.')
                    ->visibleOn('create')
                    ->columns(2)
                    ->schema([
                        TextInput::make('admin_name')->label('Nome')->required()->maxLength(120),
                        TextInput::make('admin_email')
                            ->label('E-mail')
                            ->email()
                            ->required()
                            ->maxLength(190)
                            ->unique(table: 'users', column: 'email'),
                    ]),
            ])->columns(1);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')->label('Nome')->searchable()->sortable(),
                TextColumn::make('status')->label('Status')->badge(),
                TextColumn::make('users_count')
                    ->label('Usuários')
                    ->counts('users')
                    ->formatStateUsing(fn (int $state, Tenant $record) => "{$state} / {$record->max_users}"),
                TextColumn::make('max_instances')->label('Conexões (máx.)')->visibleFrom('md'),
                TextColumn::make('timezone')->label('Fuso')->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('created_at')->label('Criada em')->dateTime('d/m/Y H:i')->sortable()->visibleFrom('lg'),
            ])
            ->defaultSort('name')
            ->filters([
                SelectFilter::make('status')->options(TenantStatus::class),
            ])
            ->recordActions([
                EditAction::make(),
                ActionGroup::make([
                    static::suspendAction(),
                    static::reactivateAction(),
                    static::purgeAction(),
                ]),
            ]);
    }

    public static function suspendAction(): Action
    {
        return Action::make('suspend')
            ->label('Suspender')
            ->icon(Heroicon::OutlinedPauseCircle)
            ->color('warning')
            ->requiresConfirmation()
            ->modalDescription('Os usuários perdem o acesso e o envio é bloqueado. O recebimento continua sendo gravado.')
            ->visible(fn (Tenant $record) => $record->isActive())
            ->action(function (Tenant $record) {
                $record->update(['status' => TenantStatus::Suspended]);
                Notification::make()->title('Empresa suspensa')->success()->send();
            });
    }

    public static function reactivateAction(): Action
    {
        return Action::make('reactivate')
            ->label('Reativar')
            ->icon(Heroicon::OutlinedPlayCircle)
            ->color('success')
            ->requiresConfirmation()
            ->visible(fn (Tenant $record) => ! $record->isActive())
            ->action(function (Tenant $record) {
                $record->update(['status' => TenantStatus::Active]);
                Notification::make()->title('Empresa reativada')->success()->send();
            });
    }

    public static function purgeAction(): Action
    {
        return Action::make('purge')
            ->label('Excluir')
            ->icon(Heroicon::OutlinedTrash)
            ->color('danger')
            ->requiresConfirmation()
            ->modalHeading('Excluir empresa')
            ->modalDescription('Remove as conexões do WhatsApp, todos os dados e as mídias. Não pode ser desfeito.')
            ->schema([
                TextInput::make('confirmation')
                    ->label('Digite o nome da empresa para confirmar')
                    ->required()
                    ->rule(fn (Tenant $record) => function (string $attribute, mixed $value, \Closure $fail) use ($record) {
                        if ($value !== $record->name) {
                            $fail('O nome digitado não confere.');
                        }
                    }),
            ])
            ->action(function (Tenant $record) {
                // Block access right away; the job does the heavy lifting.
                $record->update(['status' => TenantStatus::Suspended]);
                PurgeTenant::dispatch($record->id);
                Notification::make()->title('Exclusão agendada')->body('A empresa foi suspensa e será removida em instantes.')->success()->send();
            });
    }

    public static function getPages(): array
    {
        return [
            'index' => ListTenants::route('/'),
            'create' => CreateTenant::route('/create'),
            'edit' => EditTenant::route('/{record}/edit'),
        ];
    }
}
