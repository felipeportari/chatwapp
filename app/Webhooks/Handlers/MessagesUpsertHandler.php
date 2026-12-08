<?php

namespace App\Webhooks\Handlers;

use App\Models\Instance;
use App\Models\WebhookEvent;
use App\Services\Inbound\MessageIngestor;
use App\Webhooks\WebhookHandler;

/**
 * messages.upsert (received, or typed on the phone with fromMe) and
 * send.message (echo of what we sent through the API). Same payload shape.
 */
class MessagesUpsertHandler implements WebhookHandler
{
    public function __construct(private readonly MessageIngestor $ingestor) {}

    public function handle(WebhookEvent $event, Instance $instance): void
    {
        foreach (self::items($event->data()) as $raw) {
            $this->ingestor->ingest($instance, $raw);
        }
    }

    /**
     * Evolution v2.3.8 sends one object per event; older versions sent lists.
     *
     * @param  array<mixed>  $data
     * @return list<array<string, mixed>>
     */
    public static function items(array $data): array
    {
        if ($data === []) {
            return [];
        }

        if (array_is_list($data)) {
            return array_values(array_filter($data, 'is_array'));
        }

        if (isset($data['messages']) && is_array($data['messages'])) {
            return array_values(array_filter($data['messages'], 'is_array'));
        }

        return [$data];
    }
}
