<?php

namespace App\Filament\App\Resources\QuickReplies;

use App\Filament\App\Resources\QuickReplies\Pages\ManageQuickReplies;
use App\Models\QuickReply;
use App\Support\MessageTemplate;
use BackedEnum;
use Closure;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use UnitEnum;

class QuickReplyResource extends Resource
{
    protected static ?string $model = QuickReply::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBolt;

    protected static string|UnitEnum|null $navigationGroup = 'Cadastros';

    protected static ?int $navigationSort = 40;

    protected static ?string $modelLabel = 'resposta rápida';

    protected static ?string $pluralModelLabel = 'respostas rápidas';

    protected static ?string $navigationLabel = 'Respostas rápidas';

    protected static ?string $slug = 'quick-replies';

    protected static ?string $recordTitleAttribute = 'shortcut';

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                TextInput::make('shortcut')
                    ->label('Atalho')
                    ->prefix('/')
                    ->required()
                    ->maxLength(40)
                    ->regex('/^\/?[a-z0-9][a-z0-9_-]*$/i')
                    ->validationMessages(['regex' => 'Use só letras, números, - e _, sem espaços.'])
                    ->helperText('No atendimento, digite / e o atalho.')
                    ->dehydrateStateUsing(fn (?string $state) => QuickReply::normalizeShortcut($state))
                    // Unique per company, compared the way it is stored (lowercase, no slash).
                    ->rule(fn (?QuickReply $record) => function (string $attribute, mixed $value, Closure $fail) use ($record): void {
                        $taken = QuickReply::query()
                            ->where('shortcut', QuickReply::normalizeShortcut((string) $value))
                            ->when($record, fn ($query) => $query->whereKeyNot($record->getKey()))
                            ->exists();

                        if ($taken) {
                            $fail('Já existe uma resposta rápida com esse atalho.');
                        }
                    }),
                Textarea::make('body')
                    ->label('Mensagem')
                    ->required()
                    ->rows(5)
                    ->maxLength(4096)
                    ->helperText(MessageTemplate::help()),
            ])->columns(1);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('shortcut')->label('Atalho')->formatStateUsing(fn (string $state) => '/'.$state)->searchable()->sortable()->weight('medium'),
                TextColumn::make('body')->label('Mensagem')->limit(90)->wrap()->searchable(),
            ])
            ->defaultSort('shortcut')
            ->recordActions([
                EditAction::make(),
                DeleteAction::make(),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ManageQuickReplies::route('/'),
        ];
    }
}
