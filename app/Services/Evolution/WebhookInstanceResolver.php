<?php

namespace App\Services\Evolution;

use App\Models\Instance;
use App\Tenancy\CrossTenant;

/**
 * Finds the instance (and therefore the tenant) a webhook belongs to.
 *
 * The random per-instance token in the URL is the only thing that identifies
 * the instance; the instance name inside the payload is merely cross-checked.
 * This is one of the allowed users of the CrossTenant bypass: at this point no
 * tenant is known yet. Only the sha256 of the token is stored and compared.
 */
class WebhookInstanceResolver
{
    public function resolve(string $token): ?Instance
    {
        if (strlen($token) < 32 || strlen($token) > 128) {
            return null;
        }

        return CrossTenant::run(fn () => Instance::query()
            ->where('webhook_token_hash', Instance::hashWebhookToken($token))
            ->first());
    }
}
