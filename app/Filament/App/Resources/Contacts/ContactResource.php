<?php

namespace App\Filament\App\Resources\Contacts;

use App\Filament\App\Pages\Inbox;
use App\Filament\App\Resources\Contacts\Pages\ManageContacts;
use App\Models\Contact;
use App\Models\User;
use App\Services\Conversations\ConversationVisibility;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use UnitEnum;

/**
 * Company address book. Contacts are created by WhatsApp itself (incoming
 * messages or "Nova conversa"); here they are named, annotated and tagged.
 */
class ContactResource extends Resource
{
    protected static ?string $model = Contact::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedIdentification;

    protected static string|UnitEnum|null $navigationGroup = 'Cadastros';

    protected static ?int $navigationSort = 5;

    protected static ?string $modelLabel = 'contato';

    protected static ?string $pluralModelLabel = 'contatos';

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                TextInput::make('name')
                    ->label('Nome')
                    ->maxLength(120)
                    ->placeholder(fn (?Contact $record) => $record?->phonebook_name ?: ($record?->push_name ?: 'Nome do contato'))
                    ->helperText('Em branco, vale o nome salvo na agenda do celular conectado ou, sem ele, o nome do perfil do WhatsApp.'),
                Select::make('tags')
                    ->label('Etiquetas')
                    ->relationship('tags', 'name')
                    ->multiple()
                    ->preload(),
                Textarea::make('notes')
                    ->label('Observações')
                    ->rows(4)
                    ->maxLength(5000),
            ])->columns(1);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query
                ->with('tags')
                ->withCount('conversations')
                ->withMax('conversations', 'last_message_at'))
            ->columns([
                TextColumn::make('display_name')
                    ->label('Nome')
                    ->description(fn (Contact $record) => $record->push_name && $record->push_name !== $record->display_name ? 'No WhatsApp: '.$record->push_name : null)
                    ->searchable(query: fn (Builder $query, string $search) => $query->where(fn (Builder $query) => $query
                        ->whereLike('name', "%{$search}%")
                        ->orWhereLike('phonebook_name', "%{$search}%")
                        ->orWhereLike('push_name', "%{$search}%")
                        ->when(preg_replace('/\D/', '', $search), fn (Builder $query, string $digits) => $query->orWhere('phone', 'like', "%{$digits}%"))))
                    ->sortable(['name', 'phonebook_name', 'push_name']),
                TextColumn::make('phone')
                    ->label('Telefone')
                    ->formatStateUsing(fn (?string $state) => $state ? Contact::formatPhone($state) : null)
                    ->placeholder('Oculto pelo WhatsApp'),
                TextColumn::make('tags.name')
                    ->label('Etiquetas')
                    ->badge()
                    ->color(fn (string $state, Contact $record) => $record->tags->firstWhere('name', $state)->color ?? 'gray')
                    ->visibleFrom('lg'),
                TextColumn::make('conversations_count')->label('Atendimentos')->sortable()->visibleFrom('lg'),
                TextColumn::make('conversations_max_last_message_at')->label('Última mensagem')->since()->sortable()->placeholder('—')->visibleFrom('md'),
            ])
            ->defaultSort('conversations_max_last_message_at', 'desc')
            ->filters([
                SelectFilter::make('tags')
                    ->label('Etiqueta')
                    ->relationship('tags', 'name')
                    ->multiple()
                    ->preload(),
            ])
            ->recordActions([
                Action::make('open')
                    ->label('Abrir conversa')
                    ->icon(Heroicon::OutlinedChatBubbleLeftRight)
                    ->color('gray')
                    ->url(fn (Contact $record) => ($id = self::latestReadableConversation($record)) ? Inbox::getUrl(['c' => $id]) : null)
                    ->visible(fn (Contact $record) => self::latestReadableConversation($record) !== null),
                EditAction::make(),
            ]);
    }

    /**
     * The most recent conversation of the contact that the user may open.
     */
    public static function latestReadableConversation(Contact $contact): ?int
    {
        // Memoized per contact for the request (the row asks twice: visible and url).
        return once(function () use ($contact): ?int {
            $user = Auth::guard('web')->user();

            if (! $user instanceof User) {
                return null;
            }

            $ids = app(ConversationVisibility::class)->readableConversationIds($user, $contact->id);

            return $ids === [] ? null : max($ids);
        });
    }

    public static function getPages(): array
    {
        return [
            'index' => ManageContacts::route('/'),
        ];
    }
}
