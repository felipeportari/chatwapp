<?php

namespace App\Jobs;

use App\Enums\MessageStatus;
use App\Enums\MessageType;
use App\Events\MessageUpdated;
use App\Models\Message;
use App\Models\Tenant;
use App\Services\Evolution\EvolutionClient;
use App\Services\Evolution\Exceptions\EvolutionConnectionException;
use App\Services\Evolution\Exceptions\EvolutionException;
use App\Services\Evolution\Exceptions\EvolutionNotFoundException;
use App\Services\Evolution\Exceptions\EvolutionUnauthorizedException;
use App\Services\Inbound\MessageIngestor;
use App\Services\Inbound\StatusStash;
use App\Services\Media\MediaStorage;
use App\Tenancy\TenantContext;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Delivers one pending message through Evolution and records the WhatsApp id.
 *
 * Holds the same per-instance lock as the processing of our own echoes
 * (send.message / fromMe), so an echo that arrives before the HTTP response
 * waits and then finds the message by its id instead of creating another one.
 * Never retried automatically: a timeout may already have delivered it (the
 * echo then adopts the failed message); the agent can resend on purpose.
 */
class SendMessage extends TenantJob
{
    public int $tries = 1;

    public int $timeout = 150;

    public function __construct(int $tenantId, public readonly int $messageId)
    {
        parent::__construct($tenantId);
        $this->onQueue('messages');
    }

    public function handle(EvolutionClient $evolution, StatusStash $stash): void
    {
        $message = Message::query()->with(['contact', 'instance', 'quoted'])->find($this->messageId);

        if (! $message || $message->wa_message_id || $message->status !== MessageStatus::Pending) {
            return;
        }

        if (! Tenant::query()->find($this->tenantId)?->isActive()) {
            $this->markFailed($message, 'A empresa está suspensa. O envio foi bloqueado.');

            return;
        }

        $instance = $message->instance;

        if ($instance->trashed() || ! $instance->isConnected()) {
            $this->markFailed($message, "A conexão \"{$instance->label}\" não está conectada.");

            return;
        }

        Cache::lock(MessageIngestor::outboundLockKey($instance), 180)->block(30, function () use ($message, $evolution, $stash) {
            $message->refresh();

            // The echo may have adopted it while we waited for the lock.
            if ($message->wa_message_id || $message->status !== MessageStatus::Pending) {
                return;
            }

            try {
                $response = $this->deliver($evolution, $message);
            } catch (EvolutionException $e) {
                Log::warning('Message send failed', ['message_id' => $message->id, 'status' => $e->status, 'error' => $e->getMessage()]);
                $this->markFailed($message, $this->friendlyError($e));

                return;
            }

            $waId = data_get($response, 'key.id');

            if (! is_string($waId) || $waId === '') {
                $this->markFailed($message, 'O WhatsApp não confirmou o envio. Verifique antes de reenviar.');

                return;
            }

            $message->wa_message_id = $waId;
            $message->advanceStatus(MessageStatus::Sent);
            $stash->applyTo($message);
            $this->save($message);

            event(MessageUpdated::from($message, 'status'));
        });
    }

    public function failed(Throwable $e): void
    {
        app(TenantContext::class)->run($this->tenantId, function () {
            $message = Message::query()->find($this->messageId);

            if ($message && ! $message->wa_message_id && $message->status === MessageStatus::Pending) {
                $this->markFailed($message, 'Não foi possível enviar agora. Tente reenviar.');
            }
        });
    }

    /**
     * @return array<string, mixed>
     */
    private function deliver(EvolutionClient $evolution, Message $message): array
    {
        $instance = $message->instance;
        $number = $message->contact->sendAddress();
        $quoted = $this->quoted($message, $number);

        if ($message->type === MessageType::Text) {
            return $evolution->sendText($instance, $number, (string) $message->body, $quoted);
        }

        $contents = $message->media_path ? Storage::disk(MediaStorage::DISK)->get($message->media_path) : null;

        if ($contents === null || $contents === '') {
            throw new EvolutionException('Outgoing media file is missing.');
        }

        return match ($message->type) {
            MessageType::Audio => $evolution->sendAudio($instance, $number, base64_encode($contents), $quoted),
            MessageType::Image, MessageType::Video, MessageType::Document => $evolution->sendMedia(
                $instance,
                $number,
                $message->type->value,
                base64_encode($contents),
                (string) $message->media_mime,
                $message->media_name,
                $message->body,
                $quoted,
            ),
            default => throw new EvolutionException("Unsupported outgoing type [{$message->type->value}]."),
        };
    }

    /**
     * @return array{key: array{id: string, remoteJid: string, fromMe: bool}, message: array{conversation: string}}|null
     */
    private function quoted(Message $message, string $number): ?array
    {
        $quoted = $message->quoted;

        if (! $quoted || ! $quoted->wa_message_id) {
            return null;
        }

        $remoteJid = data_get($quoted->raw_payload, 'key.remoteJid');

        return [
            'key' => [
                'id' => $quoted->wa_message_id,
                'remoteJid' => is_string($remoteJid) && $remoteJid !== '' ? $remoteJid : $number,
                'fromMe' => ! $quoted->isInbound(),
            ],
            'message' => ['conversation' => $quoted->body ?? $quoted->type->getLabel()],
        ];
    }

    private function save(Message $message): void
    {
        try {
            DB::transaction(fn () => $message->save());
        } catch (UniqueConstraintViolationException) {
            // Should not happen thanks to the lock: an echo stored our message as a
            // separate row. Keep ours (it has the agent) and drop the agentless copy.
            DB::transaction(function () use ($message) {
                Message::query()
                    ->where('instance_id', $message->instance_id)
                    ->where('wa_message_id', $message->wa_message_id)
                    ->whereKeyNot($message->id)
                    ->whereNull('user_id')
                    ->delete();
                $message->save();
            });
        }
    }

    private function markFailed(Message $message, string $error): void
    {
        if ($message->advanceStatus(MessageStatus::Failed)) {
            $message->error = $error;
            $message->save();
            event(MessageUpdated::from($message, 'status'));
        }
    }

    private function friendlyError(EvolutionException $e): string
    {
        $body = json_encode($e->response ?? []) ?: '';

        return match (true) {
            str_contains($body, '"exists":false') => 'Este número não tem WhatsApp.',
            $e instanceof EvolutionConnectionException => 'Não foi possível falar com o servidor do WhatsApp. Tente reenviar.',
            $e instanceof EvolutionUnauthorizedException, $e instanceof EvolutionNotFoundException => 'A conexão não está disponível. Verifique a página de conexões.',
            $e->getMessage() === 'Outgoing media file is missing.' => 'O arquivo desta mensagem não foi encontrado.',
            default => 'O WhatsApp recusou o envio. Tente novamente.',
        };
    }
}
