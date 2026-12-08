<?php

namespace App\Jobs;

use App\Enums\MessageDirection;
use App\Models\Conversation;
use App\Models\Message;
use App\Services\Evolution\EvolutionClient;
use App\Services\Evolution\Exceptions\EvolutionException;
use Illuminate\Support\Facades\Log;

/**
 * Sends read receipts to WhatsApp for the latest received messages of a
 * conversation. Best effort: failures are logged and never block the agent.
 */
class MarkConversationRead extends TenantJob
{
    public int $tries = 2;

    /** @var list<int> */
    public array $backoff = [15];

    public function __construct(int $tenantId, public readonly int $conversationId, public readonly int $count)
    {
        parent::__construct($tenantId);
        $this->onQueue('messages');
    }

    public function handle(EvolutionClient $evolution): void
    {
        $conversation = Conversation::query()->with('instance', 'contact')->find($this->conversationId);

        if (! $conversation || $conversation->instance->trashed() || ! $conversation->instance->isConnected()) {
            return;
        }

        $keys = Message::query()
            ->where('conversation_id', $conversation->id)
            ->where('direction', MessageDirection::In)
            ->whereNotNull('wa_message_id')
            ->latest('id')
            ->limit(max(1, min($this->count, 100)))
            ->get()
            ->map(fn (Message $m) => [
                'remoteJid' => (string) (data_get($m->raw_payload, 'key.remoteJid') ?: $conversation->contact->sendAddress()),
                'fromMe' => false,
                'id' => (string) $m->wa_message_id,
            ])
            ->values()
            ->all();

        try {
            $evolution->markAsRead($conversation->instance, $keys);
        } catch (EvolutionException $e) {
            Log::info('Read receipt not sent', ['conversation_id' => $conversation->id, 'error' => $e->getMessage()]);
        }
    }
}
