<?php

namespace App\Filament\App\Widgets;

use App\Enums\ConversationStatus;
use App\Filament\App\Widgets\Concerns\ReportsOnConversations;
use App\Support\InboxTime;
use Carbon\CarbonImmutable;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

class AttendanceStats extends StatsOverviewWidget
{
    use ReportsOnConversations;

    protected static ?int $sort = 1;

    protected int|string|array $columnSpan = 'full';

    protected ?string $pollingInterval = '30s';

    /**
     * Two cards per row on phones instead of a tall single column.
     *
     * @return array<string, ?int>
     */
    protected function getColumns(): array
    {
        return ['default' => 2, '@xl' => 3, '!@lg' => 3];
    }

    protected function getStats(): array
    {
        [$from, $to] = $this->period();
        $startOfToday = CarbonImmutable::now($this->timezone())->startOfDay()->utc();

        $waiting = $this->visibleConversations()->where('status', ConversationStatus::Pending)->count();
        $open = $this->visibleConversations()->where('status', ConversationStatus::Open)->count();
        $closedToday = $this->visibleConversations()->where('status', ConversationStatus::Closed)->where('closed_at', '>=', $startOfToday)->count();
        $new = $this->visibleConversations()->where('created_at', '>=', $from)->where('created_at', '<', $to)->count();
        $average = $this->answeredInPeriod()->selectRaw('avg(extract(epoch from (first_response_at - created_at))) as seconds')->value('seconds');

        return [
            Stat::make('Aguardando agora', $waiting)
                ->description('Na fila, sem atendente')
                ->color($waiting > 0 ? 'warning' : 'gray'),
            Stat::make('Em atendimento', $open)->description('Conversas abertas'),
            Stat::make('Finalizados hoje', $closedToday),
            Stat::make('Novos atendimentos', $new)->description($this->periodLabel()),
            Stat::make('1ª resposta média', InboxTime::duration($average === null ? null : (float) $average))
                ->description($this->periodLabel().' · conversas iniciadas pelo cliente'),
        ];
    }
}
