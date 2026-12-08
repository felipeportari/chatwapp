<?php

namespace App\Jobs;

use App\Models\WebhookEvent;
use App\Webhooks\WebhookEventRouter;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Processes one stored webhook inside its tenant's context. Idempotent: an
 * event already processed is skipped; handlers tolerate duplicates.
 */
class ProcessWebhookEvent extends TenantJob
{
    public int $tries = 5;

    /** @var list<int> */
    public array $backoff = [5, 15, 60, 120];

    public function __construct(int $tenantId, public readonly int $webhookEventId)
    {
        parent::__construct($tenantId);
        $this->onQueue('webhooks');
    }

    public function handle(WebhookEventRouter $router): void
    {
        $event = WebhookEvent::query()->find($this->webhookEventId);

        if (! $event || $event->processed_at !== null) {
            return;
        }

        $instance = $event->instance;
        $handler = $router->handlerFor($event->event);

        if (! $instance->trashed() && $handler) {
            try {
                $handler->handle($event, $instance);
            } catch (Throwable $e) {
                $event->forceFill(['attempts' => $event->attempts + 1, 'error' => mb_substr($e->getMessage(), 0, 2000)])->save();

                throw $e;
            }
        }

        $event->forceFill(['processed_at' => now(), 'attempts' => $event->attempts + 1, 'error' => null])->save();
    }

    public function failed(Throwable $e): void
    {
        Log::error('Webhook event processing failed.', ['tenant_id' => $this->tenantId, 'webhook_event_id' => $this->webhookEventId, 'error' => $e->getMessage()]);
    }
}
