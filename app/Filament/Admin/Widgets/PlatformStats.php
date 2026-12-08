<?php

namespace App\Filament\Admin\Widgets;

use App\Enums\InstanceStatus;
use App\Enums\TenantStatus;
use App\Models\Instance;
use App\Models\Message;
use App\Models\Tenant;
use App\Support\PlatformTime;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

/**
 * Platform totals. Counts only: no customer content is read here.
 * (The platform panel runs inside its single cross-tenant middleware.)
 */
class PlatformStats extends StatsOverviewWidget
{
    protected static ?int $sort = 1;

    protected int|string|array $columnSpan = 'full';

    protected ?string $pollingInterval = '60s';

    protected function getStats(): array
    {
        $byStatus = Instance::query()->selectRaw('status, count(*) as total')->groupBy('status')->pluck('total', 'status');
        $connected = (int) ($byStatus[InstanceStatus::Connected->value] ?? 0);
        $connecting = (int) ($byStatus[InstanceStatus::Connecting->value] ?? 0);
        $disconnected = (int) ($byStatus[InstanceStatus::Disconnected->value] ?? 0);

        return [
            Stat::make('Empresas ativas', Tenant::query()->where('status', TenantStatus::Active)->count())
                ->description(Tenant::query()->where('status', TenantStatus::Suspended)->count().' suspensas'),
            Stat::make('Conexões conectadas', $connected)
                ->description("{$connecting} conectando · {$disconnected} desconectadas")
                ->color($disconnected > 0 ? 'warning' : 'success'),
            Stat::make('Mensagens hoje', Message::query()->where('created_at', '>=', now(PlatformTime::TIMEZONE)->startOfDay()->utc())->count())
                ->description('Recebidas e enviadas, todas as empresas'),
        ];
    }
}
