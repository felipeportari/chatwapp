<?php

namespace App\Events;

use App\Models\Message;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * A message was added or changed (status, media ready, revoked). Identifiers only.
 */
class MessageUpdated implements ShouldBroadcast, ShouldDispatchAfterCommit
{
    use Dispatchable, InteractsWithSockets;

    /** Realtime is best effort: a failed push never blocks receiving or sending (the UI also polls). */
    public int $tries = 1;

    public int $timeout = 10;

    public function __construct(
        public readonly int $tenantId,
        public readonly int $conversationId,
        public readonly int $messageId,
        public readonly string $reason,
    ) {}

    public static function from(Message $message, string $reason): self
    {
        return new self($message->tenant_id, $message->conversation_id, $message->id, $reason);
    }

    /**
     * @return array<int, PrivateChannel>
     */
    public function broadcastOn(): array
    {
        return [new PrivateChannel("tenant.{$this->tenantId}.conversation.{$this->conversationId}")];
    }

    public function broadcastQueue(): string
    {
        return 'broadcasts';
    }

    public function broadcastAs(): string
    {
        return 'message.updated';
    }

    /**
     * @return array<string, mixed>
     */
    public function broadcastWith(): array
    {
        return ['message_id' => $this->messageId, 'reason' => $this->reason];
    }
}
