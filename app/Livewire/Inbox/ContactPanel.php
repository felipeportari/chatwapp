<?php

namespace App\Livewire\Inbox;

use App\Livewire\Inbox\Concerns\InteractsWithInbox;
use App\Models\Conversation;
use App\Models\Tag;
use App\Services\Conversations\ConversationVisibility;
use Filament\Notifications\Notification;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * Right column: contact data and notes, plus the conversation details.
 */
class ContactPanel extends Component
{
    use InteractsWithInbox;

    #[Locked]
    public int $conversationId;

    public string $name = '';

    public string $notes = '';

    /** @var list<int> */
    public array $tagIds = [];

    public function mount(): void
    {
        $contact = $this->conversation()->contact;
        $this->name = (string) $contact->name;
        $this->notes = (string) $contact->notes;
        $this->tagIds = $contact->tags()->pluck('tags.id')->map(fn ($id) => (int) $id)->all();
    }

    /**
     * @return array<string, string>
     */
    public function getListeners(): array
    {
        return ["echo-private:tenant.{$this->user()->tenant_id},.conversation.updated" => 'onConversationUpdated'];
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

    public function saveContact(): void
    {
        $contact = $this->conversation()->contact;
        Gate::forUser($this->user())->authorize('update', $contact);

        $data = $this->validate([
            'name' => ['nullable', 'string', 'max:120'],
            'notes' => ['nullable', 'string', 'max:5000'],
            'tagIds' => ['array', 'max:50'],
            'tagIds.*' => ['integer'],
        ], [], ['name' => 'nome', 'notes' => 'observações', 'tagIds' => 'etiquetas']);

        $contact->forceFill([
            'name' => trim((string) $data['name']) ?: null,
            'notes' => trim((string) $data['notes']) ?: null,
        ])->save();

        // Only this company's tags exist through the scope; foreign ids are dropped.
        $tagIds = Tag::query()->whereKey($data['tagIds'] ?? [])->pluck('id')->all();
        $contact->tags()->sync($tagIds);
        $this->tagIds = array_map('intval', $tagIds);

        Notification::make()->success()->title('Contato salvo.')->send();
    }

    public function render(): View
    {
        $user = $this->user();
        $conversation = Conversation::query()->find($this->conversationId);

        if (! $conversation || ! $user->can('view', $conversation)) {
            return view('livewire.inbox.contact-panel-gone');
        }

        $conversation->load(['contact', 'user:id,name', 'department:id,name', 'instance']);

        $history = Conversation::query()
            ->whereIn('id', app(ConversationVisibility::class)->readableConversationIds($user, $conversation->contact_id))
            ->whereKeyNot($conversation->id)
            ->with('user:id,name')
            ->latest('id')
            ->limit(10)
            ->get();

        return view('livewire.inbox.contact-panel', [
            'conversation' => $conversation,
            'contact' => $conversation->contact,
            'history' => $history,
            'canEdit' => $user->can('update', $conversation->contact),
            'tags' => Tag::query()->orderBy('name')->get(['id', 'name', 'color']),
            'timezone' => $this->timezone(),
        ]);
    }

    private function conversation(): Conversation
    {
        $conversation = Conversation::query()->findOrFail($this->conversationId);
        Gate::forUser($this->user())->authorize('view', $conversation);

        return $conversation;
    }
}
