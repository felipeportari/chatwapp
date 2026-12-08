<?php

namespace App\Services\Inbound;

use App\Enums\MessageStatus;
use App\Enums\MessageType;
use App\Support\Jid;
use Carbon\CarbonImmutable;

/**
 * Turns Evolution's prepared message (v2.3.8 `prepareMessage`) into a ParsedMessage.
 *
 * Shape: {key: {id, fromMe, remoteJid, remoteJidAlt?, addressingMode?, participant?},
 *         pushName, status, message: {...}, contextInfo, messageType, messageTimestamp, ...}
 *
 * Evolution already turns extendedTextMessage into `conversation` and unwraps
 * documentWithCaptionMessage; both original forms are still accepted here.
 */
class MessageParser
{
    /**
     * Returns null for anything out of scope (groups, status, newsletters) or malformed.
     *
     * @param  array<string, mixed>  $raw
     */
    public function parse(array $raw): ?ParsedMessage
    {
        $key = is_array($raw['key'] ?? null) ? $raw['key'] : [];
        $waId = is_string($key['id'] ?? null) ? $key['id'] : null;

        $jids = array_values(array_filter(array_map(
            fn ($v) => is_string($v) ? Jid::normalize($v) : null,
            [$key['remoteJid'] ?? null, $key['remoteJidAlt'] ?? null],
        )));

        if ($waId === null || $jids === [] || Jid::isIgnored($jids[0])) {
            return null;
        }

        $phoneJid = collect($jids)->first(fn ($j) => Jid::isPhone($j));
        $lid = collect($jids)->first(fn ($j) => Jid::isLid($j));

        if ($phoneJid === null && $lid === null) {
            return null;
        }

        $message = is_array($raw['message'] ?? null) ? $raw['message'] : [];
        $message = $this->unwrap($message);
        $messageType = is_string($raw['messageType'] ?? null) ? $raw['messageType'] : (array_key_first($message) ?? 'unknown');

        [$type, $body, $metadata, $media, $reactionTarget] = $this->content($messageType, $message);

        $contextInfo = $raw['contextInfo'] ?? ($message[$messageType]['contextInfo'] ?? null);
        $quoted = is_array($contextInfo) && is_string($contextInfo['stanzaId'] ?? null) ? $contextInfo['stanzaId'] : null;

        $fromMe = (bool) ($key['fromMe'] ?? false);
        $pushName = is_string($raw['pushName'] ?? null) && ! $fromMe ? trim($raw['pushName']) : null;

        return new ParsedMessage(
            waId: $waId,
            fromMe: $fromMe,
            phoneJid: $phoneJid,
            lid: $lid,
            pushName: $pushName !== '' ? $pushName : null,
            type: $type,
            body: $body,
            metadata: $metadata,
            mediaMime: $media['mime'] ?? null,
            mediaName: $media['name'] ?? null,
            mediaSize: $media['size'] ?? null,
            quotedWaId: $quoted,
            reactionTargetWaId: $reactionTarget,
            status: MessageStatus::fromEvolution($raw['status'] ?? null),
            timestamp: $this->timestamp($raw['messageTimestamp'] ?? null),
            raw: $raw,
        );
    }

    /**
     * @param  array<string, mixed>  $message
     * @return array<string, mixed>
     */
    private function unwrap(array $message): array
    {
        foreach (['ephemeralMessage', 'viewOnceMessage', 'viewOnceMessageV2', 'viewOnceMessageV2Extension', 'documentWithCaptionMessage'] as $wrapper) {
            if (isset($message[$wrapper]['message']) && is_array($message[$wrapper]['message'])) {
                return $this->unwrap($message[$wrapper]['message']);
            }
        }

        return $message;
    }

    /**
     * @param  array<string, mixed>  $message
     * @return array{0: MessageType, 1: ?string, 2: array<string, mixed>, 3: array{mime?: ?string, name?: ?string, size?: ?int}, 4: ?string}
     */
    private function content(string $messageType, array $message): array
    {
        $m = is_array($message[$messageType] ?? null) ? $message[$messageType] : [];
        $text = fn (?string $v) => is_string($v) && trim($v) !== '' ? $v : null;
        $media = fn (array $m, ?string $name = null) => [
            'mime' => is_string($m['mimetype'] ?? null) ? explode(';', $m['mimetype'])[0] : null,
            'name' => $name,
            'size' => is_numeric($m['fileLength'] ?? null) ? (int) $m['fileLength'] : (is_array($m['fileLength'] ?? null) ? (int) ($m['fileLength']['low'] ?? 0) : null),
        ];

        return match ($messageType) {
            'conversation' => [MessageType::Text, $text($message['conversation'] ?? null), [], [], null],
            'extendedTextMessage' => [MessageType::Text, $text($m['text'] ?? null), [], [], null],
            'imageMessage' => [MessageType::Image, $text($m['caption'] ?? null), [], $media($m), null],
            'videoMessage', 'ptvMessage' => [MessageType::Video, $text($m['caption'] ?? null), ['seconds' => $m['seconds'] ?? null, 'gif' => (bool) ($m['gifPlayback'] ?? false)], $media($m), null],
            'audioMessage' => [MessageType::Audio, null, ['seconds' => $m['seconds'] ?? null, 'ptt' => (bool) ($m['ptt'] ?? false)], $media($m), null],
            'documentMessage' => [MessageType::Document, $text($m['caption'] ?? null), [], $media($m, is_string($m['fileName'] ?? null) ? $m['fileName'] : ($m['title'] ?? null)), null],
            'stickerMessage' => [MessageType::Sticker, null, ['animated' => (bool) ($m['isAnimated'] ?? false)], $media($m), null],
            'locationMessage', 'liveLocationMessage' => [MessageType::Location, $text(trim(($m['name'] ?? '').' '.($m['address'] ?? ''))), [
                'latitude' => $m['degreesLatitude'] ?? null,
                'longitude' => $m['degreesLongitude'] ?? null,
                'name' => $m['name'] ?? null,
                'address' => $m['address'] ?? null,
                'live' => $messageType === 'liveLocationMessage',
            ], [], null],
            'contactMessage' => [MessageType::Contact, $text($m['displayName'] ?? null), ['contacts' => [$this->vcard($m)]], [], null],
            'contactsArrayMessage' => [MessageType::Contact, $text($m['displayName'] ?? null), [
                'contacts' => array_map(fn ($c) => $this->vcard(is_array($c) ? $c : []), is_array($m['contacts'] ?? null) ? $m['contacts'] : []),
            ], [], null],
            'reactionMessage' => [MessageType::Reaction, is_string($m['text'] ?? null) ? $m['text'] : '', [], [], is_string($m['key']['id'] ?? null) ? $m['key']['id'] : null],
            default => [MessageType::Unsupported, null, ['original_type' => $messageType], [], null],
        };
    }

    /**
     * @param  array<string, mixed>  $contact
     * @return array{name: ?string, vcard: ?string, phones: list<string>}
     */
    private function vcard(array $contact): array
    {
        $vcard = is_string($contact['vcard'] ?? null) ? $contact['vcard'] : null;
        preg_match_all('/TEL[^:]*:([+\d\s()-]+)/i', (string) $vcard, $matches);

        return [
            'name' => is_string($contact['displayName'] ?? null) ? $contact['displayName'] : null,
            'vcard' => $vcard,
            'phones' => array_map(trim(...), $matches[1]),
        ];
    }

    private function timestamp(mixed $value): CarbonImmutable
    {
        if (is_array($value)) {
            $value = $value['low'] ?? null;
        }

        return is_numeric($value) && (int) $value > 0
            ? CarbonImmutable::createFromTimestamp((int) $value)
            : CarbonImmutable::now();
    }
}
