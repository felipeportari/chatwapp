<?php

namespace App\Webhooks\Handlers;

use App\Enums\InstanceStatus;
use App\Models\Instance;
use App\Models\WebhookEvent;
use App\Services\Instances\InstanceManager;
use App\Webhooks\WebhookHandler;

/**
 * data: {qrcode: {instance, pairingCode, code, base64}}
 *   or {message: 'QR code limit reached...', statusCode} when pairing gave up.
 */
class QrCodeUpdatedHandler implements WebhookHandler
{
    public function __construct(private readonly InstanceManager $instances) {}

    public function handle(WebhookEvent $event, Instance $instance): void
    {
        $data = $event->data();
        $base64 = $data['qrcode']['base64'] ?? null;

        if (is_string($base64) && $base64 !== '') {
            $this->instances->storeQrCode($instance, $base64);

            if ($instance->status === InstanceStatus::Disconnected) {
                $instance->update(['status' => InstanceStatus::Connecting]);
            }

            return;
        }

        if (isset($data['message'])) {
            $instance->update([
                'status' => InstanceStatus::Disconnected,
                'last_error' => 'O QR Code expirou sem leitura. Clique em conectar para gerar outro.',
            ]);
        }
    }
}
