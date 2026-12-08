@php
    use App\Enums\ConversationEventType;
    use App\Support\InboxTime;
@endphp

@if ($event->type === ConversationEventType::Note)
    <div class="flex justify-center py-1.5" wire:key="event-{{ $event->id }}">
        <div class="w-full max-w-lg rounded-xl border border-warning-200 bg-warning-50 px-3 py-2 text-sm text-gray-900 dark:border-warning-400/20 dark:bg-warning-400/10 dark:text-gray-100">
            <p class="mb-0.5 flex items-center gap-1.5 text-xs font-medium text-warning-700 dark:text-warning-400">
                <x-filament::icon icon="heroicon-m-lock-closed" class="h-3.5 w-3.5" />
                Nota interna · {{ $event->user->name ?? 'Usuário removido' }}
                <span class="ms-auto font-normal text-gray-500 dark:text-gray-400">{{ $event->created_at->copy()->setTimezone($timezone)->format('H:i') }}</span>
            </p>
            <p class="whitespace-pre-line break-words">{{ $event->body }}</p>
        </div>
    </div>
@else
    <div class="flex flex-col items-center gap-1 py-1.5 text-center" wire:key="event-{{ $event->id }}">
        <span class="inline-flex max-w-full items-center gap-1.5 rounded-lg bg-gray-100 px-3 py-1 text-xs text-gray-600 dark:bg-white/5 dark:text-gray-300">
            <x-filament::icon :icon="match ($event->type) {
                ConversationEventType::Transferred => 'heroicon-m-arrows-right-left',
                ConversationEventType::Closed => 'heroicon-m-check-circle',
                ConversationEventType::Reopened => 'heroicon-m-arrow-path',
                ConversationEventType::Assumed => 'heroicon-m-hand-raised',
                default => 'heroicon-m-chat-bubble-left-right',
            }" class="h-3.5 w-3.5 shrink-0 text-gray-400" />
            <span>{{ $event->summary() }} <span class="whitespace-nowrap text-gray-400">· {{ $event->created_at->copy()->setTimezone($timezone)->format('H:i') }}</span></span>
        </span>
        @if ($event->body)
            <span class="max-w-md whitespace-pre-line break-words text-xs italic text-gray-500 dark:text-gray-400">“{{ $event->body }}”</span>
        @endif
    </div>
@endif
