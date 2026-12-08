<?php

namespace App\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

enum ConversationStatus: string implements HasColor, HasLabel
{
    case Pending = 'pending';
    case Open = 'open';
    case Closed = 'closed';

    public function getLabel(): string
    {
        return match ($this) {
            self::Pending => 'Aguardando',
            self::Open => 'Em atendimento',
            self::Closed => 'Finalizada',
        };
    }

    public function getColor(): string
    {
        return match ($this) {
            self::Pending => 'warning',
            self::Open => 'success',
            self::Closed => 'gray',
        };
    }
}
