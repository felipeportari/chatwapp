<?php

namespace App\Webhooks;

use App\Models\Instance;
use App\Models\WebhookEvent;

/**
 * Processes one normalized Evolution event. Runs inside the tenant context of
 * the instance; must be idempotent (events repeat and arrive out of order).
 */
interface WebhookHandler
{
    public function handle(WebhookEvent $event, Instance $instance): void;
}
