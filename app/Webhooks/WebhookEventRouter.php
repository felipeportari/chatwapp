<?php

namespace App\Webhooks;

use App\Webhooks\Handlers\ConnectionUpdateHandler;
use App\Webhooks\Handlers\ContactsHandler;
use App\Webhooks\Handlers\MessagesDeleteHandler;
use App\Webhooks\Handlers\MessagesUpdateHandler;
use App\Webhooks\Handlers\MessagesUpsertHandler;
use App\Webhooks\Handlers\QrCodeUpdatedHandler;

/**
 * Maps normalized event names (lowercase, "_" → ".") to handlers.
 */
class WebhookEventRouter
{
    /**
     * @var array<string, class-string<WebhookHandler>>
     */
    public const HANDLERS = [
        'qrcode.updated' => QrCodeUpdatedHandler::class,
        'connection.update' => ConnectionUpdateHandler::class,
        'messages.upsert' => MessagesUpsertHandler::class,
        'send.message' => MessagesUpsertHandler::class,
        'messages.update' => MessagesUpdateHandler::class,
        'messages.delete' => MessagesDeleteHandler::class,
        'contacts.upsert' => ContactsHandler::class,
        'contacts.update' => ContactsHandler::class,
    ];

    public function handlerFor(string $event): ?WebhookHandler
    {
        $class = self::HANDLERS[$event] ?? null;

        return $class ? app($class) : null;
    }
}
