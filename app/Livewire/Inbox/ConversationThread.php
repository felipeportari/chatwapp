<?php

namespace App\Livewire\Inbox;

use App\Enums\ConversationEventType;
use App\Enums\ConversationStatus;
use App\Livewire\Inbox\Concerns\InteractsWithInbox;
use App\Models\Conversation;
use App\Models\ConversationEvent;
use App\Models\Department;
use App\Models\Message;
use App\Models\QuickReply;
use App\Models\User;
use App\Services\Conversations\ConversationActionException;
use App\Services\Conversations\ConversationVisibility;
use App\Services\Conversations\ConversationWorkflow;
use App\Services\Outbound\OutboundMessageException;
use App\Services\Outbound\OutboundMessenger;
use App\Support\MessageTemplate;
use Closure;
use Filament\Actions\Action;
use Filament\Actions\Concerns\InteractsWithActions;
use Filament\Actions\Contracts\HasActions;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Concerns\InteractsWithSchemas;
use Filament\Schemas\Contracts\HasSchemas;
use Filament\Support\Enums\Size;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;

/**
 * Middle column: the messages and events of the contact (current conversation
 * plus the history the user may read), the attendance actions and the composer.
 */
class ConversationThread extends Component implements HasActions, HasSchemas
{
    use InteractsWithActions;
    use InteractsWithInbox;
    use InteractsWithSchemas; // brings WithFileUploads

    #[Locked]
    public int $conversationId;

    public string $body = '';

    /** @var TemporaryUploadedFile|null */
    public $upload = null;

    public ?int $replyToId = null;

    public int $limit = 50;

    /** Fresh copy for the current request; never serialized to the browser. */
    private ?Conversation $current = null;

    public function mount(ConversationWorkflow $workflow): void
    {
        $workflow->markRead($this->conversation(), $this->user());
    }

    /**
     * @return array<string, string>
     */
    public function getListeners(): array
    {
        $tenant = $this->user()->tenant_id;

        return [
            "echo-private:tenant.{$tenant}.conversation.{$this->conversationId},.message.updated" => 'onMessageUpdated',
            "echo-private:tenant.{$tenant},.conversation.updated" => 'onConversationUpdated',
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public function onConversationUpdated(array $payload): void
    {
        if ((int) ($payload['conversation_id'] ?? 0) !== $this->conversationId) {
            $this->skipRender();
        }
    }

    public function onMessageUpdated(ConversationWorkflow $workflow): void
    {
        $this->refreshThread($workflow);
        $this->dispatch('inbox-thread-updated');
    }

    /**
     * Realtime/poll refresh. The agent holding the conversation keeps it read.
     */
    public function refreshThread(ConversationWorkflow $workflow): void
    {
        $conversation = Conversation::query()->find($this->conversationId);

        if ($conversation && $this->user()->can('view', $conversation)) {
            $workflow->markRead($conversation, $this->user());
        }
    }

    public function send(OutboundMessenger $messenger): void
    {
        $conversation = $this->conversation();

        $this->validate([
            'body' => ['nullable', 'string', 'max:4096'],
            'upload' => ['nullable', 'file', 'max:'.OutboundMessenger::MAX_FILE_KB],
        ], [], ['body' => 'mensagem', 'upload' => 'arquivo']);

        $quoted = $this->replyToId ? $this->readableMessage($this->replyToId) : null;

        try {
            if ($this->upload) {
                $messenger->sendFile($conversation, $this->user(), $this->upload, $this->body, $quoted);
            } else {
                $messenger->sendText($conversation, $this->user(), $this->body, $quoted);
            }
        } catch (OutboundMessageException $e) {
            Notification::make()->danger()->title($e->getMessage())->send();

            return;
        }

        $this->reset('body', 'upload', 'replyToId');
        $this->dispatch('inbox-thread-sent');
    }

    public function removeUpload(): void
    {
        $this->upload = null;
    }

    public function retry(int $messageId, OutboundMessenger $messenger): void
    {
        $message = $this->readableMessage($messageId);

        if (! $message || ! $this->user()->can('retry', $message)) {
            Notification::make()->danger()->title('Esta mensagem não pode ser reenviada.')->send();

            return;
        }

        $messenger->retry($message, $this->user());
    }

    public function replyTo(int $messageId): void
    {
        $message = $this->readableMessage($messageId);
        $this->replyToId = $message?->wa_message_id ? $message->id : null;
        $this->dispatch('inbox-composer-focus');
    }

    public function cancelReply(): void
    {
        $this->replyToId = null;
    }

    public function assume(ConversationWorkflow $workflow): void
    {
        // Someone may have taken it a moment ago (and it may no longer be visible to this user).
        $current = Conversation::query()->find($this->conversationId);

        if (! $current || $current->status !== ConversationStatus::Pending) {
            Notification::make()->warning()->title($current?->status === ConversationStatus::Open
                ? 'Outro atendente já assumiu esta conversa.'
                : 'Esta conversa não está mais aguardando atendimento.')->send();

            return;
        }

        $this->attempt(fn () => $workflow->assume($this->conversation(), $this->user()), 'Atendimento assumido.');
        $this->dispatch('inbox-composer-focus');
    }

    public function transferAction(): Action
    {
        return Action::make('transfer')
            ->label('Transferir')
            ->icon(Heroicon::OutlinedArrowsRightLeft)
            ->visible(fn (): bool => $this->allows('transfer'))
            ->modalHeading('Transferir atendimento')
            ->modalDescription('Sem atendente escolhido, a conversa volta para a fila do setor.')
            ->modalSubmitActionLabel('Transferir')
            ->modalWidth('md')
            ->schema([
                Select::make('department_id')
                    ->label('Setor')
                    ->options(fn (): array => Department::query()->orderBy('name')->pluck('name', 'id')->all())
                    ->required()
                    ->live()
                    ->afterStateUpdated(fn (Set $set) => $set('user_id', null)),
                Select::make('user_id')
                    ->label('Atendente')
                    ->placeholder('Fila do setor')
                    ->options(fn (Get $get): array => $this->departmentMembers($get('department_id')))
                    ->searchable()
                    ->visible(fn (Get $get): bool => filled($get('department_id'))),
                Textarea::make('note')
                    ->label('Nota para quem recebe')
                    ->helperText('Só a equipe vê. Nunca é enviada ao cliente.')
                    ->rows(3)
                    ->maxLength(1000),
            ])
            ->action(function (array $data, Action $action): void {
                $this->attempt(fn () => app(ConversationWorkflow::class)->transfer(
                    $this->conversation(),
                    $this->user(),
                    (int) $data['department_id'],
                    filled($data['user_id'] ?? null) ? (int) $data['user_id'] : null,
                    $data['note'] ?? null,
                ), 'Atendimento transferido.', $action);
            });
    }

    public function closeAction(): Action
    {
        return Action::make('close')
            ->label('Finalizar')
            ->icon(Heroicon::OutlinedCheckCircle)
            ->color('gray')
            ->size(Size::Small)
            ->labeledFrom('2xl')
            ->tooltip('Finalizar atendimento')
            ->visible(fn (): bool => $this->allows('close'))
            ->requiresConfirmation()
            ->modalIcon(Heroicon::OutlinedCheckCircle)
            ->modalHeading('Finalizar atendimento?')
            ->modalDescription('O atendimento vai para o histórico do contato. Se o cliente escrever de novo, um novo protocolo é aberto.')
            ->modalSubmitActionLabel('Finalizar')
            ->action(fn () => $this->attempt(
                fn () => app(ConversationWorkflow::class)->close($this->conversation(), $this->user()),
                'Atendimento finalizado.',
            ));
    }

    public function reopenAction(): Action
    {
        return Action::make('reopen')
            ->label('Reabrir')
            ->icon(Heroicon::OutlinedArrowPath)
            ->color('gray')
            ->size(Size::Small)
            ->labeledFrom('2xl')
            ->tooltip('Reabrir atendimento')
            ->visible(fn (): bool => $this->allows('reopen'))
            ->requiresConfirmation()
            ->modalIcon(Heroicon::OutlinedArrowPath)
            ->modalHeading('Reabrir atendimento?')
            ->modalDescription('O atendimento volta para você, com o mesmo protocolo.')
            ->modalSubmitActionLabel('Reabrir')
            ->action(fn () => $this->attempt(
                fn () => app(ConversationWorkflow::class)->reopen($this->conversation(), $this->user()),
                'Atendimento reaberto.',
            ));
    }

    public function noteAction(): Action
    {
        return Action::make('note')
            ->label('Nota interna')
            ->icon(Heroicon::OutlinedPencilSquare)
            ->visible(fn (): bool => $this->allows('addNote'))
            ->modalHeading('Nota interna')
            ->modalDescription('Só a equipe vê. Nunca é enviada ao cliente.')
            ->modalSubmitActionLabel('Salvar nota')
            ->modalWidth('md')
            ->schema([
                Textarea::make('body')->label('Nota')->hiddenLabel()->required()->rows(4)->maxLength(5000)->autofocus(),
            ])
            ->action(function (array $data, Action $action): void {
                $this->attempt(
                    fn () => app(ConversationWorkflow::class)->addNote($this->conversation(), $this->user(), (string) $data['body']),
                    'Nota salva.',
                    $action,
                );
            });
    }

    public function loadOlder(): void
    {
        $this->limit = min($this->limit + 50, 2000);
    }

    public function render(): View
    {
        $user = $this->user();
        $this->current = $conversation = Conversation::query()->find($this->conversationId);

        // It was visible when opened; it may have moved out of reach since (taken, transferred).
        if (! $conversation || ! $user->can('view', $conversation)) {
            return view('livewire.inbox.conversation-gone');
        }

        $conversation->load(['contact', 'user:id,name', 'department:id,name', 'instance']);

        $conversationIds = app(ConversationVisibility::class)->readableConversationIds($user, $conversation->contact_id);
        $separatorColumns = 'conversation:id,tenant_id,contact_id,instance_id,department_id,user_id,protocol,status,created_at,closed_at';

        $messages = Message::query()
            ->whereIn('conversation_id', $conversationIds)
            ->with(['user:id,name', 'quoted', $separatorColumns])
            ->orderByDesc('sent_at')
            ->orderByDesc('id')
            ->limit($this->limit + 1)
            ->get();

        $hasOlder = $messages->count() > $this->limit;
        $messages = $messages->take($this->limit);

        // Events from the oldest loaded message on (all of them when the whole history is loaded).
        $since = $hasOlder ? $messages->last()?->timelineAt() : null;

        $events = ConversationEvent::query()
            ->whereIn('conversation_id', $conversationIds)
            ->when($since, fn ($query) => $query->where('created_at', '>=', $since))
            ->with(['user:id,name', $separatorColumns])
            ->latest('id')
            ->limit(500)
            ->get();

        $canReply = $user->can('reply', $conversation);

        return view('livewire.inbox.conversation-thread', [
            'conversation' => $conversation,
            'timeline' => $this->timeline($messages, $events),
            'hasOlder' => $hasOlder,
            'canReply' => $canReply,
            'quickReplies' => $canReply ? $this->quickReplies($conversation) : [],
            'canAssume' => $user->can('assume', $conversation),
            'replyTo' => $this->replyToId ? $this->readableMessage($this->replyToId) : null,
            'timezone' => $this->timezone(),
            'userId' => $user->id,
        ]);
    }

    /**
     * Messages and events in time order. Timestamps have one-second precision,
     * so ties are broken by meaning: openings first, endings last.
     *
     * @param  Collection<int, Message>  $messages
     * @param  Collection<int, ConversationEvent>  $events
     * @return Collection<int, Message|ConversationEvent>
     */
    private function timeline(Collection $messages, Collection $events): Collection
    {
        $rank = fn (Message|ConversationEvent $item): int => match (true) {
            $item instanceof Message => 1,
            in_array($item->type, [ConversationEventType::Started, ConversationEventType::Reopened, ConversationEventType::Assumed], true) => 0,
            $item->type === ConversationEventType::Closed => 3,
            default => 2,
        };

        $at = fn (Message|ConversationEvent $item): Carbon => $item instanceof Message ? $item->timelineAt() : $item->created_at;

        /** @var Collection<int, Message|ConversationEvent> $items */
        $items = collect([...$messages->all(), ...$events->all()]);

        return $items
            ->sort(fn ($a, $b) => [$at($a)->getTimestamp(), $rank($a), $a->id] <=> [$at($b)->getTimestamp(), $rank($b), $b->id])
            ->values();
    }

    /**
     * Quick replies with the variables already filled for this conversation and user.
     *
     * @return list<array{shortcut: string, body: string}>
     */
    private function quickReplies(Conversation $conversation): array
    {
        return QuickReply::query()
            ->orderBy('shortcut')
            ->limit(300)
            ->get()
            ->map(fn (QuickReply $reply) => [
                'shortcut' => $reply->shortcut,
                'body' => MessageTemplate::render($reply->body, $conversation, $this->user()),
            ])
            ->values()
            ->all();
    }

    /**
     * Who can receive the conversation in a department: its members.
     *
     * @return array<int, string>
     */
    private function departmentMembers(mixed $departmentId): array
    {
        if (! filled($departmentId)) {
            return [];
        }

        return User::query()
            ->whereHas('departments', fn ($query) => $query->whereKey((int) $departmentId))
            ->orderBy('name')
            ->pluck('name', 'id')
            ->all();
    }

    /**
     * Runs a workflow change and reports the outcome. Business refusals keep
     * the modal open with a warning; they are not errors.
     */
    private function attempt(Closure $change, string $success, ?Action $action = null): void
    {
        try {
            $change();
        } catch (ConversationActionException $e) {
            Notification::make()->warning()->title($e->getMessage())->send();
            $action?->halt();

            return;
        }

        $this->current = null;
        Notification::make()->success()->title($success)->send();
        $this->dispatch('inbox-thread-sent'); // the new event shows at the bottom
    }

    private function allows(string $ability): bool
    {
        $this->current ??= Conversation::query()->find($this->conversationId);

        return $this->current !== null && $this->user()->can($ability, $this->current);
    }

    private function conversation(): Conversation
    {
        $conversation = Conversation::query()->findOrFail($this->conversationId);
        Gate::forUser($this->user())->authorize('view', $conversation);

        return $conversation;
    }

    private function readableMessage(int $id): ?Message
    {
        $message = Message::query()->find($id);

        return $message && $this->user()->can('view', $message) ? $message : null;
    }
}
