<?php

namespace App\Services\Inbound;

use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Message;
use App\Support\Jid;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Finds or creates the contact for a WhatsApp identity, inside the current tenant.
 *
 * The identity is the JID returned by WhatsApp. A person may show up by phone JID,
 * by @lid, or both; the two identifiers are stored on the same row and never
 * produce a second contact for the same person in the same tenant. When a
 * lid-only contact later turns out to be an existing phone contact, they merge.
 */
class ContactResolver
{
    public function resolve(?string $phoneJid, ?string $lid, ?string $pushName = null): Contact
    {
        $phoneJid = Jid::normalize($phoneJid);
        $lid = Jid::normalize($lid);

        // One lock per tenant: identity resolution is short and must be serialized,
        // because the same person can arrive under two different keys at once.
        $tenantId = app(TenantContext::class)->idOrFail();

        return Cache::lock("tenant:{$tenantId}:lock:contacts", 15)->block(15, function () use ($phoneJid, $lid, $pushName) {
            return DB::transaction(function () use ($phoneJid, $lid, $pushName) {
                $byJid = $phoneJid ? Contact::query()->where('jid', $phoneJid)->first() : null;
                $byLid = $lid ? Contact::query()->where('lid', $lid)->first() : null;

                if ($byJid && $byLid && $byJid->isNot($byLid)) {
                    $this->merge(keep: $byJid, remove: $byLid);
                    $byLid = null;
                }

                $contact = $byJid ?? $byLid ?? new Contact;

                if ($phoneJid && ! $contact->jid) {
                    $contact->jid = $phoneJid;
                    $contact->phone = Jid::phoneDigits($phoneJid);
                }

                if ($lid && ! $contact->lid) {
                    $contact->lid = $lid;
                }

                if ($pushName) {
                    $contact->push_name = $pushName;
                }

                $contact->save();

                return $contact;
            });
        });
    }

    /**
     * Moves everything from a duplicate (lid-only) contact into the phone contact.
     */
    private function merge(Contact $keep, Contact $remove): void
    {
        foreach (Conversation::query()->where('contact_id', $remove->id)->get() as $conversation) {
            $clash = $conversation->isClosed() ? null : Conversation::query()
                ->where('contact_id', $keep->id)
                ->where('instance_id', $conversation->instance_id)
                ->where('status', '!=', 'closed')
                ->first();

            if ($clash) {
                // Both had an active conversation on the same number: fold the messages into the kept one.
                Message::query()->where('conversation_id', $conversation->id)->update(['conversation_id' => $clash->id, 'contact_id' => $keep->id]);
                $clash->unread_count += $conversation->unread_count;

                if ($conversation->last_message_at && (! $clash->last_message_at || $conversation->last_message_at->gt($clash->last_message_at))) {
                    $clash->last_message_at = $conversation->last_message_at;
                    $clash->last_message_preview = $conversation->last_message_preview;
                }

                $clash->save();
                $conversation->delete();

                continue;
            }

            $conversation->forceFill(['contact_id' => $keep->id])->save();
        }

        Message::query()->where('contact_id', $remove->id)->update(['contact_id' => $keep->id]);

        $keep->lid ??= $remove->lid;
        $keep->push_name ??= $remove->push_name;
        $keep->phonebook_name ??= $remove->phonebook_name;
        $keep->avatar_url ??= $remove->avatar_url;
        $keep->notes = trim(implode("\n", array_filter([$keep->notes, $remove->notes]))) ?: null;

        $remove->delete();
    }
}
