<?php

namespace App\Tenancy;

use App\Http\Middleware\ForbidCrossTenantAccess;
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

    /**
     * Opens the crossing until the request ends, without a closure to wrap.
     *
     * Only for the platform panel middleware on Livewire update requests:
     * Livewire runs a panel's persistent middleware through a pipeline that
     * does nothing and handles the component afterwards, so a crossing opened
     * by run() around $next() would already be closed. The company panel
     * closes it again ({@see ForbidCrossTenantAccess}),
     * and the context is a scoped binding that does not outlive the request.
     */
    public static function openForRestOfRequest(): void
    {
        app(TenantContext::class)->openCrossTenant();
    }
}
