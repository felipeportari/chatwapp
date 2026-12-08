<?php

namespace App\Webhooks;

use App\Webhooks\Handlers\ConnectionUpdateHandler;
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
    ];

    public function handlerFor(string $event): ?WebhookHandler
    {
        $class = self::HANDLERS[$event] ?? null;

        return $class ? app($class) : null;
    }
}
