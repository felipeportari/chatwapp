<?php

namespace App\Services\Inbound;

use App\Enums\MessageDirection;
use App\Enums\MessageStatus;
use App\Enums\MessageType;
use App\Events\ConversationUpdated;
use App\Events\MessageUpdated;
use App\Jobs\DownloadMessageMedia;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Instance;
use App\Models\Message;
use App\Services\Conversations\AutoMessages;
use App\Services\Conversations\ConversationRouter;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Stores messages coming from WhatsApp: received ones (messages.upsert) and our
 * own ones echoed back (send.message, or messages.upsert with fromMe for
 * messages typed on the phone).
 *
 * Idempotent: (instance_id, wa_message_id) is unique, so repeated webhooks never
 * duplicate a message. For outgoing messages the echo can arrive before the send
 * job has stored the WhatsApp id; both paths take the same per-instance lock and
 * an echo adopts the matching pending/failed message instead of creating one.
 */
class MessageIngestor
{
    public function __construct(
        private readonly MessageParser $parser,
        private readonly ContactResolver $contacts,
        private readonly ConversationRouter $conversations,
        private readonly StatusStash $statusStash,
        private readonly AutoMessages $autoMessages,
    ) {}

    public static function outboundLockKey(Instance $instance): string
    {
        return "tenant:{$instance->tenant_id}:lock:instance:{$instance->id}:outbound";
    }

    /**
     * @param  array<string, mixed>  $raw
     */
    public function ingest(Instance $instance, array $raw): ?Message
    {
        $parsed = $this->parser->parse($raw);

        if (! $parsed || ! $parsed->hasIdentity()) {
            return null;
        }

        if ($existing = $this->findByWaId($instance, $parsed->waId)) {
            return $this->refreshExisting($existing, $parsed);
        }

        if ($parsed->fromMe) {
            return Cache::lock(self::outboundLockKey($instance), 30)
                ->block(30, fn () => $this->ingestOutbound($instance, $parsed));
        }

        return $this->ingestInbound($instance, $parsed);
    }

    private function ingestInbound(Instance $instance, ParsedMessage $parsed): Message
    {
        $contact = $this->contacts->resolve($parsed->phoneJid, $parsed->lid, $parsed->pushName);

        if ($parsed->type === MessageType::Reaction) {
            return $this->ingestReaction($instance, $contact, $parsed);
        }

        [$conversation, $created] = $this->conversations->activeOrCreate($contact, $instance);

        $message = $this->store($instance, $conversation, $contact, $parsed, MessageDirection::In);

        if ($message->wasRecentlyCreated) {
            $this->touchConversation($conversation, $message, inbound: true);
            event(ConversationUpdated::from($conversation->fresh(), $created ? 'created' : 'message'));
            $this->autoMessages->afterInbound($conversation, $message, $created);
        }

        return $message;
    }

    private function ingestOutbound(Instance $instance, ParsedMessage $parsed): Message
    {
        // Re-check inside the lock: the send job may have stored the id meanwhile.
        if ($existing = $this->findByWaId($instance, $parsed->waId)) {
            return $this->refreshExisting($existing, $parsed);
        }

        $contact = $this->contacts->resolve($parsed->phoneJid, $parsed->lid);

        if ($adopted = $this->adoptUnconfirmed($instance, $contact, $parsed)) {
            return $adopted;
        }

        if ($parsed->type === MessageType::Reaction) {
            return $this->ingestReaction($instance, $contact, $parsed);
        }

        // Sent from the phone: outgoing message without an agent.
        [$conversation, $created] = $this->conversations->activeOrCreate($contact, $instance);

        $message = $this->store($instance, $conversation, $contact, $parsed, MessageDirection::Out);

        if ($message->wasRecentlyCreated) {
            $this->touchConversation($conversation, $message, inbound: false);
            event(ConversationUpdated::from($conversation->fresh(), $created ? 'created' : 'message'));
        }

        return $message;
    }

    /**
     * A message we sent whose HTTP response has not (or never) recorded the id:
     * same instance, contact, type and text, still without wa id, recent.
     */
    private function adoptUnconfirmed(Instance $instance, Contact $contact, ParsedMessage $parsed): ?Message
    {
        $candidate = Message::query()
            ->where('instance_id', $instance->id)
            ->where('contact_id', $contact->id)
            ->where('direction', MessageDirection::Out)
            ->whereNull('wa_message_id')
            ->whereIn('status', [MessageStatus::Pending, MessageStatus::Failed])
            ->where('type', $parsed->type)
            ->where('created_at', '>=', now()->subMinutes(10))
            ->when($parsed->type === MessageType::Text, fn ($q) => $q->where('body', $parsed->body))
            ->orderBy('id')
            ->first();

        if (! $candidate) {
            return null;
        }

        $candidate->wa_message_id = $parsed->waId;
        $candidate->raw_payload = $parsed->raw;
        $candidate->advanceStatus($parsed->status && $parsed->status !== MessageStatus::Pending ? $parsed->status : MessageStatus::Sent);
        $this->statusStash->applyTo($candidate);
        $candidate->save();

        event(MessageUpdated::from($candidate, 'status'));

        return $candidate;
    }

    private function ingestReaction(Instance $instance, Contact $contact, ParsedMessage $parsed): Message
    {
        // A reaction belongs to the conversation of the message it reacts to.
        $target = $parsed->reactionTargetWaId ? $this->findByWaId($instance, $parsed->reactionTargetWaId) : null;
        $conversation = $target->conversation ?? $this->conversations->activeOrCreate($contact, $instance)[0];

        $message = $this->store($instance, $conversation, $contact, $parsed, $parsed->fromMe ? MessageDirection::Out : MessageDirection::In, [
            'quoted_message_id' => $target?->id,
            'quoted_wa_message_id' => $parsed->reactionTargetWaId,
        ]);

        if ($message->wasRecentlyCreated) {
            event(MessageUpdated::from($message, 'reaction'));
        }

        return $message;
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    private function store(Instance $instance, Conversation $conversation, Contact $contact, ParsedMessage $parsed, MessageDirection $direction, array $extra = []): Message
    {
        $quoted = $parsed->quotedWaId ? $this->findByWaId($instance, $parsed->quotedWaId) : null;

        $attributes = [
            'conversation_id' => $conversation->id,
            'contact_id' => $contact->id,
            'instance_id' => $instance->id,
            'user_id' => null,
            'direction' => $direction,
            'type' => $parsed->type,
            'body' => $parsed->body,
            'metadata' => $parsed->metadata ?: null,
            'media_status' => $parsed->type->hasMedia() ? Message::MEDIA_PENDING : null,
            'media_mime' => $parsed->mediaMime,
            'media_name' => $parsed->mediaName,
            'media_size' => $parsed->mediaSize,
            'wa_message_id' => $parsed->waId,
            'quoted_message_id' => $quoted?->id,
            'quoted_wa_message_id' => $parsed->quotedWaId,
            'status' => $direction === MessageDirection::In
                ? MessageStatus::Delivered
                : ($parsed->status && $parsed->status !== MessageStatus::Pending ? $parsed->status : MessageStatus::Sent),
            'raw_payload' => $parsed->raw,
            'sent_at' => $parsed->timestamp,
            ...$extra,
        ];

        try {
            // Savepoint: a duplicate (repeated webhook racing another worker) must not abort an outer transaction.
            $message = DB::transaction(function () use ($attributes) {
                $message = new Message($attributes);
                $this->statusStash->applyTo($message, $attributes['instance_id']);
                $message->save();

                return $message;
            });
        } catch (UniqueConstraintViolationException) {
            return $this->findByWaId($instance, $parsed->waId) ?? throw new \RuntimeException('Duplicate message vanished.');
        }

        if ($message->hasMedia()) {
            DownloadMessageMedia::dispatch($message->tenant_id, $message->id);
        }

        event(MessageUpdated::from($message, 'created'));

        return $message;
    }

    private function touchConversation(Conversation $conversation, Message $message, bool $inbound): void
    {
        $at = $message->sent_at ?? now();
        $newer = $conversation->last_message_at === null || $at->greaterThanOrEqualTo($conversation->last_message_at);

        $changes = $newer ? [
            'last_message_at' => $at,
            'last_message_preview' => mb_substr($message->preview(), 0, 200),
        ] : [];

        if ($inbound) {
            Conversation::query()->whereKey($conversation->id)->increment('unread_count', 1, $changes);

            return;
        }

        // Replying (even from the phone) means the customer has been answered.
        $changes['unread_count'] = 0;

        if ($conversation->first_response_at === null && ! $message->automated) {
            $changes['first_response_at'] = $at;
        }

        $conversation->forceFill($changes)->save();
    }

    /**
     * A repeated or late event for a message we already have: only status moves forward.
     */
    private function refreshExisting(Message $message, ParsedMessage $parsed): Message
    {
        if ($parsed->fromMe && $parsed->status && $parsed->status !== MessageStatus::Pending && $message->advanceStatus($parsed->status)) {
            $message->save();
            event(MessageUpdated::from($message, 'status'));
        }

        return $message;
    }

    private function findByWaId(Instance $instance, string $waId): ?Message
    {
        return Message::query()->where('instance_id', $instance->id)->where('wa_message_id', $waId)->first();
    }
}
