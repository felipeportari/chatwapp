<x-filament-panels::page>
    <div
        @class([
            'grid min-h-0 flex-1 grid-cols-1 overflow-hidden bg-white shadow-sm ring-1 ring-gray-950/5 max-md:-mx-4 md:rounded-xl dark:bg-gray-900 dark:ring-white/10',
            'lg:grid-cols-[20rem_minmax(0,1fr)] xl:grid-cols-[22rem_minmax(0,1fr)] 2xl:grid-cols-[22rem_minmax(0,1fr)_20rem]' => $conversationId,
            'lg:grid-cols-[20rem_minmax(0,1fr)] xl:grid-cols-[22rem_minmax(0,1fr)]' => ! $conversationId,
        ])
    >
        <livewire:inbox.conversation-list :selected-id="$conversationId" wire:key="inbox-list" />

        @if ($conversationId)
            <livewire:inbox.conversation-thread :conversation-id="$conversationId" :wire:key="'inbox-thread-'.$conversationId" />
            <livewire:inbox.contact-panel :conversation-id="$conversationId" :wire:key="'inbox-panel-'.$conversationId" />
        @else
            <div class="hidden flex-col items-center justify-center gap-3 bg-gray-50 p-8 text-center lg:flex dark:bg-gray-950/40">
                <x-filament::icon icon="heroicon-o-chat-bubble-left-right" class="h-12 w-12 text-gray-300 dark:text-gray-600" />
                <p class="text-base font-medium text-gray-700 dark:text-gray-200">Selecione uma conversa</p>
                <p class="max-w-sm text-sm text-gray-500 dark:text-gray-400">
                    As conversas aguardando atendimento ficam na aba <strong>Aguardando</strong>. Para falar com um número novo, use <strong>Nova conversa</strong>.
                </p>
            </div>
        @endif
    </div>
</x-filament-panels::page>
