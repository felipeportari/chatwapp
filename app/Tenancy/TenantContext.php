<?php

namespace App\Tenancy;

use App\Models\User;
use Closure;
use Illuminate\Support\Facades\Auth;

/**
 * Holds the tenant the current unit of work (request, job, command) acts for.
 *
 * Resolution order: the tenant set explicitly (jobs, webhooks, commands),
 * then the tenant of the user authenticated on the `web` guard. With neither,
 * {@see self::idOrFail()} throws instead of falling back to "all tenants".
 *
 * Registered as a scoped binding, so the container discards it between queue
 * jobs; the job middleware and queue listeners reset it as well.
 */
final class TenantContext
{
    private ?int $tenantId = null;

    private int $crossTenantDepth = 0;

    public function set(?int $tenantId): void
    {
        $this->tenantId = $tenantId;
    }

    public function forget(): void
    {
        $this->tenantId = null;
        $this->crossTenantDepth = 0;
    }

    public function hasExplicit(): bool
    {
        return $this->tenantId !== null;
    }

    public function id(): ?int
    {
        if ($this->tenantId !== null) {
            return $this->tenantId;
        }

        $user = Auth::guard('web')->user();

        return $user instanceof User ? (int) $user->tenant_id : null;
    }

    public function idOrFail(string $for = 'model'): int
    {
        return $this->id() ?? throw MissingTenantContextException::make($for);
    }

    /**
     * Run a callback acting as the given tenant, restoring the previous state afterwards.
     *
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    public function run(int $tenantId, Closure $callback): mixed
    {
        $previousTenant = $this->tenantId;
        $previousDepth = $this->crossTenantDepth;

        $this->tenantId = $tenantId;
        // Acting as a tenant always disables a surrounding cross-tenant bypass.
        $this->crossTenantDepth = 0;

        try {
            return $callback();
        } finally {
            $this->tenantId = $previousTenant;
            $this->crossTenantDepth = $previousDepth;
        }
    }

    public function isCrossTenant(): bool
    {
        return $this->crossTenantDepth > 0;
    }

    /**
     * @internal Use {@see CrossTenant::openForRestOfRequest()}.
     */
    public function openCrossTenant(): void
    {
        $this->crossTenantDepth++;
    }

    /**
     * Ends any crossing, however it was opened. Always safe: it only narrows.
     */
    public function closeCrossTenant(): void
    {
        $this->crossTenantDepth = 0;
    }

    /**
     * @internal Use {@see CrossTenant::run()}, the single named bypass point.
     */
    public function runCrossTenant(Closure $callback): mixed
    {
        $this->crossTenantDepth++;

        try {
            return $callback();
        } finally {
            $this->crossTenantDepth = max(0, $this->crossTenantDepth - 1);
        }
    }
}
