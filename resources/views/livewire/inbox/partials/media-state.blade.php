@if ($message->media_status === \App\Models\Message::MEDIA_FAILED)
    <p class="text-xs italic text-gray-500">Mídia indisponível. Veja no celular.</p>
@else
    <p class="flex items-center gap-1 text-xs italic text-gray-500">
        <x-filament::loading-indicator class="h-3.5 w-3.5" /> Baixando {{ mb_strtolower($message->type->getLabel()) }}…
    </p>
@endif
