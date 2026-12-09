@php
    use App\Support\InboxTime;
@endphp

<x-filament-widgets::widget>
    <x-filament::section :heading="$heading" :description="$period">
        @if ($rows === [])
            <p class="text-sm text-gray-500 dark:text-gray-400">Sem atividade no período.</p>
        @else
            <div class="-mx-2 overflow-x-auto">
                <table class="w-full text-sm">
                    <thead>
                        <tr class="text-start text-xs text-gray-500 dark:text-gray-400">
                            @foreach ($columns as $index => $column)
                                <th @class(['whitespace-nowrap px-2 pb-2 font-medium', 'text-start' => $index === 0, 'text-end' => $index > 0])>{{ $column }}</th>
                            @endforeach
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-100 dark:divide-white/5">
                        @foreach ($rows as $row)
                            <tr>
                                @foreach ($row as $index => $value)
                                    <td @class(['px-2 py-2', 'text-start font-medium text-gray-950 dark:text-white' => $index === 0, 'text-end tabular-nums text-gray-700 dark:text-gray-200' => $index > 0])>
                                        @if ($index === count($row) - 1)
                                            {{ InboxTime::duration($value) }}
                                        @else
                                            {{ $value }}
                                        @endif
                                    </td>
                                @endforeach
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </x-filament::section>
</x-filament-widgets::widget>
