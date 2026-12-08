<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Filament\Support\Facades\FilamentTimezone;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Timestamps are stored in UTC; dates are displayed in the company's timezone.
 */
class ApplyTenantTimezone
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = Auth::guard('web')->user();

        if ($user instanceof User) {
            FilamentTimezone::set($user->tenant->timezone);
        }

        return $next($request);
    }
}
