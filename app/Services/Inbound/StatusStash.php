<?php

namespace App\Services\Inbound;

use App\Enums\MessageStatus;
use App\Models\Message;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\Cache;

/**
 * Webhooks arrive out of order: a status update (messages.update) can come
 * before we know the message (before the send response or the upsert). The best
 * status seen is parked here for a while and applied when the message appears.
 */
class StatusStash
{
    private const TTL_SECONDS = 900;

    public function __construct(private readonly TenantContext $context) {}

    public function remember(int $instanceId, string $waId, MessageStatus $status): void
    {
        $key = $this->key($instanceId, $waId);
        $current = MessageStatus::tryFrom((string) Cache::get($key));

        Cache::put($key, ($current ?? MessageStatus::Pending)->advance($status)->value, self::TTL_SECONDS);
    }

    /**
     * Applies (and forgets) a parked status. Does not save the message.
     */
    public function applyTo(Message $message, ?int $instanceId = null): void
    {
        if (! $message->wa_message_id) {
            return;
        }

        $key = $this->key($instanceId ?? $message->instance_id, $message->wa_message_id);
        $parked = MessageStatus::tryFrom((string) Cache::pull($key));

        if ($parked) {
            $message->advanceStatus($parked);
        }
    }

    private function key(int $instanceId, string $waId): string
    {
        return 'tenant:'.$this->context->idOrFail().":instance:{$instanceId}:status:".sha1($waId);
    }
}
