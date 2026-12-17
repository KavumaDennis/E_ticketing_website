<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Public /api/v1 routes (profiles, trends, postcards) still need to know who is looking when a
 * bearer token is sent. The default guard is the session one, so without this $request->user()
 * was always null there and follow state / privacy were evaluated as anonymous.
 * Unauthenticated requests stay anonymous; nothing here rejects a request.
 */
class UseSanctumGuard
{
    public function handle(Request $request, Closure $next): Response
    {
        Auth::shouldUse('sanctum');

        return $next($request);
    }
}
