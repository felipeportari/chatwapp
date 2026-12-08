<?php

namespace App\Webhooks\Handlers;

use App\Models\Instance;
use App\Models\WebhookEvent;
use App\Services\Instances\InstanceManager;
use App\Webhooks\WebhookHandler;

/**
 * data: {instance, state: open|connecting|close|refused, statusReason, wuid?, profileName?, profilePictureUrl?}
 */
class ConnectionUpdateHandler implements WebhookHandler
{
    public function __construct(private readonly InstanceManager $instances) {}

    public function handle(WebhookEvent $event, Instance $instance): void
    {
        $this->instances->applyConnectionUpdate($instance, $event->data());
    }
}
