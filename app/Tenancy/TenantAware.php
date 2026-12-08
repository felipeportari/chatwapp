<?php

namespace App\Tenancy;

use App\Jobs\Middleware\ScopeToTenant;

/**
 * Implemented by every queued job that acts for a tenant. The job carries the
 * tenant id and {@see ScopeToTenant} sets the context.
 */
interface TenantAware
{
    public function tenantId(): int;
}
