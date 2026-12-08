<?php

namespace App\Tenancy;

use Closure;

/**
 * The single, explicit and named point where code may read across tenants.
 *
 * Allowed callers are listed in tests/Arch/TenancyTest.php: the platform panel
 * middleware, the authentication user provider (login happens before a tenant
 * exists), the webhook token resolver, platform-wide scheduled commands and
 * platform jobs. Tenant code must never use it.
 */
final class CrossTenant
{
    /**
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    public static function run(Closure $callback): mixed
    {
        return app(TenantContext::class)->runCrossTenant($callback);
    }
}
