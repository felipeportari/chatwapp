<section class="flex min-h-0 flex-col items-center justify-center gap-3 bg-gray-50 p-8 text-center dark:bg-gray-950/40">
    <x-filament::icon icon="heroicon-o-eye-slash" class="h-10 w-10 text-gray-300 dark:text-gray-600" />
    <p class="text-sm font-medium text-gray-700 dark:text-gray-200">Esta conversa não está mais disponível para você.</p>
    <p class="max-w-sm text-xs text-gray-500 dark:text-gray-400">Ela pode ter sido assumida por outro atendente ou transferida.</p>
    <x-filament::link tag="button" size="sm" wire:click="$parent.closeConversation()">Voltar à lista</x-filament::link>
</section>
