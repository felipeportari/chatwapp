<div @if ($status !== 'connected') wire:poll.3s="refreshQr" @endif class="flex flex-col items-center gap-4 py-2">
    @if ($status === 'connected')
        <div class="flex flex-col items-center gap-2 text-center">
            <x-filament::icon icon="heroicon-o-check-circle" class="h-16 w-16 text-success-500" />
            <p class="text-lg font-semibold text-gray-950 dark:text-white">Conectado!</p>
            <p class="text-sm text-gray-500 dark:text-gray-400">Você já pode fechar esta janela.</p>
        </div>
    @elseif ($qrCode)
        <div class="max-w-full rounded-xl bg-white p-3 shadow-sm ring-1 ring-gray-950/5">
            <img src="{{ $qrCode }}" alt="QR Code para conectar o WhatsApp" class="aspect-square h-auto w-64 max-w-full" />
        </div>
        <p class="flex items-center gap-2 text-sm text-gray-500 dark:text-gray-400">
            <x-filament::loading-indicator class="h-4 w-4" />
            O QR Code se atualiza sozinho. Aguardando leitura…
        </p>
    @elseif ($error)
        <p class="text-center text-sm text-danger-600 dark:text-danger-400">{{ $error }}</p>
    @else
        <div class="flex aspect-square w-64 max-w-full items-center justify-center">
            <x-filament::loading-indicator class="h-10 w-10 text-primary-500" />
        </div>
        <p class="text-sm text-gray-500 dark:text-gray-400">Gerando QR Code…</p>
    @endif

    @if ($error && $qrCode)
        <p class="text-center text-sm text-danger-600 dark:text-danger-400">{{ $error }}</p>
    @endif
</div>
