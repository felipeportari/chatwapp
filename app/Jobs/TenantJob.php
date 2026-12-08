<?php

namespace App\Jobs;

use App\Jobs\Middleware\ScopeToTenant;
use App\Tenancy\TenantAware;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Base class for queued work done on behalf of one tenant.
 */
abstract class TenantJob implements ShouldQueue, TenantAware
{
    use Queueable;

    public function __construct(public readonly int $tenantId) {}

    public function tenantId(): int
    {
        return $this->tenantId;
    }

    /**
     * @return array<int, object>
     */
    public function middleware(): array
    {
        return [new ScopeToTenant];
    }
}
