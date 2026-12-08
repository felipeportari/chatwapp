<?php

namespace App\Http\Middleware;

use App\Tenancy\TenantContext;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Company panel guard: closes any tenant-scope crossing before company code
 * runs. A crossing opened by the platform panel on a Livewire update lasts
 * until the request ends, and one update request may carry components of
 * several pages; this keeps company components scoped no matter what came
 * before them in the same request.
 */
class ForbidCrossTenantAccess
{
    public function __construct(private readonly TenantContext $context) {}

    public function handle(Request $request, Closure $next): Response
    {
        $this->context->closeCrossTenant();

        return $next($request);
    }
}
