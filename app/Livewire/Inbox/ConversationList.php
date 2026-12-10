<?php

namespace App\Livewire\Inbox;

use App\Enums\ConversationStatus;
use App\Livewire\Inbox\Concerns\InteractsWithInbox;
use App\Models\Conversation;
use App\Models\Department;
use App\Models\Instance;
use App\Models\Tag;
use App\Services\Conversations\ConversationVisibility;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Reactive;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * Left column: tabs, search and filters over the conversations the user may see.
 */
class ConversationList extends Component
{
    use InteractsWithInbox;

    public const TABS = ['mine', 'queue', 'active', 'closed'];

    #[Reactive]
    public ?int $selectedId = null;

    #[Url(as: 'aba')]
    public string $tab = 'mine';

    #[Url(as: 'busca')]
    public string $search = '';

    public ?int $departmentId = null;

    public ?int $instanceId = null;

    public ?int $tagId = null;

    public int $limit = 40;

    /** Waiting conversations already announced (sound/notification). @var list<int> */
    #[Locked]
    public array $knownQueue = [];

    public function mount(): void
    {
        if (! in_array($this->tab, $this->tabs(), true)) {
            $this->tab = 'mine';
        }

        $this->knownQueue = $this->queueIds();
    }

    /**
     * @return array<string, string>
     */
    public function getListeners(): array
    {
        return [
            "echo-private:tenant.{$this->user()->tenant_id},.conversation.updated" => 'checkQueue',
        ];
    }

    public function setTab(string $tab): void
    {
        $this->tab = in_array($tab, $this->tabs(), true) ? $tab : 'mine';
        $this->limit = 40;
    }

    public function select(int $id): void
    {
        $this->dispatch('open-conversation', id: $id);
    }

    public function loadMore(): void
    {
        $this->limit = min($this->limit + 40, 400);
    }

    /**
     * Runs on realtime events and on the fallback poll: announces conversations
     * that entered the user's queue since the last check.
     */
    public function checkQueue(): void
    {
        $current = $this->queueIds();
        $new = array_values(array_diff($current, $this->knownQueue));
        $this->knownQueue = $current;

        if ($new === []) {
            return;
        }

        $first = Conversation::query()->with('contact')->find($new[0]);

        $this->dispatch('inbox-new-conversation',
            title: count($new) > 1 ? count($new).' novas conversas na fila' : 'Nova conversa na fila',
            body: $first ? $first->contact->display_name.': '.str($first->last_message_preview)->limit(80) : '',
        );
    }

    /**
     * @return list<string>
     */
    public function tabs(): array
    {
        $user = $this->user();

        return $user->isAdmin() || $user->isSupervisor() ? self::TABS : ['mine', 'queue', 'closed'];
    }

    public function render(): View
    {
        $conversations = $this->query()
            ->with(['contact.tags', 'user:id,name', 'department:id,name', 'instance:id,label'])
            ->limit($this->limit + 1)
            ->get();

        return view('livewire.inbox.conversation-list', [
            'conversations' => $conversations->take($this->limit),
            'hasMore' => $conversations->count() > $this->limit,
            'counts' => $this->counts(),
            'tabs' => $this->tabs(),
            'departments' => $this->departments(),
            'instances' => Instance::query()->orderBy('label')->pluck('label', 'id'),
            'tags' => Tag::query()->orderBy('name')->pluck('name', 'id'),
            'timezone' => $this->timezone(),
        ]);
    }

    /**
     * @return Builder<Conversation>
     */
    private function query(): Builder
    {
        $user = $this->user();
        $query = app(ConversationVisibility::class)->scope(Conversation::query(), $user);

        match ($this->tab) {
            'queue' => $query->where('status', ConversationStatus::Pending)->orderBy('created_at')->orderBy('id'),
            'active' => $query->where('status', ConversationStatus::Open)->orderByDesc('last_message_at')->orderByDesc('id'),
            'closed' => $query->where('status', ConversationStatus::Closed)->orderByDesc('closed_at')->orderByDesc('id'),
            default => $query->where('status', ConversationStatus::Open)->where('user_id', $user->id)->orderByDesc('last_message_at')->orderByDesc('id'),
        };

        $search = trim($this->search);

        if ($search !== '') {
            $digits = preg_replace('/\D+/', '', $search);
            $like = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], mb_strtolower($search)).'%';

            $query->where(function (Builder $q) use ($like, $digits) {
                $q->whereHas('contact', function (Builder $c) use ($like, $digits) {
                    $c->whereLike('name', $like)->orWhereLike('phonebook_name', $like)->orWhereLike('push_name', $like);

                    if ($digits !== '' && strlen($digits) >= 4) {
                        $c->orWhere('phone', 'like', "%{$digits}%");
                    }
                });

                if ($digits !== '' && strlen($digits) >= 4) {
                    $q->orWhere('protocol', 'like', "%{$digits}%");
                }
            });
        }

        if ($this->departmentId) {
            $query->where('department_id', $this->departmentId);
        }

        if ($this->instanceId) {
            $query->where('instance_id', $this->instanceId);
        }

        if ($this->tagId) {
            // The tags relation carries the tenant scope: another company's tag id matches nothing.
            $query->whereHas('contact.tags', fn (Builder $tags) => $tags->whereKey($this->tagId));
        }

        return $query;
    }

    /**
     * @return array<string, int>
     */
    private function counts(): array
    {
        $user = $this->user();
        $visible = fn () => app(ConversationVisibility::class)->scope(Conversation::query(), $user);

        return [
            'mine' => $visible()->where('status', ConversationStatus::Open)->where('user_id', $user->id)->count(),
            'queue' => $visible()->where('status', ConversationStatus::Pending)->count(),
        ];
    }

    /**
     * @return list<int>
     */
    private function queueIds(): array
    {
        return app(ConversationVisibility::class)
            ->scope(Conversation::query(), $this->user())
            ->where('status', ConversationStatus::Pending)
            ->latest('id')
            ->limit(200)
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    /**
     * @return Collection<int, Department>
     */
    private function departments(): Collection
    {
        $user = $this->user();

        return Department::query()
            ->when(! $user->isAdmin(), fn (Builder $q) => $q->whereIn('id', $user->departmentIds()))
            ->orderBy('name')
            ->get(['id', 'name']);
    }
}
