<?php

namespace App\Filament\App\Pages;

use App\Enums\InstanceStatus;
use App\Models\Conversation;
use App\Models\Instance;
use App\Models\User;
use App\Services\Conversations\ConversationStarter;
use App\Services\Conversations\ConversationStartException;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Components\Attributes\Unexposed;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\On;
use Livewire\Attributes\Url;

/**
 * Three-column chat screen: conversation list, thread and contact panel.
 * Each column is its own Livewire component that reloads records through the
 * tenant scope and the policies on every request.
 */
class Inbox extends Page
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedChatBubbleLeftRight;

    protected static ?string $navigationLabel = 'Atendimento';

    protected static ?string $title = 'Atendimento';

    protected static ?string $slug = 'atendimento';

    protected static ?int $navigationSort = 1;

    protected string $view = 'filament.app.pages.inbox';

    protected Width|string|null $maxContentWidth = Width::Full;

    #[Url(as: 'c')]
    public ?int $conversationId = null;

    public function mount(): void
    {
        if ($this->conversationId && ! $this->canOpen($this->conversationId)) {
            $this->conversationId = null;
        }
    }

    #[On('open-conversation')]
    public function openConversation(int $id): void
    {
        $this->conversationId = $this->canOpen($id) ? $id : null;
    }

    public function closeConversation(): void
    {
        $this->conversationId = null;
    }

    /**
     * Hooks for the theme: the page fills the screen below the topbar, and on
     * small screens an open conversation takes the page title's place.
     *
     * @return array<string>
     */
    #[Unexposed]
    public function getPageClasses(): array
    {
        return ['cw-inbox-page', $this->conversationId ? 'cw-inbox-open' : 'cw-inbox-closed'];
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('newConversation')
                ->label('Nova conversa')
                ->icon(Heroicon::OutlinedPlus)
                ->modalHeading('Nova conversa')
                ->modalDescription('O número é conferido no WhatsApp antes de abrir o atendimento.')
                ->modalSubmitActionLabel('Iniciar')
                ->modalWidth(Width::Medium)
                ->visible(fn () => $this->user()->tenant->isActive())
                ->schema([
                    Select::make('instance_id')
                        ->label('Conexão')
                        ->options(fn () => Instance::query()->where('status', InstanceStatus::Connected)->orderBy('label')->pluck('label', 'id'))
                        ->default(fn () => Instance::query()->where('status', InstanceStatus::Connected)->count() === 1
                            ? Instance::query()->where('status', InstanceStatus::Connected)->value('id')
                            : null)
                        ->required()
                        ->native(false),
                    TextInput::make('phone')
                        ->label('Número de WhatsApp')
                        ->placeholder('(11) 91234-5678')
                        ->helperText('Com DDD. Para outros países, inclua o código do país.')
                        ->tel()
                        ->required()
                        ->maxLength(30),
                ])
                ->action(function (array $data, Action $action, ConversationStarter $starter) {
                    $instance = Instance::query()->findOrFail($data['instance_id']);

                    try {
                        [$conversation, $created] = $starter->start($this->user(), $instance, $data['phone']);
                    } catch (ConversationStartException $e) {
                        Notification::make()->danger()->title($e->getMessage())->send();
                        $action->halt();

                        return;
                    }

                    if (! $created && ! $this->user()->can('view', $conversation)) {
                        Notification::make()
                            ->warning()
                            ->title('Este contato já está em atendimento')
                            ->body("Protocolo {$conversation->protocol}, com ".($conversation->user->name ?? 'a fila').'.')
                            ->send();

                        return;
                    }

                    if (! $created) {
                        Notification::make()->info()->title('Este contato já tem um atendimento em andamento.')->send();
                    }

                    $this->conversationId = $conversation->id;
                }),
        ];
    }

    private function canOpen(int $id): bool
    {
        $conversation = Conversation::query()->find($id);

        return $conversation !== null && $this->user()->can('view', $conversation);
    }

    private function user(): User
    {
        $user = Auth::guard('web')->user();
        abort_unless($user instanceof User, 403);

        return $user;
    }
}
