<?php

namespace App\Filament\App\Widgets;

use App\Enums\ConversationStatus;
use App\Enums\MessageDirection;
use App\Filament\App\Widgets\Concerns\ReportsOnConversations;
use App\Models\Message;
use App\Models\User;
use Filament\Widgets\Widget;
use Illuminate\Support\Collection;

/**
 * Volume per agent in the period: finished conversations, messages sent and
 * average first response. Admins and supervisors only.
 */
class AgentVolume extends Widget
{
    use ReportsOnConversations;

    protected static ?int $sort = 2;

    protected string $view = 'filament.app.widgets.volume-table';

    public static function canView(): bool
    {
        return static::canViewManagerReports();
    }

    /**
     * @return array<string, mixed>
     */
    protected function getViewData(): array
    {
        [$from, $to] = $this->period();

        $closed = $this->visibleConversations()
            ->where('status', ConversationStatus::Closed)
            ->where('closed_at', '>=', $from)->where('closed_at', '<', $to)
            ->whereNotNull('user_id')
            ->selectRaw('user_id, count(*) as total')
            ->groupBy('user_id')
            ->pluck('total', 'user_id');

        $sent = Message::query()
            ->whereIn('conversation_id', $this->visibleConversations()->select('id'))
            ->where('direction', MessageDirection::Out)
            ->whereNotNull('user_id')
            ->where('sent_at', '>=', $from)->where('sent_at', '<', $to)
            ->selectRaw('user_id, count(*) as total')
            ->groupBy('user_id')
            ->pluck('total', 'user_id');

        $response = $this->answeredInPeriod()
            ->whereNotNull('user_id')
            ->selectRaw('user_id, avg(extract(epoch from (first_response_at - created_at))) as seconds')
            ->groupBy('user_id')
            ->pluck('seconds', 'user_id');

        $ids = $closed->keys()->merge($sent->keys())->merge($response->keys())->unique();

        /** @var Collection<int, User> $users */
        $users = User::query()->whereKey($ids)->orderBy('name')->get(['id', 'name']);

        return [
            'heading' => 'Por atendente',
            'period' => $this->periodLabel(),
            'columns' => ['Atendente', 'Finalizados', 'Mensagens enviadas', '1ª resposta média'],
            'rows' => $users->map(fn (User $user) => [
                $user->name,
                (int) ($closed[$user->id] ?? 0),
                (int) ($sent[$user->id] ?? 0),
                isset($response[$user->id]) ? (float) $response[$user->id] : null,
            ])->all(),
        ];
    }
}
