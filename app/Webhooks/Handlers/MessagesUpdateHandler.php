<?php

namespace App\Webhooks\Handlers;

use App\Enums\MessageStatus;
use App\Events\MessageUpdated;
use App\Models\Instance;
use App\Models\Message;
use App\Models\WebhookEvent;
use App\Services\Inbound\ContactResolver;
use App\Services\Inbound\StatusStash;
use App\Support\Jid;
use App\Webhooks\WebhookHandler;

/**
 * data: {keyId, remoteJid, fromMe, status: SERVER_ACK|DELIVERY_ACK|READ|PLAYED|ERROR, instanceId, messageId?}
 *
 * On a paired number the chat comes as the contact's @lid here, even when the
 * message itself went to (or came from) the phone JID.
 */
class MessagesUpdateHandler implements WebhookHandler
{
    public function __construct(
        private readonly StatusStash $stash,
        private readonly ContactResolver $contacts,
    ) {}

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

            $this->learnLid($message, $update['remoteJid'] ?? ($update['key']['remoteJid'] ?? null));

            if ($message->advanceStatus($status)) {
                $message->save();
                event(MessageUpdated::from($message, 'status'));
            }
        }
    }

    /**
     * Remembers the @lid of a phone contact, so a later lid-only message finds
     * this contact instead of creating a second one. Same rules as ingestion:
     * a lid-only duplicate of this company is merged into the phone contact.
     */
    private function learnLid(Message $message, mixed $remoteJid): void
    {
        $lid = is_string($remoteJid) ? Jid::normalize($remoteJid) : null;

        if ($lid === null || ! Jid::isLid($lid)) {
            return;
        }

        $contact = $message->contact;

        if ($contact->jid && $contact->lid !== $lid) {
            $this->contacts->resolve($contact->jid, $lid);
        }
    }
}
