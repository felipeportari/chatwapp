<?php

namespace App\Http\Middleware;

use App\Models\PlatformAdmin;
use App\Tenancy\CrossTenant;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * The platform panel's single crossing of the tenant scope.
 * Only applied to authenticated platform admins (after Authenticate).
 */
class AllowPlatformCrossTenantAccess
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless(Auth::guard('platform')->user() instanceof PlatformAdmin, 403);

        return CrossTenant::run(fn () => $next($request));
    }
}
