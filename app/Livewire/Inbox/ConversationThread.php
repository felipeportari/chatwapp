<?php

namespace App\Livewire\Inbox;

use App\Enums\ConversationStatus;
use App\Livewire\Inbox\Concerns\InteractsWithInbox;
use App\Models\Conversation;
use App\Models\Message;
use App\Services\Conversations\ConversationActionException;
use App\Services\Conversations\ConversationVisibility;
use App\Services\Conversations\ConversationWorkflow;
use App\Services\Outbound\OutboundMessageException;
use App\Services\Outbound\OutboundMessenger;
use Filament\Notifications\Notification;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\WithFileUploads;

/**
 * Middle column: the messages of the contact (current conversation plus the
 * history the user may read) and the composer.
 */
class ConversationThread extends Component
{
    use InteractsWithInbox;
    use WithFileUploads;

    #[Locked]
    public int $conversationId;

    public string $body = '';

    /** @var TemporaryUploadedFile|null */
    public $upload = null;

    public ?int $replyToId = null;

    public int $limit = 50;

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

        try {
            $workflow->assume($this->conversation(), $this->user());
        } catch (ConversationActionException $e) {
            Notification::make()->warning()->title($e->getMessage())->send();

            return;
        }

        Notification::make()->success()->title('Atendimento assumido.')->send();
        $this->dispatch('inbox-composer-focus');
    }

    public function loadOlder(): void
    {
        $this->limit = min($this->limit + 50, 2000);
    }

    public function render(): View
    {
        $user = $this->user();
        $conversation = Conversation::query()->find($this->conversationId);

        // It was visible when opened; it may have moved out of reach since (taken, transferred).
        if (! $conversation || ! $user->can('view', $conversation)) {
            return view('livewire.inbox.conversation-gone');
        }

        $conversation->load(['contact', 'user:id,name', 'department:id,name', 'instance']);

        $conversationIds = app(ConversationVisibility::class)->readableConversationIds($user, $conversation->contact_id);

        $messages = Message::query()
            ->whereIn('conversation_id', $conversationIds)
            ->with(['user:id,name', 'quoted', 'conversation:id,tenant_id,contact_id,instance_id,department_id,user_id,protocol,status,created_at,closed_at'])
            ->orderByDesc('sent_at')
            ->orderByDesc('id')
            ->limit($this->limit + 1)
            ->get();

        return view('livewire.inbox.conversation-thread', [
            'conversation' => $conversation,
            'messages' => $messages->take($this->limit)->reverse()->values(),
            'hasOlder' => $messages->count() > $this->limit,
            'canReply' => $user->can('reply', $conversation),
            'canAssume' => $user->can('assume', $conversation),
            'replyTo' => $this->replyToId ? $this->readableMessage($this->replyToId) : null,
            'timezone' => $this->timezone(),
            'userId' => $user->id,
        ]);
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
