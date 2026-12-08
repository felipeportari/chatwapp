<?php

namespace App\Filament\App\Widgets;

use App\Enums\ConversationStatus;
use App\Filament\App\Widgets\Concerns\ReportsOnConversations;
use App\Models\Department;
use Filament\Widgets\Widget;

/**
 * Volume per department in the period. Admins and supervisors only.
 */
class DepartmentVolume extends Widget
{
    use ReportsOnConversations;

    protected static ?int $sort = 3;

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

        $count = fn ($query) => $query->selectRaw('department_id, count(*) as total')->groupBy('department_id')->pluck('total', 'department_id');

        $new = $count($this->visibleConversations()->where('created_at', '>=', $from)->where('created_at', '<', $to));
        $closed = $count($this->visibleConversations()->where('status', ConversationStatus::Closed)->where('closed_at', '>=', $from)->where('closed_at', '<', $to));
        $waiting = $count($this->visibleConversations()->where('status', ConversationStatus::Pending));
        $response = $this->answeredInPeriod()
            ->selectRaw('department_id, avg(extract(epoch from (first_response_at - created_at))) as seconds')
            ->groupBy('department_id')
            ->pluck('seconds', 'department_id');

        $ids = $new->keys()->merge($closed->keys())->merge($waiting->keys())->merge($response->keys())->unique();

        return [
            'heading' => 'Por setor',
            'period' => $this->periodLabel(),
            'columns' => ['Setor', 'Novos', 'Finalizados', 'Aguardando agora', '1ª resposta média'],
            'rows' => Department::query()->whereKey($ids)->orderBy('name')->get(['id', 'name'])->map(fn (Department $department) => [
                $department->name,
                (int) ($new[$department->id] ?? 0),
                (int) ($closed[$department->id] ?? 0),
                (int) ($waiting[$department->id] ?? 0),
                isset($response[$department->id]) ? (float) $response[$department->id] : null,
            ])->all(),
        ];
    }
}
