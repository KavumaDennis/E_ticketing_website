<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;

class PresenceController extends Controller
{
    public function ping(Request $request)
    {
        $user = $request->user();
        if (! $user) {
            return response()->json(['ok' => false], 401);
        }

        $key = $this->key($user->id);
        Cache::put($key, now()->timestamp, now()->addMinutes(5));

        if (Schema::hasColumn('users', 'last_seen_at')) {
            $user->forceFill([
                'last_seen_at' => now(),
                'status' => 'online',
            ])->save();
        }

        return response()->json(['ok' => true]);
    }

    public function status(Request $request, User $user)
    {
        $ts = Cache::get($this->key($user->id));
        $lastSeen = $ts ? now()->setTimestamp((int) $ts) : $user->last_seen_at;
        $online = $lastSeen ? $lastSeen->gt(now()->subSeconds(45)) : false;
        $away = ! $online && $lastSeen && $lastSeen->gt(now()->subMinutes(5));

        return response()->json([
            'user_id' => $user->id,
            'online' => $online,
            'status' => $online ? 'online' : ($away ? 'away' : 'offline'),
            'last_seen_at' => $lastSeen?->toIso8601String(),
            'last_seen_human' => $lastSeen?->shortAbsoluteDiffForHumans(),
        ]);
    }

    private function key(int $userId): string
    {
        return 'presence:last_seen:' . $userId;
    }
}
