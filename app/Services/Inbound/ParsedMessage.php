<?php

namespace App\Services\Inbound;

use App\Enums\MessageStatus;
use App\Enums\MessageType;
use Carbon\CarbonImmutable;

/**
 * A WhatsApp message as delivered by Evolution (messages.upsert / send.message),
 * reduced to what ChatWapp stores.
 */
final readonly class ParsedMessage
{
    /**
     * @param  array<string, mixed>  $metadata
     * @param  array<string, mixed>  $raw
     */
    public function __construct(
        public string $waId,
        public bool $fromMe,
        public ?string $phoneJid,
        public ?string $lid,
        public ?string $pushName,
        public MessageType $type,
        public ?string $body,
        public array $metadata,
        public ?string $mediaMime,
        public ?string $mediaName,
        public ?int $mediaSize,
        public ?string $quotedWaId,
        public ?string $reactionTargetWaId,
        public ?MessageStatus $status,
        public CarbonImmutable $timestamp,
        public array $raw,
    ) {}

    public function hasIdentity(): bool
    {
        return $this->phoneJid !== null || $this->lid !== null;
    }
}
