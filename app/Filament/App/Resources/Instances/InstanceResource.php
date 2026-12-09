<?php

namespace App\Filament\App\Resources\Instances;

use App\Enums\InstanceStatus;
use App\Filament\App\Resources\Instances\Pages\ManageInstances;
use App\Models\Instance;
use App\Services\Evolution\Exceptions\EvolutionException;
use App\Services\Instances\InstanceManager;
use BackedEnum;
use Closure;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Support\Facades\Log;
use UnitEnum;

class InstanceResource extends Resource
{
    protected static ?string $model = Instance::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedDevicePhoneMobile;

    protected static string|UnitEnum|null $navigationGroup = 'Cadastros';

    protected static ?int $navigationSort = 10;

    protected static ?string $modelLabel = 'conexão';

    protected static ?string $pluralModelLabel = 'conexões';

    protected static ?string $recordTitleAttribute = 'label';

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                TextInput::make('label')
                    ->label('Nome da conexão')
                    ->helperText('Apenas um rótulo para identificar o número.')
                    ->required()
                    ->maxLength(80),
                Select::make('department_id')
                    ->label('Setor padrão')
                    ->helperText('Conversas novas desta conexão entram na fila deste setor.')
                    ->relationship('department', 'name')
                    ->preload()
                    ->required(),
            ])->columns(1);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('label')->label('Conexão')->searchable()->sortable()->wrap()
                    ->description(fn (Instance $record) => $record->profile_name),
                TextColumn::make('phone_number')->label('Número')->placeholder('—')->visibleFrom('md')
                    ->formatStateUsing(fn (?string $state) => $state ? '+'.$state : null),
                TextColumn::make('status')->label('Status')->badge()->wrap()
                    ->description(fn (Instance $record) => $record->last_error),
                TextColumn::make('department.name')->label('Setor padrão')->visibleFrom('lg'),
                TextColumn::make('connected_at')->label('Conectada desde')->since()->placeholder('—')->visibleFrom('lg'),
            ])
            ->poll('15s')
            ->recordActions([
                static::connectAction(),
                ActionGroup::make([
                    EditAction::make(),
                    self::gatewayAction('restart', 'Reiniciar', Heroicon::OutlinedArrowPath, 'gray',
                        fn (InstanceManager $m, Instance $r) => $m->restart($r), 'Conexão reiniciada'),
                    self::gatewayAction('disconnect', 'Desconectar', Heroicon::OutlinedSignalSlash, 'warning',
                        fn (InstanceManager $m, Instance $r) => $m->disconnect($r), 'Conexão desconectada', confirm: 'O WhatsApp deste número será desconectado do ChatWapp.')
                        ->visible(fn (Instance $record) => $record->status !== InstanceStatus::Disconnected),
                    self::gatewayAction('delete', 'Excluir', Heroicon::OutlinedTrash, 'danger',
                        fn (InstanceManager $m, Instance $r) => $m->delete($r), 'Conexão excluída', confirm: 'A conexão é removida do WhatsApp. O histórico de conversas é mantido.', ability: 'delete'),
                ]),
            ]);
    }

    public static function connectAction(): Action
    {
        return Action::make('connect')
            ->label('Conectar')
            ->icon(Heroicon::OutlinedQrCode)
            ->color('success')
            ->visible(fn (Instance $record) => ! $record->isConnected())
            ->authorize(fn (Instance $record) => auth()->user()->can('update', $record))
            ->modalHeading(fn (Instance $record) => 'Conectar '.$record->label)
            ->modalDescription('No celular, abra o WhatsApp › Aparelhos conectados › Conectar um aparelho e aponte para o QR Code.')
            ->modalWidth('md')
            ->modalSubmitAction(false)
            ->modalCancelActionLabel('Fechar')
            ->modalContent(fn (Instance $record) => view('filament.app.instances.qr-modal', ['instanceId' => $record->id]));
    }

    /**
     * @param  Closure(InstanceManager, Instance): void  $operation
     */
    private static function gatewayAction(string $name, string $label, Heroicon $icon, string $color, Closure $operation, string $success, ?string $confirm = null, string $ability = 'update'): Action
    {
        $action = Action::make($name)
            ->label($label)
            ->icon($icon)
            ->color($color)
            ->authorize(fn (Instance $record) => auth()->user()->can($ability, $record))
            ->action(function (Instance $record, InstanceManager $manager) use ($operation, $success) {
                try {
                    $operation($manager, $record);
                    Notification::make()->title($success)->success()->send();
                } catch (EvolutionException $e) {
                    Log::warning('Gateway action failed', ['instance_id' => $record->id, 'error' => $e->getMessage()]);
                    Notification::make()->title('Não foi possível falar com o WhatsApp agora')->body('Tente novamente em instantes.')->danger()->send();
                }
            });

        return $confirm ? $action->requiresConfirmation()->modalDescription($confirm) : $action;
    }

    public static function getPages(): array
    {
        return [
            'index' => ManageInstances::route('/'),
        ];
    }
}
