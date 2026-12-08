<?php

namespace App\Support;

use Carbon\CarbonInterface;

/**
 * Short pt-BR times for the chat screen, in the company's timezone.
 */
class InboxTime
{
    public static function short(?CarbonInterface $at, string $timezone): string
    {
        if (! $at) {
            return '';
        }

        $local = $at->copy()->setTimezone($timezone)->locale('pt_BR');
        $today = now($timezone)->startOfDay();

        return match (true) {
            $local->greaterThanOrEqualTo($today) => $local->format('H:i'),
            $local->greaterThanOrEqualTo($today->copy()->subDay()) => 'Ontem',
            $local->greaterThanOrEqualTo($today->copy()->subDays(6)) => ucfirst($local->translatedFormat('l')),
            default => $local->format('d/m/Y'),
        };
    }

    public static function day(CarbonInterface $at, string $timezone): string
    {
        $local = $at->copy()->setTimezone($timezone)->locale('pt_BR');
        $today = now($timezone)->startOfDay();

        return match (true) {
            $local->greaterThanOrEqualTo($today) => 'Hoje',
            $local->greaterThanOrEqualTo($today->copy()->subDay()) => 'Ontem',
            default => $local->translatedFormat('j \d\e F \d\e Y'),
        };
    }

    public static function full(?CarbonInterface $at, string $timezone): string
    {
        return $at ? $at->copy()->setTimezone($timezone)->format('d/m/Y H:i') : '—';
    }

    public static function size(?int $bytes): string
    {
        if (! $bytes) {
            return '';
        }

        return match (true) {
            $bytes >= 1048576 => number_format($bytes / 1048576, 1, ',', '.').' MB',
            $bytes >= 1024 => number_format($bytes / 1024, 0, ',', '.').' KB',
            default => $bytes.' B',
        };
    }
}
