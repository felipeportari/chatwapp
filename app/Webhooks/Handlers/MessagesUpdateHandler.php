<?php

namespace App\Webhooks\Handlers;

use App\Enums\MessageStatus;
use App\Events\MessageUpdated;
use App\Models\Instance;
use App\Models\Message;
use App\Models\WebhookEvent;
use App\Services\Inbound\StatusStash;
use App\Webhooks\WebhookHandler;

/**
 * data: {keyId, remoteJid, fromMe, participant, status: SERVER_ACK|DELIVERY_ACK|READ|PLAYED|ERROR, instanceId, messageId?}
 */
class MessagesUpdateHandler implements WebhookHandler
{
    public function __construct(private readonly StatusStash $stash) {}

    public function handle(WebhookEvent $event, Instance $instance): void
    {
        foreach (MessagesUpsertHandler::items($event->data()) as $update) {
            $waId = $update['keyId'] ?? ($update['key']['id'] ?? null);
            $status = MessageStatus::fromEvolution($update['status'] ?? ($update['update']['status'] ?? null));

            if (! is_string($waId) || ! $status) {
                continue;
            }

            $message = Message::query()->where('instance_id', $instance->id)->where('wa_message_id', $waId)->first();

            if (! $message) {
                // Out of order: keep it until the message shows up.
                $this->stash->remember($instance->id, $waId, $status);

                continue;
            }

            if ($message->advanceStatus($status)) {
                $message->save();
                event(MessageUpdated::from($message, 'status'));
            }
        }
    }
}
