<?php

namespace App\Filament\Admin\Widgets;

use App\Enums\MessageDirection;
use App\Models\Message;
use App\Support\PlatformTime;
use Carbon\CarbonImmutable;
use Filament\Widgets\ChartWidget;

/**
 * Messages per day across all companies (last 14 days).
 */
class MessagesPerDay extends ChartWidget
{
    protected static ?int $sort = 2;

    protected int|string|array $columnSpan = 'full';

    protected ?string $heading = 'Mensagens por dia';

    protected ?string $description = 'Últimos 14 dias, todas as empresas';

    protected ?string $maxHeight = '260px';

    protected function getType(): string
    {
        return 'line';
    }

    protected function getData(): array
    {
        $tz = PlatformTime::TIMEZONE;
        $start = CarbonImmutable::now($tz)->startOfDay()->subDays(13);

        $rows = Message::query()
            ->where('created_at', '>=', $start->utc())
            ->selectRaw("to_char((created_at at time zone 'UTC') at time zone ?, 'YYYY-MM-DD') as day, direction, count(*) as total", [$tz])
            ->groupBy('day', 'direction')
            ->get();

        $days = collect(range(0, 13))->map(fn (int $offset) => $start->addDays($offset));
        $series = fn (MessageDirection $direction) => $days->map(fn (CarbonImmutable $day) => (int) $rows
            ->first(fn ($row) => $row->getAttribute('day') === $day->format('Y-m-d') && $row->getAttribute('direction') === $direction)
            ?->getAttribute('total'))->all();

        return [
            'datasets' => [
                ['label' => 'Recebidas', 'data' => $series(MessageDirection::In), 'borderColor' => '#16a34a', 'backgroundColor' => 'rgba(22, 163, 74, 0.1)', 'fill' => true, 'tension' => 0.3],
                ['label' => 'Enviadas', 'data' => $series(MessageDirection::Out), 'borderColor' => '#2563eb', 'backgroundColor' => 'rgba(37, 99, 235, 0.08)', 'fill' => true, 'tension' => 0.3],
            ],
            'labels' => $days->map(fn (CarbonImmutable $day) => $day->format('d/m'))->all(),
        ];
    }
}
