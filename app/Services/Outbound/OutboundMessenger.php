<?php

namespace App\Services\Outbound;

use App\Enums\MessageDirection;
use App\Enums\MessageStatus;
use App\Enums\MessageType;
use App\Events\ConversationUpdated;
use App\Events\MessageUpdated;
use App\Jobs\SendMessage;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\Setting;
use App\Models\User;
use App\Services\Media\MediaStorage;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * Queues messages typed by an agent. The message is stored as pending right
 * away (so it shows instantly) and the SendMessage job talks to Evolution.
 */
class OutboundMessenger
{
    /** WhatsApp media limit; also keeps the base64 request to Evolution reasonable. */
    public const MAX_FILE_KB = 16 * 1024;

    public function __construct(private readonly MediaStorage $storage) {}

    public function sendText(Conversation $conversation, User $user, string $text, ?Message $quoted = null): Message
    {
        $text = trim($text);

        if ($text === '') {
            throw new OutboundMessageException('Digite uma mensagem.');
        }

        $this->authorize($conversation, $user);

        return $this->queue($conversation, $user, [
            'type' => MessageType::Text,
            'body' => $this->sign($user, $text),
        ], $quoted);
    }

    /**
     * Image, video, document or audio file. A caption sent with an audio goes as a separate text.
     *
     * @return list<Message>
     */
    public function sendFile(Conversation $conversation, User $user, UploadedFile $file, ?string $caption = null, ?Message $quoted = null): array
    {
        $this->authorize($conversation, $user);

        $mime = $file->getMimeType() ?: 'application/octet-stream';
        // Same container; WhatsApp only plays videos sent as video/mp4.
        $mime = $mime === 'application/mp4' ? 'video/mp4' : $mime;
        $type = self::typeFor($mime);
        $name = mb_substr($file->getClientOriginalName() ?: 'arquivo', 0, 200);
        $contents = $file->get();

        if ($contents === false || $contents === '') {
            throw new OutboundMessageException('O arquivo está vazio.');
        }

        if (strlen($contents) > self::MAX_FILE_KB * 1024) {
            throw new OutboundMessageException('O arquivo passa do limite de 16 MB.');
        }

        $caption = trim((string) $caption);
        $sent = [$this->queue($conversation, $user, [
            'type' => $type,
            'body' => $type !== MessageType::Audio && $caption !== '' ? $this->sign($user, $caption) : null,
            'media_status' => Message::MEDIA_READY,
            'media_path' => $this->storage->store($conversation->tenant_id, $contents, $mime, $name),
            'media_mime' => $mime,
            'media_name' => $name,
            'media_size' => strlen($contents),
        ], $quoted)];

        if ($type === MessageType::Audio && $caption !== '') {
            $sent[] = $this->queue($conversation, $user, ['type' => MessageType::Text, 'body' => $this->sign($user, $caption)], null);
        }

        return $sent;
    }

    /**
     * Sends a failed message again (only if WhatsApp never confirmed it).
     */
    public function retry(Message $message, User $user): Message
    {
        Gate::forUser($user)->authorize('retry', $message);

        $message->forceFill(['status' => MessageStatus::Pending, 'error' => null])->save();
        SendMessage::dispatch($message->tenant_id, $message->id);
        event(MessageUpdated::from($message, 'status'));

        return $message;
    }

    public static function typeFor(string $mime): MessageType
    {
        return match (true) {
            in_array($mime, ['image/jpeg', 'image/png', 'image/webp', 'image/gif'], true) => MessageType::Image,
            in_array($mime, ['video/mp4', 'video/3gpp'], true) => MessageType::Video,
            str_starts_with($mime, 'audio/') => MessageType::Audio,
            default => MessageType::Document,
        };
    }

    private function authorize(Conversation $conversation, User $user): void
    {
        if (! Gate::forUser($user)->allows('reply', $conversation)) {
            throw new OutboundMessageException(match (true) {
                ! $user->tenant->isActive() => 'A empresa está suspensa. O envio está bloqueado.',
                $conversation->isClosed() => 'Este atendimento foi finalizado.',
                default => 'Assuma o atendimento para responder.',
            });
        }

        if ($conversation->instance->trashed()) {
            throw new OutboundMessageException('A conexão deste atendimento foi excluída.');
        }
    }

    /**
     * Greeting, away and closing messages: no agent, no signature, and they do not
     * count as the first response. Callers decide when (see AutoMessages).
     */
    public function sendAutomated(Conversation $conversation, string $text): ?Message
    {
        $text = trim($text);

        if ($text === '' || $conversation->instance->trashed()) {
            return null;
        }

        return $this->queue($conversation, null, ['type' => MessageType::Text, 'body' => $text, 'automated' => true], null);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function queue(Conversation $conversation, ?User $user, array $attributes, ?Message $quoted): Message
    {
        // A quote must point to a confirmed message of the same contact and connection.
        if ($quoted && ($quoted->contact_id !== $conversation->contact_id || $quoted->instance_id !== $conversation->instance_id || ! $quoted->wa_message_id)) {
            $quoted = null;
        }

        $message = DB::transaction(function () use ($conversation, $user, $attributes, $quoted) {
            $message = Message::create([
                ...$attributes,
                'conversation_id' => $conversation->id,
                'contact_id' => $conversation->contact_id,
                'instance_id' => $conversation->instance_id,
                'user_id' => $user?->id,
                'direction' => MessageDirection::Out,
                'status' => MessageStatus::Pending,
                'quoted_message_id' => $quoted?->id,
                'quoted_wa_message_id' => $quoted?->wa_message_id,
                'sent_at' => now(),
            ]);

            $conversation->forceFill([
                'last_message_at' => $message->sent_at,
                'last_message_preview' => mb_substr($message->preview(), 0, 200),
            ]);

            // An agent writing has seen the conversation; an automatic message has not.
            if ($user) {
                $conversation->forceFill([
                    'unread_count' => 0,
                    'first_response_at' => $conversation->first_response_at ?? $message->sent_at,
                ]);
            }

            $conversation->save();

            return $message;
        });

        SendMessage::dispatch($message->tenant_id, $message->id);

        event(MessageUpdated::from($message, 'created'));
        event(ConversationUpdated::from($conversation, 'message'));

        return $message;
    }

    private function sign(User $user, string $text): string
    {
        return Setting::current()->signature_enabled ? "*{$user->name}:*\n{$text}" : $text;
    }
}
