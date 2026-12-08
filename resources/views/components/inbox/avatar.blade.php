@props(['contact', 'size' => 'h-10 w-10 text-sm'])
@php
    $initials = collect(preg_split('/\s+/', trim($contact->display_name)))
        ->filter(fn ($p) => preg_match('/^\pL/u', $p))
        ->take(2)
        ->map(fn ($p) => mb_strtoupper(mb_substr($p, 0, 1)))
        ->join('') ?: '#';
    $avatar = is_string($contact->avatar_url) && str_starts_with($contact->avatar_url, 'https://') ? $contact->avatar_url : null;
@endphp
<span class="relative inline-flex {{ $size }} shrink-0 items-center justify-center overflow-hidden rounded-full bg-primary-100 font-semibold text-primary-700 dark:bg-primary-500/20 dark:text-primary-300">
    <span>{{ $initials }}</span>
    @if ($avatar)
        <img src="{{ $avatar }}" alt="" referrerpolicy="no-referrer" loading="lazy" class="absolute inset-0 h-full w-full object-cover" x-on:error="$el.remove()" />
    @endif
</span>
