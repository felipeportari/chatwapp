<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

enum MessageType: string implements HasLabel
{
    case Text = 'text';
    case Image = 'image';
    case Video = 'video';
    case Audio = 'audio';
    case Document = 'document';
    case Sticker = 'sticker';
    case Location = 'location';
    case Contact = 'contact';
    case Reaction = 'reaction';
    case Unsupported = 'unsupported';

    public function hasMedia(): bool
    {
        return in_array($this, [self::Image, self::Video, self::Audio, self::Document, self::Sticker], true);
    }

    public function getLabel(): string
    {
        return match ($this) {
            self::Text => 'Texto',
            self::Image => 'Imagem',
            self::Video => 'Vídeo',
            self::Audio => 'Áudio',
            self::Document => 'Documento',
            self::Sticker => 'Figurinha',
            self::Location => 'Localização',
            self::Contact => 'Contato',
            self::Reaction => 'Reação',
            self::Unsupported => 'Mensagem não suportada',
        };
    }

    /** Short text for conversation lists and notifications. */
    public function previewIcon(): string
    {
        return match ($this) {
            self::Image => '📷',
            self::Video => '🎥',
            self::Audio => '🎤',
            self::Document => '📄',
            self::Sticker => '💟',
            self::Location => '📍',
            self::Contact => '👤',
            default => '',
        };
    }
}
