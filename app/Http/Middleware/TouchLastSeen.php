<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/**
 * The mobile app has no presence socket; any authenticated API call is proof the user is
 * active. Written at most once a minute, through the query builder so updated_at and model
 * observers are left alone.
 */
class TouchLastSeen
{
    public const ONLINE_WINDOW_SECONDS = 120;

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user && $user->status === 'suspended') {
            return response()->json([
                'success' => false,
                'message' => 'This account has been suspended.',
                'errors' => [],
            ], 403);
        }

        if ($user && (! $user->last_seen_at || $user->last_seen_at->lt(now()->subMinute()))) {
            $now = now();
            DB::table('users')->where('id', $user->id)->update(['last_seen_at' => $now]);
            $user->setAttribute('last_seen_at', $now);
            $user->syncOriginalAttribute('last_seen_at');
        }

        return $next($request);
    }
}
