<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Restricts a route to super admins. Global/system data (instrument master, etc.)
 * is admin-only; all trader surfaces remain user_id-scoped elsewhere.
 */
class EnsureSuperAdmin
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless($request->user()?->isSuperAdmin() === true, 403);

        return $next($request);
    }
}
