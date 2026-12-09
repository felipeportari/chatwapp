@php
    use App\Enums\ConversationStatus;
    use App\Models\Contact;
    use App\Models\ConversationEvent;
    use App\Support\InboxTime;

    $contact = $conversation->contact;
    $statusColors = ['pending' => 'warning', 'open' => 'success', 'closed' => 'gray'];
    $previousDay = null;
    $previousConversation = null;
@endphp

<section
    class="flex min-h-0 flex-col"
    x-data="inboxThread"
    x-on:inbox-thread-updated.window="$nextTick(() => toBottom())"
    x-on:inbox-thread-sent.window="$nextTick(() => toBottom(true))"
    wire:poll.60s="refreshThread"
>
    <header class="flex items-center gap-2 border-b border-gray-200 px-3 py-3 sm:gap-3 sm:px-4 dark:border-white/10">
        <button type="button" class="-ms-1 rounded-lg p-1 text-gray-500 hover:bg-gray-100 lg:hidden dark:hover:bg-white/5" wire:click="$parent.closeConversation()" aria-label="Voltar">
            <x-filament::icon icon="heroicon-m-arrow-left" class="h-5 w-5" />
        </button>

        <x-inbox.avatar :contact="$contact" />

        <div class="min-w-0 flex-1">
            <p class="truncate text-sm font-semibold text-gray-950 dark:text-white">{{ $contact->display_name }}</p>
            <div class="flex min-w-0 items-center gap-1.5 text-xs text-gray-500 dark:text-gray-400">
                <x-filament::badge size="xs" :color="$statusColors[$conversation->status->value]" class="shrink-0">
                    {{ $conversation->status->getLabel() }}
                </x-filament::badge>
                <span class="truncate" title="Protocolo {{ $conversation->protocol }}">
                    {{ $contact->phone ? Contact::formatPhone($contact->phone) : 'Número oculto pelo WhatsApp' }}
                    · Protocolo {{ $conversation->protocol }}
                </span>
            </div>
        </div>

        <div class="flex shrink-0 items-center gap-1 sm:gap-2">
            @if ($canAssume)
                {{-- Below xl the header is too narrow: this button lives in the footer instead. --}}
                <x-filament::button size="sm" icon="heroicon-m-hand-raised" class="max-xl:hidden" wire:click="assume" wire:loading.attr="disabled">
                    Assumir
                </x-filament::button>
            @endif

            {{-- The contact panel is a column only on wide screens; below that it opens over the chat. --}}
            <x-filament::icon-button
                icon="heroicon-o-user-circle"
                color="gray"
                label="Dados do contato"
                tooltip="Dados do contato"
                class="2xl:hidden"
                x-on:click="$dispatch('inbox-contact-panel')"
            />

            {{-- Rendering an action does not check its visibility; the policy decides here. --}}
            @foreach ([$this->closeAction, $this->reopenAction] as $action)
                @if ($action->isVisible())
                    {{ $action }}
                @endif
            @endforeach

            @php
                $more = array_values(array_filter([$this->transferAction, $this->noteAction], fn ($action) => $action->isVisible()));
            @endphp

            @if ($more)
                <x-filament-actions::group
                    :actions="$more"
                    icon="heroicon-m-ellipsis-vertical"
                    label="Mais ações"
                    tooltip="Mais ações"
                    color="gray"
                    dropdown-placement="bottom-end"
                />
            @endif
        </div>
    </header>

    <div
        x-ref="scroller"
        x-on:scroll.throttle.100ms="onScroll"
        class="min-h-0 flex-1 space-y-1 overflow-y-auto bg-gray-50 px-3 py-4 sm:px-6 dark:bg-gray-950/40"
    >
        @if ($hasOlder)
            <div class="pb-2 text-center" x-intersect="older()">
                <x-filament::link tag="button" size="sm" x-on:click="older()">Carregar mensagens anteriores</x-filament::link>
            </div>
        @endif

        @forelse ($timeline as $item)
            @php
                $isEvent = $item instanceof ConversationEvent;
                $itemKey = ($isEvent ? 'e' : 'm').'-'.$item->id;
                $day = InboxTime::day($isEvent ? $item->created_at : $item->timelineAt(), $timezone);
            @endphp

            @if ($previousConversation !== $item->conversation_id)
                <div class="flex items-center gap-3 py-3 text-xs text-gray-400 dark:text-gray-500" wire:key="sep-c-{{ $item->conversation_id }}-{{ $itemKey }}">
                    <span class="h-px flex-1 bg-gray-200 dark:bg-white/10"></span>
                    <span>
                        Atendimento {{ $item->conversation->protocol }}
                        @if ($item->conversation_id !== $conversation->id)
                            · {{ $item->conversation->status === ConversationStatus::Closed ? 'finalizado em '.InboxTime::full($item->conversation->closed_at, $timezone) : 'anterior' }}
                        @endif
                    </span>
                    <span class="h-px flex-1 bg-gray-200 dark:bg-white/10"></span>
                </div>
                @php($previousConversation = $item->conversation_id)
                @php($previousDay = null)
            @endif

            @if ($previousDay !== $day)
                <div class="flex justify-center py-2" wire:key="sep-d-{{ $itemKey }}">
                    <span class="rounded-full bg-white px-3 py-0.5 text-xs text-gray-500 shadow-sm ring-1 ring-gray-950/5 dark:bg-gray-800 dark:text-gray-400 dark:ring-white/10">{{ $day }}</span>
                </div>
                @php($previousDay = $day)
            @endif

            @if ($isEvent)
                @include('livewire.inbox.partials.event', ['event' => $item])
            @else
                @include('livewire.inbox.partials.message', ['message' => $item])
            @endif
        @empty
            <p class="py-10 text-center text-sm text-gray-500 dark:text-gray-400">Nenhuma mensagem ainda.</p>
        @endforelse
    </div>

    @if ($canReply)
        <footer
            class="border-t border-gray-200 bg-white p-3 dark:border-white/10 dark:bg-gray-900"
            x-data="inboxComposer(@js($quickReplies))"
            x-on:inbox-composer-focus.window="$nextTick(() => $refs.input?.focus())"
        >
            @if ($replyTo)
                <div class="mb-2 flex items-start gap-2 rounded-lg border-s-4 border-primary-500 bg-gray-50 px-3 py-2 text-xs dark:bg-white/5">
                    <div class="min-w-0 flex-1">
                        <p class="font-semibold text-primary-700 dark:text-primary-300">{{ $replyTo->isInbound() ? $contact->display_name : 'Você' }}</p>
                        <p class="truncate text-gray-600 dark:text-gray-300">{{ $replyTo->preview() }}</p>
                    </div>
                    <button type="button" wire:click="cancelReply" class="text-gray-400 hover:text-gray-600" aria-label="Cancelar resposta">
                        <x-filament::icon icon="heroicon-m-x-mark" class="h-4 w-4" />
                    </button>
                </div>
            @endif

            @if ($upload)
                <div class="mb-2 flex items-center gap-2 rounded-lg bg-gray-50 px-3 py-2 text-xs dark:bg-white/5">
                    <x-filament::icon icon="heroicon-m-paper-clip" class="h-4 w-4 text-gray-400" />
                    <span class="min-w-0 flex-1 truncate text-gray-700 dark:text-gray-200">{{ $upload->getClientOriginalName() }}</span>
                    <span class="text-gray-400">{{ InboxTime::size($upload->getSize()) }}</span>
                    <button type="button" wire:click="removeUpload" class="text-gray-400 hover:text-gray-600" aria-label="Remover arquivo">
                        <x-filament::icon icon="heroicon-m-x-mark" class="h-4 w-4" />
                    </button>
                </div>
            @endif

            <div wire:loading wire:target="upload" class="mb-2 text-xs text-gray-500">Carregando arquivo…</div>
            @error('upload') <p class="mb-2 text-xs text-danger-600">{{ $message }}</p> @enderror
            @error('body') <p class="mb-2 text-xs text-danger-600">{{ $message }}</p> @enderror

            <form wire:submit="send" class="relative flex items-end gap-2">
                <div
                    x-cloak
                    x-show="query !== null && replies.length"
                    x-transition.opacity
                    class="absolute inset-x-0 bottom-full z-20 mb-2 max-h-64 overflow-y-auto rounded-xl bg-white p-1 shadow-lg ring-1 ring-gray-950/10 dark:bg-gray-800 dark:ring-white/10"
                    role="listbox"
                    aria-label="Respostas rápidas"
                >
                    <template x-for="(reply, index) in matches" :key="reply.shortcut">
                        <button
                            type="button"
                            role="option"
                            x-on:mousedown.prevent="pick(reply)"
                            x-on:mouseenter="active = index"
                            :aria-selected="index === active"
                            :class="index === active ? 'bg-gray-100 dark:bg-white/10' : ''"
                            class="block w-full rounded-lg px-3 py-2 text-start"
                        >
                            <span class="block text-sm font-medium text-gray-950 dark:text-white" x-text="'/' + reply.shortcut"></span>
                            <span class="block truncate text-xs text-gray-500 dark:text-gray-400" x-text="reply.body"></span>
                        </button>
                    </template>
                    <p x-show="! matches.length" class="px-3 py-2 text-xs text-gray-500 dark:text-gray-400">Nenhuma resposta rápida com esse atalho.</p>
                </div>

                <div class="relative" x-data="{ open: false }" x-on:click.outside="open = false">
                    <button type="button" x-on:click="open = ! open" class="rounded-lg p-2 text-gray-500 hover:bg-gray-100 dark:hover:bg-white/5" aria-label="Emoji">
                        <x-filament::icon icon="heroicon-o-face-smile" class="h-5 w-5" />
                    </button>
                    <div x-cloak x-show="open" x-transition class="absolute bottom-12 start-0 z-20 grid w-72 grid-cols-8 gap-1 rounded-xl bg-white p-2 shadow-lg ring-1 ring-gray-950/10 dark:bg-gray-800 dark:ring-white/10">
                        <template x-for="emoji in emojis" :key="emoji">
                            <button type="button" class="rounded p-1 text-lg hover:bg-gray-100 dark:hover:bg-white/10" x-text="emoji" x-on:click="insert(emoji)"></button>
                        </template>
                    </div>
                </div>

                <label class="cursor-pointer rounded-lg p-2 text-gray-500 hover:bg-gray-100 dark:hover:bg-white/5" aria-label="Anexar arquivo" title="Anexar arquivo (até 16 MB)">
                    <x-filament::icon icon="heroicon-o-paper-clip" class="h-5 w-5" />
                    <input type="file" class="hidden" wire:model="upload" />
                </label>

                <textarea
                    x-ref="input"
                    wire:model="body"
                    rows="1"
                    maxlength="4096"
                    x-on:input="typed()"
                    x-on:keydown="keydown($event)"
                    x-on:blur="query = null"
                    placeholder="{{ $upload ? 'Legenda (opcional)' : ($quickReplies ? 'Digite uma mensagem ou / para respostas rápidas' : 'Digite uma mensagem') }}"
                    class="block max-h-40 min-h-10 flex-1 resize-none rounded-lg border-0 bg-gray-100 px-3 py-2 text-sm text-gray-950 placeholder:text-gray-400 focus:ring-2 focus:ring-primary-500 dark:bg-white/5 dark:text-white"
                ></textarea>

                <x-filament::icon-button
                    type="submit"
                    icon="heroicon-m-paper-airplane"
                    label="Enviar"
                    size="lg"
                    wire:loading.attr="disabled"
                    wire:target="send,upload"
                />
            </form>
        </footer>
    @else
        <footer class="border-t border-gray-200 bg-white px-4 py-3 text-center text-sm text-gray-500 dark:border-white/10 dark:bg-gray-900 dark:text-gray-400">
            @if (! auth()->user()->tenant->isActive())
                A empresa está suspensa. O envio de mensagens está bloqueado.
            @elseif ($conversation->status === ConversationStatus::Closed)
                Atendimento finalizado em {{ InboxTime::full($conversation->closed_at, $timezone) }}.
            @elseif ($conversation->status === ConversationStatus::Pending)
                @if ($canAssume)
                    <div class="flex flex-wrap items-center justify-center gap-x-3 gap-y-2">
                        <span>Assuma o atendimento para responder.</span>
                        <x-filament::button size="sm" icon="heroicon-m-hand-raised" class="xl:hidden" wire:click="assume" wire:loading.attr="disabled">
                            Assumir
                        </x-filament::button>
                    </div>
                @else
                    Esta conversa está aguardando atendimento.
                @endif
            @else
                Em atendimento por {{ $conversation->user?->name ?? 'outro atendente' }}.
            @endif
        </footer>
    @endif

    <x-filament-actions::modals />
</section>
