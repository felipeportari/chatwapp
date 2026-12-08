<?php

namespace App\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

enum InstanceStatus: string implements HasColor, HasLabel
{
    case Disconnected = 'disconnected';
    case Connecting = 'connecting';
    case Connected = 'connected';

    /**
     * Maps Evolution/Baileys connection states (open, connecting, close, refused).
     */
    public static function fromEvolution(?string $state): self
    {
        return match ($state) {
            'open' => self::Connected,
            'connecting' => self::Connecting,
            default => self::Disconnected,
        };
    }

    public function getLabel(): string
    {
        return match ($this) {
            self::Disconnected => 'Desconectada',
            self::Connecting => 'Conectando',
            self::Connected => 'Conectada',
        };
    }

    public function getColor(): string
    {
        return match ($this) {
            self::Disconnected => 'danger',
            self::Connecting => 'warning',
            self::Connected => 'success',
        };
    }
}
