<?php

namespace App\Support;

use App\Models\Conversation;
use App\Models\User;

/**
 * Fills {{nome}}, {{protocolo}} and {{atendente}} in quick replies and automatic
 * messages. A missing value is dropped and the punctuation around it tidied
 * ("Olá, {{nome}}!" with no name becomes "Olá!").
 */
class MessageTemplate
{
    public const VARIABLES = [
        '{{nome}}' => 'nome do contato',
        '{{protocolo}}' => 'protocolo do atendimento',
        '{{atendente}}' => 'nome do atendente',
    ];

    public static function render(string $text, Conversation $conversation, ?User $agent = null): string
    {
        $contact = $conversation->contact;

        $filled = strtr($text, [
            // Not display_name: the phone's address-book name may be an internal label and is never sent.
            '{{nome}}' => (string) ($contact->name ?: $contact->push_name),
            '{{protocolo}}' => $conversation->protocol,
            '{{atendente}}' => (string) $agent?->name,
        ]);

        if ($filled === $text) {
            return $text;
        }

        $tidy = preg_replace(['/[ \t]+([,.!?;:])/u', '/,([!?.])/u', '/[ \t]{2,}/u'], ['$1', '$1', ' '], $filled);

        return trim($tidy ?? $filled);
    }

    public static function help(): string
    {
        return 'Variáveis: '.implode(', ', array_map(
            fn (string $variable, string $meaning) => "{$variable} ({$meaning})",
            array_keys(self::VARIABLES),
            self::VARIABLES,
        )).'.';
    }
}
