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
 * Only touches contacts that already exist: contacts are created by
 * conversations, not by the phone's address book sync (pairing sends all of
 * it, groups included). Refreshes the photo and learns the name saved in the
 * connected phone's address book.
 *
 * The pushName here is not reliably the address-book name: Evolution sends
 * `contact.name || verifiedName || digits`, and on other paths the contact's
 * own profile name. The payload does not say which, so only a name that differs
 * from the profile name we already know, and is not just digits, is taken as
 * the address-book name.
 */
class ContactsHandler implements WebhookHandler
{
    public function handle(WebhookEvent $event, Instance $instance): void
    {
        $items = [];

        foreach (MessagesUpsertHandler::items($event->data()) as $item) {
            $jid = Jid::normalize(is_string($item['remoteJid'] ?? null) ? $item['remoteJid'] : ($item['id'] ?? null));

            if ($jid !== null && ! Jid::isIgnored($jid) && (Jid::isPhone($jid) || Jid::isLid($jid))) {
                $items[$jid] = $item;
            }
        }

        if ($items === []) {
            return;
        }

        // One query for the whole batch (pairing sends hundreds of entries).
        $jids = array_keys($items);
        $contacts = Contact::query()
            ->where(fn ($query) => $query->whereIn('jid', $jids)->orWhereIn('lid', $jids))
            ->get();

        foreach ($contacts as $contact) {
            $item = ($contact->jid !== null ? $items[$contact->jid] ?? null : null)
                ?? ($contact->lid !== null ? $items[$contact->lid] ?? null : null);

            if ($item === null) {
                continue;
            }

            $avatar = $item['profilePicUrl'] ?? ($item['imgUrl'] ?? null);

            if (is_string($avatar) && str_starts_with($avatar, 'https://')) {
                $contact->avatar_url = $avatar;
            }

            $phonebookName = self::phonebookName($item['pushName'] ?? null, $contact);

            if ($phonebookName !== null) {
                $contact->phonebook_name = $phonebookName;
            }

            if ($contact->isDirty()) {
                $contact->save();
            }
        }
    }

    /**
     * The address-book name in a contact event, or null when the name is
     * missing, only digits, or just the contact's own profile name. Until the
     * profile name is known (first message) nothing can be told apart.
     */
    public static function phonebookName(mixed $value, Contact $contact): ?string
    {
        if (! is_string($value) || $contact->push_name === null) {
            return null;
        }

        $name = mb_substr(trim((string) preg_replace('/\s+/u', ' ', $value)), 0, 255);

        if ($name === '' || preg_match('/^[-+0-9(). ]+$/', $name) === 1) {
            return null;
        }

        return mb_strtolower($name) === mb_strtolower(trim($contact->push_name)) ? null : $name;
    }
}
