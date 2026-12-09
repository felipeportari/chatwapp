<?php

namespace App\Http\Controllers\Webhooks;

use App\Http\Controllers\Controller;
use App\Jobs\ProcessWebhookEvent;
use App\Models\WebhookEvent;
use App\Services\Evolution\WebhookInstanceResolver;
use App\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Log;

/**
 * POST /webhooks/evolution/{token}
 *
 * Stores the raw event and queues processing; never does business work inline.
 */
class EvolutionWebhookController extends Controller
{
    public function __invoke(Request $request, string $token, WebhookInstanceResolver $resolver, TenantContext $context): JsonResponse
    {
        $instance = $resolver->resolve($token);

        if (! $instance) {
            return response()->json(['error' => 'not_found'], 404);
        }

        $payload = $request->json()->all();
        $event = is_string($payload['event'] ?? null) ? WebhookEvent::normalizeName($payload['event']) : '';
        $payloadInstance = $payload['instance'] ?? null;

        // The name in the payload is only cross-checked, never used to resolve anything.
        if ($payloadInstance !== $instance->evolution_name || $event === '') {
            Log::warning('Evolution webhook rejected: payload does not match the token\'s instance.', [
                'instance_id' => $instance->id,
                'tenant_id' => $instance->tenant_id,
                'payload_instance' => is_scalar($payloadInstance) ? (string) $payloadInstance : gettype($payloadInstance),
                'event' => $event,
            ]);

            return response()->json(['error' => 'instance_mismatch'], 422);
        }

        if ($instance->trashed()) {
            return response()->json(['ok' => true, 'ignored' => 'deleted']);
        }

        $stored = $context->run($instance->tenant_id, fn () => WebhookEvent::create([
            'instance_id' => $instance->id,
            'event' => $event,
            // Never persist secrets: the envelope's apikey is the instance token, and
            // `destination` echoes the webhook URL with the webhook token in it.
            'payload' => Arr::except($payload, ['apikey', 'destination']),
        ]));

        ProcessWebhookEvent::dispatch($instance->tenant_id, $stored->id);

        return response()->json(['ok' => true]);
    }
}
