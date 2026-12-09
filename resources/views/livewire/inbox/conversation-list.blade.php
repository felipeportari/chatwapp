@php
    use App\Support\InboxTime;

    $labels = ['mine' => 'Minhas', 'queue' => 'Aguardando', 'active' => 'Em andamento', 'closed' => 'Finalizadas'];
    $empty = [
        'mine' => 'Você não tem atendimentos em andamento.',
        'queue' => 'Nenhuma conversa aguardando.',
        'active' => 'Nenhum atendimento em andamento.',
        'closed' => 'Nenhum atendimento finalizado.',
    ];
@endphp

<div
    @class([
        'min-h-0 flex-col border-gray-200 lg:flex lg:border-e dark:border-white/10',
        'hidden' => $selectedId,
        'flex' => ! $selectedId,
    ])
    wire:poll.60s="checkQueue"
    x-data="inboxAlerts"
    x-on:inbox-new-conversation.window="notify($event.detail)"
>
    <div @class(['grid gap-1 border-b border-gray-200 p-2 dark:border-white/10', 'grid-cols-2' => count($tabs) === 4, 'grid-cols-3' => count($tabs) !== 4]) role="tablist" aria-label="Conversas">
        @foreach ($tabs as $key)
            <button
                type="button"
                role="tab"
                aria-selected="{{ $tab === $key ? 'true' : 'false' }}"
                wire:click="setTab('{{ $key }}')"
                @class([
                    'flex min-w-0 flex-1 items-center justify-center gap-1 rounded-lg px-1.5 py-1.5 text-xs font-medium transition',
                    'bg-primary-50 text-primary-700 dark:bg-primary-500/10 dark:text-primary-300' => $tab === $key,
                    'text-gray-600 hover:bg-gray-50 dark:text-gray-300 dark:hover:bg-white/5' => $tab !== $key,
                ])
            >
                <span class="truncate">{{ $labels[$key] }}</span>
                @if (($counts[$key] ?? 0) > 0)
                    <span @class([
                        'shrink-0 rounded-full px-1.5 text-[10px] font-semibold text-white',
                        'bg-warning-500' => $key === 'queue',
                        'bg-primary-600' => $key !== 'queue',
                    ])>{{ $counts[$key] > 99 ? '99+' : $counts[$key] }}</span>
                @endif
            </button>
        @endforeach
    </div>

    @php
        $activeFilters = collect([$departmentId, $instanceId, $tagId])->filter()->count();
        $showInstances = $instances->count() > 1 || $instanceId;
    @endphp

    {{-- The filters fold behind a button (the list is narrow at every size); they start open when one is in use. --}}
    <div class="space-y-2 border-b border-gray-200 p-3 dark:border-white/10" x-data="{ filters: @js($activeFilters > 0) }">
        <div class="flex items-center gap-2">
            <x-filament::input.wrapper prefix-icon="heroicon-m-magnifying-glass" class="min-w-0 flex-1">
                <x-filament::input
                    type="search"
                    wire:model.live.debounce.400ms="search"
                    placeholder="Nome, telefone ou protocolo"
                    autocomplete="off"
                />
            </x-filament::input.wrapper>

            <x-filament::icon-button
                icon="heroicon-m-funnel"
                color="gray"
                label="Filtros"
                tooltip="Filtros"
                :badge="$activeFilters ?: null"
                x-on:click="filters = ! filters"
                x-bind:aria-expanded="filters"
            />
        </div>

        <div class="grid gap-2" x-cloak x-show="filters">
            <x-filament::input.wrapper>
                <x-filament::input.select wire:model.live="departmentId" aria-label="Setor">
                    <option value="">Todos os setores</option>
                    @foreach ($departments as $department)
                        <option value="{{ $department->id }}">{{ $department->name }}</option>
                    @endforeach
                </x-filament::input.select>
            </x-filament::input.wrapper>

            @if ($tags->isNotEmpty())
                <x-filament::input.wrapper>
                    <x-filament::input.select wire:model.live="tagId" aria-label="Etiqueta">
                        <option value="">Todas as etiquetas</option>
                        @foreach ($tags as $id => $name)
                            <option value="{{ $id }}">{{ $name }}</option>
                        @endforeach
                    </x-filament::input.select>
                </x-filament::input.wrapper>
            @endif

            {{-- With a single connection this filter has nothing to choose. --}}
            @if ($showInstances)
                <x-filament::input.wrapper>
                    <x-filament::input.select wire:model.live="instanceId" aria-label="Conexão">
                        <option value="">Todas as conexões</option>
                        @foreach ($instances as $id => $label)
                            <option value="{{ $id }}">{{ $label }}</option>
                        @endforeach
                    </x-filament::input.select>
                </x-filament::input.wrapper>
            @endif
        </div>

        <button
            type="button"
            x-cloak
            x-show="permission === 'default'"
            x-on:click="ask()"
            class="flex w-full items-center justify-center gap-1.5 rounded-lg bg-primary-50 px-3 py-1.5 text-xs font-medium text-primary-700 hover:bg-primary-100 dark:bg-primary-500/10 dark:text-primary-300"
        >
            <x-filament::icon icon="heroicon-m-bell-alert" class="h-4 w-4" />
            Ativar avisos de novas conversas
        </button>
    </div>

    <ul class="min-h-0 flex-1 divide-y divide-gray-100 overflow-y-auto dark:divide-white/5">
        @forelse ($conversations as $conversation)
            <li wire:key="conversation-{{ $conversation->id }}">
                <button
                    type="button"
                    wire:click="select({{ $conversation->id }})"
                    @class([
                        'flex w-full gap-3 px-3 py-3 text-start transition hover:bg-gray-50 dark:hover:bg-white/5',
                        'bg-primary-50 dark:bg-primary-500/10' => $selectedId === $conversation->id,
                    ])
                >
                    <x-inbox.avatar :contact="$conversation->contact" />

                    <span class="min-w-0 flex-1">
                        <span class="flex items-center justify-between gap-2">
                            <span class="truncate text-sm font-semibold text-gray-950 dark:text-white">
                                {{ $conversation->contact->display_name }}
                            </span>
                            <span @class([
                                'shrink-0 text-xs',
                                'font-semibold text-primary-600 dark:text-primary-400' => $conversation->unread_count > 0,
                                'text-gray-500 dark:text-gray-400' => $conversation->unread_count === 0,
                            ])>
                                {{ InboxTime::short($tab === 'queue' ? $conversation->created_at : ($conversation->last_message_at ?? $conversation->created_at), $timezone) }}
                            </span>
                        </span>

                        <span class="mt-0.5 flex items-center justify-between gap-2">
                            <span class="truncate text-sm text-gray-500 dark:text-gray-400">
                                {{ $conversation->last_message_preview ?: 'Sem mensagens' }}
                            </span>
                            @if ($conversation->unread_count > 0)
                                <span class="inline-flex min-w-5 shrink-0 items-center justify-center rounded-full bg-primary-600 px-1.5 text-xs font-semibold text-white">
                                    {{ $conversation->unread_count > 99 ? '99+' : $conversation->unread_count }}
                                </span>
                            @endif
                        </span>

                        <span class="mt-1 flex flex-wrap items-center gap-x-2 gap-y-0.5 text-xs text-gray-400 dark:text-gray-500">
                            @if ($conversation->department)
                                <span>{{ $conversation->department->name }}</span>
                            @endif
                            @if ($tab !== 'mine' && $conversation->user)
                                <span>· {{ $conversation->user->name }}</span>
                            @endif
                            @if ($instances->count() > 1 && $conversation->instance)
                                <span>· {{ $conversation->instance->label }}</span>
                            @endif
                            @foreach ($conversation->contact->tags as $tag)
                                <x-filament::badge size="xs" :color="$tag->color">{{ $tag->name }}</x-filament::badge>
                            @endforeach
                        </span>
                    </span>
                </button>
            </li>
        @empty
            <li class="px-4 py-10 text-center text-sm text-gray-500 dark:text-gray-400">
                {{ trim($search) !== '' || $departmentId || $instanceId || $tagId ? 'Nada encontrado com esses filtros.' : $empty[$tab] }}
            </li>
        @endforelse

        @if ($hasMore)
            <li class="p-3 text-center">
                <x-filament::link tag="button" wire:click="loadMore" size="sm">Carregar mais</x-filament::link>
            </li>
        @endif
    </ul>
</div>
