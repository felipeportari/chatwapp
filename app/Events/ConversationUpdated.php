<?php

namespace App\Events;

use App\Models\Conversation;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * Something changed in a conversation (new, new message, assigned, closed...).
 *
 * Sent on the tenant's private channel with identifiers only: clients reload
 * through the panel, which applies the visibility rules. No content leaves here.
 */
class ConversationUpdated implements ShouldBroadcast, ShouldDispatchAfterCommit
{
    use Dispatchable, InteractsWithSockets;

    /** Realtime is best effort: a failed push never blocks receiving or sending (the UI also polls). */
    public int $tries = 1;

    public int $timeout = 10;

    public function __construct(
        public readonly int $tenantId,
        public readonly int $conversationId,
        public readonly ?int $departmentId,
        public readonly ?int $userId,
        public readonly string $status,
        public readonly string $reason,
    ) {}

    public static function from(Conversation $conversation, string $reason): self
    {
        return new self(
            $conversation->tenant_id,
            $conversation->id,
            $conversation->department_id,
            $conversation->user_id,
            $conversation->status->value,
            $reason,
        );
    }

    /**
     * @return array<int, PrivateChannel>
     */
    public function broadcastOn(): array
    {
        return [new PrivateChannel("tenant.{$this->tenantId}")];
    }

    public function broadcastQueue(): string
    {
        return 'broadcasts';
    }

    public function broadcastAs(): string
    {
        return 'conversation.updated';
    }

    /**
     * @return array<string, mixed>
     */
    public function broadcastWith(): array
    {
        return [
            'conversation_id' => $this->conversationId,
            'department_id' => $this->departmentId,
            'user_id' => $this->userId,
            'status' => $this->status,
            'reason' => $this->reason,
        ];
    }
}
