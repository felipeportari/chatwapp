<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

enum ConversationEventType: string implements HasLabel
{
    case Started = 'started';
    case Assumed = 'assumed';
    case Transferred = 'transferred';
    case Closed = 'closed';
    case Reopened = 'reopened';
    case Note = 'note';

    public function getLabel(): string
    {
        return match ($this) {
            self::Started => 'Iniciou a conversa',
            self::Assumed => 'Assumiu o atendimento',
            self::Transferred => 'Transferiu o atendimento',
            self::Closed => 'Finalizou o atendimento',
            self::Reopened => 'Reabriu o atendimento',
            self::Note => 'Nota interna',
        };
    }
}
