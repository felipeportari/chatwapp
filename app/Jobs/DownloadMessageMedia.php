<?php

namespace App\Jobs;

use App\Events\MessageUpdated;
use App\Models\Message;
use App\Services\Evolution\EvolutionClient;
use App\Services\Media\MediaStorage;
use App\Tenancy\TenantContext;
use Throwable;

/**
 * Fetches a received media file through Evolution (getBase64FromMediaMessage)
 * and stores it on the private disk under tenants/{id}/media.
 */
class DownloadMessageMedia extends TenantJob
{
    public int $tries = 4;

    /** @var list<int> */
    public array $backoff = [10, 60, 300];

    public int $timeout = 120;

    public function __construct(int $tenantId, public readonly int $messageId)
    {
        parent::__construct($tenantId);
        $this->onQueue('media');
    }

    public function handle(EvolutionClient $evolution, MediaStorage $storage): void
    {
        $message = Message::query()->with('instance')->find($this->messageId);

        if (! $message || $message->media_status === Message::MEDIA_READY || ! $message->raw_payload) {
            return;
        }

        $raw = $message->raw_payload;
        $media = $evolution->getBase64FromMediaMessage($message->instance, [
            'key' => $raw['key'] ?? ['id' => $message->wa_message_id],
            'message' => $raw['message'] ?? [],
        ]);

        $contents = base64_decode(preg_replace('/^data:[^,]+,/', '', $media['base64']) ?? '', true);

        if ($contents === false || $contents === '') {
            throw new \RuntimeException('Media payload could not be decoded.');
        }

        $mime = $message->media_mime ?: (is_string($media['mimetype'] ?? null) ? $media['mimetype'] : 'application/octet-stream');
        $name = $message->media_name ?: (is_string($media['fileName'] ?? null) ? $media['fileName'] : null);

        $message->forceFill([
            'media_path' => $storage->store($message->tenant_id, $contents, $mime, $name),
            'media_mime' => $mime,
            'media_name' => $name,
            'media_size' => strlen($contents),
            'media_status' => Message::MEDIA_READY,
        ])->save();

        event(MessageUpdated::from($message, 'media'));
    }

    public function failed(Throwable $e): void
    {
        app(TenantContext::class)->run($this->tenantId, function () {
            $message = Message::query()->find($this->messageId);

            if ($message && $message->media_status !== Message::MEDIA_READY) {
                $message->forceFill(['media_status' => Message::MEDIA_FAILED])->save();
                event(MessageUpdated::from($message, 'media'));
            }
        });
    }
}
