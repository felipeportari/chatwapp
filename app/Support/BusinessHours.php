<?php

namespace App\Support;

use Carbon\CarbonInterface;

/**
 * Company opening hours, stored in settings.business_hours:
 * {"enabled": true, "days": {"1": {"open": true, "from": "08:00", "to": "18:00"}, ...}}
 * Days follow ISO numbering (1 = Monday ... 7 = Sunday) in the company's timezone.
 * Without hours configured, the company counts as always open.
 */
class BusinessHours
{
    public const DAYS = [
        1 => 'Segunda-feira',
        2 => 'Terça-feira',
        3 => 'Quarta-feira',
        4 => 'Quinta-feira',
        5 => 'Sexta-feira',
        6 => 'Sábado',
        7 => 'Domingo',
    ];

    /**
     * @param  array<string, mixed>|null  $config
     */
    public static function isOpen(?array $config, string $timezone, CarbonInterface $at): bool
    {
        if (! ($config['enabled'] ?? false)) {
            return true;
        }

        $local = $at->copy()->setTimezone($timezone);
        $day = $config['days'][(string) $local->dayOfWeekIso] ?? $config['days'][$local->dayOfWeekIso] ?? null;

        if (! is_array($day) || ! ($day['open'] ?? false)) {
            return false;
        }

        $time = $local->format('H:i');

        return is_string($day['from'] ?? null) && is_string($day['to'] ?? null)
            && $time >= substr($day['from'], 0, 5)
            && $time < substr($day['to'], 0, 5);
    }

    /**
     * Monday to Friday, 08:00 to 18:00.
     *
     * @return array<string, mixed>
     */
    public static function defaults(): array
    {
        $days = [];

        foreach (array_keys(self::DAYS) as $day) {
            $days[(string) $day] = ['open' => $day <= 5, 'from' => '08:00', 'to' => '18:00'];
        }

        return ['enabled' => false, 'days' => $days];
    }
}
