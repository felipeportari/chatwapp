<?php

namespace App\Webhooks\Handlers;

use App\Events\MessageUpdated;
use App\Models\Instance;
use App\Models\Message;
use App\Models\WebhookEvent;
use App\Webhooks\WebhookHandler;

/**
 * data: {id, remoteJid, fromMe, status: 'DELETED'} (message revoked for everyone).
 * The content is kept for the agents; the bubble shows it was deleted.
 */
class MessagesDeleteHandler implements WebhookHandler
{
    public function handle(WebhookEvent $event, Instance $instance): void
    {
        foreach (MessagesUpsertHandler::items($event->data()) as $item) {
            $waId = $item['id'] ?? ($item['key']['id'] ?? ($item['keyId'] ?? null));

            if (! is_string($waId)) {
                continue;
            }

            $message = Message::query()->where('instance_id', $instance->id)->where('wa_message_id', $waId)->first();

            if ($message && ! $message->revoked_at) {
                $message->forceFill(['revoked_at' => now()])->save();
                event(MessageUpdated::from($message, 'revoked'));
            }
        }
    }
}
