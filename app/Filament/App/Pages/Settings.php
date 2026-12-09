<?php

namespace App\Filament\App\Pages;

use App\Models\Setting;
use App\Models\User;
use App\Support\BusinessHours;
use App\Support\MessageTemplate;
use BackedEnum;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TimePicker;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Auth;
use UnitEnum;

/**
 * Company settings, editable by admins: timezone, read receipts, signature,
 * business hours and the automatic messages.
 *
 * @property-read Schema $form
 */
class Settings extends Page
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCog6Tooth;

    protected static string|UnitEnum|null $navigationGroup = 'Cadastros';

    protected static ?int $navigationSort = 90;

    protected static ?string $navigationLabel = 'Configurações';

    protected static ?string $title = 'Configurações';

    protected static ?string $slug = 'settings';

    protected string $view = 'filament.app.pages.settings';

    /** @var array<string, mixed>|null */
    public ?array $data = [];

    public static function canAccess(): bool
    {
        $user = Auth::guard('web')->user();

        return $user instanceof User && $user->isAdmin();
    }

    public function mount(): void
    {
        $settings = Setting::current();

        $this->form->fill([
            'timezone' => $this->user()->tenant->timezone,
            'mark_as_read' => $settings->mark_as_read,
            'signature_enabled' => $settings->signature_enabled,
            'business_hours' => array_replace_recursive(BusinessHours::defaults(), $settings->business_hours ?? []),
            'greeting_enabled' => $settings->greeting_enabled,
            'greeting_message' => $settings->greeting_message,
            'away_enabled' => $settings->away_enabled,
            'away_message' => $settings->away_message,
            'closing_enabled' => $settings->closing_enabled,
            'closing_message' => $settings->closing_message,
        ]);
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->statePath('data')
            ->components([
                Section::make('Geral')
                    ->schema([
                        Select::make('timezone')
                            ->label('Fuso horário')
                            ->options(fn () => array_combine(timezone_identifiers_list(), timezone_identifiers_list()))
                            ->searchable()
                            ->required()
                            ->in(timezone_identifiers_list()),
                        Toggle::make('mark_as_read')
                            ->label('Confirmar leitura no WhatsApp')
                            ->helperText('Quando quem está com a conversa abre as mensagens, o cliente vê os dois tiques azuis.'),
                        Toggle::make('signature_enabled')
                            ->label('Assinar mensagens com o nome do atendente')
                            ->helperText('As mensagens começam com o nome em negrito, ex.: *Ana:*'),
                    ]),

                Section::make('Horário de atendimento')
                    ->description('Fora deste horário, a mensagem de ausência substitui a saudação.')
                    ->schema([
                        Toggle::make('business_hours.enabled')
                            ->label('Usar horário de atendimento')
                            ->live(),
                        Grid::make(1)
                            ->visible(fn (Get $get) => (bool) $get('business_hours.enabled'))
                            // Phones: the day on one row, opening and closing side by side below it.
                            ->schema(collect(BusinessHours::DAYS)->map(fn (string $label, int $day) => Grid::make(['default' => 2, 'sm' => 3])
                                ->schema([
                                    Toggle::make("business_hours.days.{$day}.open")->label($label)->inline(false)->live()
                                        ->columnSpan(['default' => 2, 'sm' => 1]),
                                    TimePicker::make("business_hours.days.{$day}.from")
                                        ->label('Abre às')
                                        ->seconds(false)
                                        ->timezone('UTC') // wall-clock time in the company's timezone: no conversion
                                        ->visible(fn (Get $get) => (bool) $get("business_hours.days.{$day}.open"))
                                        ->required(fn (Get $get) => (bool) $get("business_hours.days.{$day}.open")),
                                    TimePicker::make("business_hours.days.{$day}.to")
                                        ->label('Fecha às')
                                        ->seconds(false)
                                        ->timezone('UTC') // wall-clock time in the company's timezone: no conversion
                                        ->visible(fn (Get $get) => (bool) $get("business_hours.days.{$day}.open"))
                                        ->required(fn (Get $get) => (bool) $get("business_hours.days.{$day}.open"))
                                        ->after("business_hours.days.{$day}.from")
                                        ->validationMessages(['after' => 'O fechamento deve ser depois da abertura.']),
                                ]))->values()->all()),
                    ]),

                Section::make('Mensagens automáticas')
                    ->description('Cada uma é enviada no máximo uma vez por atendimento. '.MessageTemplate::help())
                    ->schema([
                        ...$this->autoMessageFields('greeting', 'Saudação', 'Enviada quando um cliente inicia um atendimento dentro do horário.'),
                        ...$this->autoMessageFields('away', 'Ausência', 'Enviada quando um cliente escreve fora do horário e ninguém assumiu a conversa.'),
                        ...$this->autoMessageFields('closing', 'Encerramento', 'Enviada quando o atendimento é finalizado.'),
                    ]),
            ]);
    }

    public function save(): void
    {
        $data = $this->form->getState();

        $this->user()->tenant->forceFill(['timezone' => $data['timezone']])->save();

        $settings = Setting::current();
        // Fields hidden by their toggle are not submitted: keep what was stored.
        $message = fn (string $key) => array_key_exists($key, $data) ? (trim((string) $data[$key]) ?: null) : $settings->{$key};

        $settings->forceFill([
            'mark_as_read' => (bool) $data['mark_as_read'],
            'signature_enabled' => (bool) $data['signature_enabled'],
            'business_hours' => $this->businessHours(array_replace_recursive(
                BusinessHours::defaults(),
                $settings->business_hours ?? [],
                $data['business_hours'] ?? [],
            )),
            'greeting_enabled' => (bool) $data['greeting_enabled'],
            'greeting_message' => $message('greeting_message'),
            'away_enabled' => (bool) $data['away_enabled'],
            'away_message' => $message('away_message'),
            'closing_enabled' => (bool) $data['closing_enabled'],
            'closing_message' => $message('closing_message'),
        ])->save();

        Notification::make()->success()->title('Configurações salvas.')->send();
    }

    /**
     * @return list<Toggle|Textarea>
     */
    private function autoMessageFields(string $key, string $label, string $help): array
    {
        return [
            Toggle::make("{$key}_enabled")->label($label)->helperText($help)->live(),
            Textarea::make("{$key}_message")
                ->hiddenLabel()
                ->rows(3)
                ->maxLength(2000)
                ->visible(fn (Get $get) => (bool) $get("{$key}_enabled"))
                ->required(fn (Get $get) => (bool) $get("{$key}_enabled")),
        ];
    }

    /**
     * Keeps only the known keys, with times as HH:MM.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function businessHours(array $input): array
    {
        $hours = ['enabled' => (bool) ($input['enabled'] ?? false), 'days' => []];

        foreach (array_keys(BusinessHours::DAYS) as $day) {
            $row = $input['days'][$day] ?? $input['days'][(string) $day] ?? [];
            $hours['days'][(string) $day] = [
                'open' => (bool) ($row['open'] ?? false),
                'from' => substr((string) ($row['from'] ?? '08:00'), 0, 5),
                'to' => substr((string) ($row['to'] ?? '18:00'), 0, 5),
            ];
        }

        return $hours;
    }

    private function user(): User
    {
        /** @var User $user */
        $user = Auth::guard('web')->user();

        return $user;
    }
}
