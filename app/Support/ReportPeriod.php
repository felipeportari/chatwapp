<?php

namespace App\Support;

use Carbon\CarbonImmutable;

/**
 * Report periods, computed in the company's timezone and returned in UTC.
 */
class ReportPeriod
{
    public const OPTIONS = [
        'today' => 'Hoje',
        'yesterday' => 'Ontem',
        '7d' => 'Últimos 7 dias',
        '30d' => 'Últimos 30 dias',
        'month' => 'Este mês',
    ];

    /**
     * @return array{0: CarbonImmutable, 1: CarbonImmutable} [from, to) in UTC
     */
    public static function range(?string $period, string $timezone): array
    {
        $today = CarbonImmutable::now($timezone)->startOfDay();
        $tomorrow = $today->addDay();

        [$from, $to] = match ($period) {
            'yesterday' => [$today->subDay(), $today],
            '7d' => [$today->subDays(6), $tomorrow],
            '30d' => [$today->subDays(29), $tomorrow],
            'month' => [$today->startOfMonth(), $tomorrow],
            default => [$today, $tomorrow],
        };

        return [$from->utc(), $to->utc()];
    }

    public static function label(?string $period): string
    {
        return self::OPTIONS[$period] ?? self::OPTIONS['today'];
    }
}
