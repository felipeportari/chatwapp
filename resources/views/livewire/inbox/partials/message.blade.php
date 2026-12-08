@php
    use App\Enums\MessageStatus;
    use App\Enums\MessageType;
    use App\Models\Message;
    use App\Support\InboxTime;
    use App\Support\WhatsAppFormatter;

    $out = ! $message->isInbound();
    $mediaUrl = $message->media_status === Message::MEDIA_READY ? route('media.show', $message->id) : null;
    $isCurrent = $message->conversation_id === $conversation->id;
    $canQuote = $canReply && $isCurrent && $message->wa_message_id && $message->type !== MessageType::Reaction;
    $canRetry = $out && $message->status === MessageStatus::Failed && auth()->user()->can('retry', $message);
@endphp

@if ($message->type === MessageType::Reaction)
    <div @class(['flex py-0.5', 'justify-end' => $out, 'justify-start' => ! $out]) wire:key="message-{{ $message->id }}">
        <span class="rounded-full bg-white px-2.5 py-0.5 text-xs text-gray-500 shadow-sm ring-1 ring-gray-950/5 dark:bg-gray-800 dark:text-gray-400 dark:ring-white/10">
            {{ $message->body ?: '—' }}
            {{ $out ? 'Você reagiu' : 'Reagiu' }}{{ $message->quoted ? ' a "'.str($message->quoted->preview())->limit(40).'"' : '' }}
        </span>
    </div>
@else
    <div @class(['group flex py-0.5', 'justify-end' => $out, 'justify-start' => ! $out]) wire:key="message-{{ $message->id }}">
        <div @class([
            'relative max-w-[85%] rounded-2xl px-3 py-2 text-sm shadow-sm sm:max-w-[70%]',
            'rounded-br-sm bg-primary-100 text-gray-900 dark:bg-primary-900/60 dark:text-gray-50' => $out,
            'rounded-bl-sm bg-white text-gray-900 ring-1 ring-gray-950/5 dark:bg-gray-800 dark:text-gray-50 dark:ring-white/10' => ! $out,
            'opacity-70' => $message->revoked_at,
        ])>
            @if ($out && $message->user)
                <p class="mb-0.5 text-xs font-semibold text-primary-700 dark:text-primary-300">{{ $message->user->name }}</p>
            @elseif ($out && $message->automated)
                <p class="mb-0.5 text-xs font-semibold text-gray-500">Mensagem automática</p>
            @elseif ($out)
                <p class="mb-0.5 text-xs font-semibold text-gray-500">Enviada pelo celular</p>
            @endif

            @if ($message->quoted)
                <div class="mb-1.5 rounded-lg border-s-4 border-primary-500 bg-black/5 px-2 py-1 text-xs dark:bg-white/10">
                    <p class="font-semibold">{{ $message->quoted->isInbound() ? $conversation->contact->display_name : 'Você' }}</p>
                    <p class="line-clamp-2 text-gray-600 dark:text-gray-300">{{ $message->quoted->preview() }}</p>
                </div>
            @endif

            @if ($message->revoked_at)
                <p class="mb-1 text-xs italic text-gray-500">🚫 Apagada no WhatsApp</p>
            @endif

            @switch($message->type)
                @case(MessageType::Image)
                @case(MessageType::Sticker)
                    @if ($mediaUrl)
                        <a href="{{ $mediaUrl }}" target="_blank" rel="noopener">
                            <img src="{{ $mediaUrl }}" alt="{{ $message->type->getLabel() }}" loading="lazy" @class(['rounded-lg', 'max-h-72 w-auto' => $message->type === MessageType::Image, 'h-32 w-32 object-contain' => $message->type === MessageType::Sticker]) />
                        </a>
                    @else
                        @include('livewire.inbox.partials.media-state')
                    @endif
                    @break

                @case(MessageType::Video)
                    @if ($mediaUrl)
                        <video controls preload="metadata" src="{{ $mediaUrl }}" class="max-h-72 rounded-lg"></video>
                    @else
                        @include('livewire.inbox.partials.media-state')
                    @endif
                    @break

                @case(MessageType::Audio)
                    @if ($mediaUrl)
                        <audio controls preload="none" src="{{ $mediaUrl }}" class="w-64 max-w-full"></audio>
                    @else
                        @include('livewire.inbox.partials.media-state')
                    @endif
                    @break

                @case(MessageType::Document)
                    <div class="flex items-center gap-2 rounded-lg bg-black/5 px-2 py-2 dark:bg-white/10">
                        <x-filament::icon icon="heroicon-o-document-text" class="h-6 w-6 shrink-0 text-gray-500" />
                        <div class="min-w-0 flex-1">
                            <p class="truncate font-medium">{{ $message->media_name ?: 'Documento' }}</p>
                            <p class="text-xs text-gray-500">{{ InboxTime::size($message->media_size) }}</p>
                        </div>
                        @if ($mediaUrl)
                            <a href="{{ $mediaUrl }}?download=1" class="rounded p-1 text-gray-500 hover:bg-black/5" aria-label="Baixar">
                                <x-filament::icon icon="heroicon-m-arrow-down-tray" class="h-5 w-5" />
                            </a>
                        @else
                            @include('livewire.inbox.partials.media-state')
                        @endif
                    </div>
                    @break

                @case(MessageType::Location)
                    @php($lat = data_get($message->metadata, 'latitude'))
                    @php($lng = data_get($message->metadata, 'longitude'))
                    <p>📍 {{ $message->body ?: 'Localização' }}</p>
                    @if (is_numeric($lat) && is_numeric($lng))
                        <a href="https://www.google.com/maps?q={{ (float) $lat }},{{ (float) $lng }}" target="_blank" rel="noopener noreferrer" class="text-xs underline">Abrir no mapa</a>
                    @endif
                    @break

                @case(MessageType::Contact)
                    @foreach ((array) data_get($message->metadata, 'contacts', []) as $card)
                        <div class="flex items-center gap-2 py-0.5">
                            <x-filament::icon icon="heroicon-o-user-circle" class="h-5 w-5 text-gray-500" />
                            <div>
                                <p class="font-medium">{{ data_get($card, 'name') ?: 'Contato' }}</p>
                                <p class="text-xs text-gray-500">{{ implode(', ', (array) data_get($card, 'phones', [])) }}</p>
                            </div>
                        </div>
                    @endforeach
                    @break

                @case(MessageType::Unsupported)
                    <p class="italic text-gray-500">Mensagem não suportada{{ data_get($message->metadata, 'original_type') ? ' ('.data_get($message->metadata, 'original_type').')' : '' }}. Veja no celular.</p>
                    @break
            @endswitch

            @if ($message->body && in_array($message->type, [MessageType::Text, MessageType::Image, MessageType::Video, MessageType::Document], true))
                <div @class(['break-words', 'mt-1' => $message->type !== MessageType::Text])>{{ WhatsAppFormatter::toHtml($message->body) }}</div>
            @endif

            <div class="mt-1 flex items-center justify-end gap-1 text-[11px] text-gray-500 dark:text-gray-400">
                <span>{{ ($message->sent_at ?? $message->created_at)->copy()->setTimezone($timezone)->format('H:i') }}</span>
                @if ($out)
                    @switch($message->status)
                        @case(MessageStatus::Pending)
                            <x-filament::icon icon="heroicon-m-clock" class="h-3.5 w-3.5" title="Enviando" />
                            @break
                        @case(MessageStatus::Sent)
                            <span title="Enviada">✓</span>
                            @break
                        @case(MessageStatus::Delivered)
                            <span title="Entregue">✓✓</span>
                            @break
                        @case(MessageStatus::Read)
                            <span class="text-sky-500" title="Lida">✓✓</span>
                            @break
                        @case(MessageStatus::Failed)
                            <x-filament::icon icon="heroicon-m-exclamation-circle" class="h-4 w-4 text-danger-500" title="Falhou" />
                            @break
                    @endswitch
                @endif
            </div>

            @if ($out && $message->status === MessageStatus::Failed)
                <div class="mt-1 flex items-center justify-end gap-2 text-xs text-danger-600 dark:text-danger-400">
                    <span>{{ $message->error ?: 'Não enviada.' }}</span>
                    @if ($canRetry)
                        <button type="button" wire:click="retry({{ $message->id }})" class="font-semibold underline">Reenviar</button>
                    @endif
                </div>
            @endif

            @if ($canQuote)
                <button
                    type="button"
                    wire:click="replyTo({{ $message->id }})"
                    @class([
                        'absolute top-1 hidden rounded-full bg-white p-1 text-gray-500 shadow ring-1 ring-gray-950/10 group-hover:block dark:bg-gray-700',
                        '-start-8' => $out,
                        '-end-8' => ! $out,
                    ])
                    aria-label="Responder"
                    title="Responder"
                >
                    <x-filament::icon icon="heroicon-m-arrow-uturn-left" class="h-3.5 w-3.5" />
                </button>
            @endif
        </div>
    </div>
@endif
