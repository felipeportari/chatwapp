<?php

namespace App\Webhooks\Handlers;

use App\Models\Contact;
use App\Models\Instance;
use App\Models\WebhookEvent;
use App\Support\Jid;
use App\Webhooks\WebhookHandler;

/**
 * contacts.upsert / contacts.update: {remoteJid, pushName, profilePicUrl, instanceId} (object or list).
 *
 * Only refreshes contacts that already exist: contacts are created by
 * conversations, not by the phone's address book sync.
 */
class ContactsHandler implements WebhookHandler
{
    public function handle(WebhookEvent $event, Instance $instance): void
    {
        foreach (MessagesUpsertHandler::items($event->data()) as $item) {
            $jid = Jid::normalize(is_string($item['remoteJid'] ?? null) ? $item['remoteJid'] : ($item['id'] ?? null));

            if ($jid === null || Jid::isIgnored($jid) || (! Jid::isPhone($jid) && ! Jid::isLid($jid))) {
                continue;
            }

            $contact = Contact::query()->where(Jid::isPhone($jid) ? 'jid' : 'lid', $jid)->first();

            if (! $contact) {
                continue;
            }

            $pushName = is_string($item['pushName'] ?? null) ? trim($item['pushName']) : '';
            $avatar = $item['profilePicUrl'] ?? ($item['imgUrl'] ?? null);

            if ($pushName !== '') {
                $contact->push_name = $pushName;
            }

            if (is_string($avatar) && str_starts_with($avatar, 'https://')) {
                $contact->avatar_url = $avatar;
            }

            if ($contact->isDirty()) {
                $contact->save();
            }
        }
    }
}
