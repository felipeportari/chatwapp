<?php

namespace App\Jobs\Middleware;

use App\Tenancy\TenantAware;
use App\Tenancy\TenantContext;
use Closure;

/**
 * Sets the tenant context for the duration of one job and always restores it,
 * so nothing leaks into the next job handled by the same worker.
 */
class ScopeToTenant
{
    public function handle(TenantAware $job, Closure $next): mixed
    {
        return app(TenantContext::class)->run($job->tenantId(), fn () => $next($job));
    }
}
