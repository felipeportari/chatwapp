@php
    use App\Models\Contact;
    use App\Support\InboxTime;
@endphp

{{-- A column on wide screens; below 2xl a drawer over the chat, opened from the chat header. --}}
<div
    class="contents"
    x-data="{ open: false }"
    x-on:inbox-contact-panel.window="open = true"
    x-on:keydown.escape.window="open = false"
>
<div x-cloak x-show="open" x-transition.opacity class="fixed inset-0 z-40 bg-gray-950/50 2xl:hidden dark:bg-gray-950/75" x-on:click="open = false" aria-hidden="true"></div>

<aside
    class="min-h-0 flex-col overflow-y-auto border-s border-gray-200 bg-white max-2xl:hidden 2xl:flex dark:border-white/10 dark:bg-gray-900"
    x-bind:class="{
        'max-2xl:hidden': ! open,
        'max-2xl:fixed max-2xl:inset-y-0 max-2xl:end-0 max-2xl:z-50 max-2xl:flex max-2xl:w-full max-2xl:max-w-sm max-2xl:shadow-xl': open,
    }"
    aria-label="Dados do contato"
>
    <div class="flex items-center justify-between gap-2 border-b border-gray-200 px-4 py-3 2xl:hidden dark:border-white/10">
        <p class="text-sm font-semibold text-gray-950 dark:text-white">Dados do contato</p>
        <x-filament::icon-button icon="heroicon-m-x-mark" color="gray" label="Fechar" x-on:click="open = false" />
    </div>

    <div class="flex flex-col items-center gap-2 border-b border-gray-200 px-4 py-5 text-center dark:border-white/10">
        <x-inbox.avatar :contact="$contact" size="h-16 w-16 text-lg" />
        <p class="text-sm font-semibold text-gray-950 dark:text-white">{{ $contact->display_name }}</p>
        <p class="text-xs text-gray-500 dark:text-gray-400">
            {{ $contact->phone ? Contact::formatPhone($contact->phone) : 'Número oculto pelo WhatsApp' }}
        </p>
        @if ($contact->phonebook_name && $contact->phonebook_name !== $contact->display_name)
            <p class="text-xs text-gray-400">Na agenda do celular: {{ $contact->phonebook_name }}</p>
        @endif
        @if ($contact->push_name && $contact->push_name !== $contact->display_name)
            <p class="text-xs text-gray-400">No WhatsApp: {{ $contact->push_name }}</p>
        @endif
    </div>

    <form wire:submit="saveContact" class="space-y-3 border-b border-gray-200 p-4 dark:border-white/10">
        <h3 class="text-xs font-semibold uppercase tracking-wide text-gray-500">Contato</h3>

        <label class="block space-y-1">
            <span class="text-xs text-gray-600 dark:text-gray-300">Nome</span>
            <x-filament::input.wrapper :valid="! $errors->has('name')" :disabled="! $canEdit">
                <x-filament::input type="text" wire:model="name" maxlength="120" :placeholder="$contact->phonebook_name ?: ($contact->push_name ?: 'Nome do contato')" :disabled="! $canEdit" />
            </x-filament::input.wrapper>
        </label>

        <label class="block space-y-1">
            <span class="text-xs text-gray-600 dark:text-gray-300">Observações</span>
            <textarea
                wire:model="notes"
                rows="4"
                maxlength="5000"
                @disabled(! $canEdit)
                class="block w-full resize-y rounded-lg border-0 bg-white px-3 py-2 text-sm text-gray-950 shadow-sm ring-1 ring-gray-950/10 focus:ring-2 focus:ring-primary-600 dark:bg-white/5 dark:text-white dark:ring-white/20"
                placeholder="Informações úteis sobre o contato"
            ></textarea>
        </label>

        @if ($tags->isNotEmpty())
            <fieldset class="space-y-1.5">
                <legend class="text-xs text-gray-600 dark:text-gray-300">Etiquetas</legend>
                <div class="flex flex-wrap gap-1.5">
                    @foreach ($tags as $tag)
                        <label wire:key="tag-{{ $tag->id }}" class="cursor-pointer">
                            <input type="checkbox" value="{{ $tag->id }}" wire:model="tagIds" class="peer sr-only" @disabled(! $canEdit) />
                            <span class="inline-flex rounded-md opacity-50 ring-1 ring-transparent transition peer-checked:opacity-100 peer-focus-visible:ring-primary-500">
                                <x-filament::badge size="sm" :color="$tag->color">{{ $tag->name }}</x-filament::badge>
                            </span>
                        </label>
                    @endforeach
                </div>
            </fieldset>
        @endif

        @if ($canEdit)
            <x-filament::button type="submit" size="sm" color="gray" wire:loading.attr="disabled" wire:target="saveContact">Salvar contato</x-filament::button>
        @endif
    </form>

    <dl class="space-y-2 border-b border-gray-200 p-4 text-sm dark:border-white/10">
        <h3 class="text-xs font-semibold uppercase tracking-wide text-gray-500">Atendimento</h3>
        <div class="flex justify-between gap-2"><dt class="text-gray-500">Protocolo</dt><dd class="font-medium">{{ $conversation->protocol }}</dd></div>
        <div class="flex justify-between gap-2"><dt class="text-gray-500">Situação</dt><dd>{{ $conversation->status->getLabel() }}</dd></div>
        <div class="flex justify-between gap-2"><dt class="text-gray-500">Setor</dt><dd>{{ $conversation->department?->name ?? '—' }}</dd></div>
        <div class="flex justify-between gap-2"><dt class="text-gray-500">Atendente</dt><dd>{{ $conversation->user?->name ?? '—' }}</dd></div>
        <div class="flex justify-between gap-2"><dt class="text-gray-500">Conexão</dt><dd class="truncate">{{ $conversation->instance->label }}</dd></div>
        <div class="flex justify-between gap-2"><dt class="text-gray-500">Aberto em</dt><dd>{{ InboxTime::full($conversation->created_at, $timezone) }}</dd></div>
        <div class="flex justify-between gap-2"><dt class="text-gray-500">1ª resposta</dt><dd>{{ InboxTime::full($conversation->first_response_at, $timezone) }}</dd></div>
        @if ($conversation->closed_at)
            <div class="flex justify-between gap-2"><dt class="text-gray-500">Finalizado em</dt><dd>{{ InboxTime::full($conversation->closed_at, $timezone) }}</dd></div>
        @endif
    </dl>

    @if ($history->isNotEmpty())
        <div class="space-y-2 p-4 text-sm">
            <h3 class="text-xs font-semibold uppercase tracking-wide text-gray-500">Atendimentos anteriores</h3>
            <ul class="space-y-1.5">
                @foreach ($history as $previous)
                    <li class="flex items-center justify-between gap-2 text-xs" wire:key="history-{{ $previous->id }}">
                        <span class="font-medium">{{ $previous->protocol }}</span>
                        <span class="text-gray-500">{{ InboxTime::short($previous->closed_at ?? $previous->created_at, $timezone) }} · {{ $previous->user?->name ?? $previous->status->getLabel() }}</span>
                    </li>
                @endforeach
            </ul>
        </div>
    @endif
</aside>
</div>
