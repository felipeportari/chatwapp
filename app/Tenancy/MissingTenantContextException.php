<?php

namespace App\Tenancy;

use RuntimeException;

/**
 * Thrown when a tenant-scoped query runs without any tenant context.
 * Failing loudly is preferable to silently returning every tenant's data.
 */
class MissingTenantContextException extends RuntimeException
{
    public static function make(string $model): self
    {
        return new self("No tenant context available while querying [{$model}].");
    }
}
