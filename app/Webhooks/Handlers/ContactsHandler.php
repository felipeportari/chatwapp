<?php

namespace App\Webhooks\Handlers;

use App\Models\Contact;
use App\Models\Instance;
use App\Models\WebhookEvent;
use App\Support\Jid;
use App\Webhooks\WebhookHandler;

/**
 * contacts.upsert / contacts.update: a list of {remoteJid, pushName, profilePicUrl, instanceId}.
 *
 * Only refreshes the photo of contacts that already exist: contacts are created
 * by conversations, not by the phone's address book sync (pairing sends all of
 * it, groups included). The pushName here is not the profile name: Evolution
 * fills it with the address-book name, the verified business name or just the
 * number's digits, so the profile name keeps coming from messages.
 */
class ContactsHandler implements WebhookHandler
{
    public function handle(WebhookEvent $event, Instance $instance): void
    {
        foreach (MessagesUpsertHandler::items($event->data()) as $item) {
            $avatar = $item['profilePicUrl'] ?? ($item['imgUrl'] ?? null);

            if (! is_string($avatar) || ! str_starts_with($avatar, 'https://')) {
                continue;
            }

            $jid = Jid::normalize(is_string($item['remoteJid'] ?? null) ? $item['remoteJid'] : ($item['id'] ?? null));

            if ($jid === null || Jid::isIgnored($jid) || (! Jid::isPhone($jid) && ! Jid::isLid($jid))) {
                continue;
            }

            $contact = Contact::query()->where(Jid::isPhone($jid) ? 'jid' : 'lid', $jid)->first();

            if ($contact && $contact->avatar_url !== $avatar) {
                $contact->forceFill(['avatar_url' => $avatar])->save();
            }
        }
    }
}
