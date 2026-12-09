<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

class TrackUserActivity
{
    public const THROTTLE_MINUTES = 2;

    /**
     * Record lightweight, cache-throttled last_seen_at activity for authenticated users.
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user !== null) {
            try {
                if (Cache::add("user:last_seen:{$user->id}", 1, now()->addMinutes(self::THROTTLE_MINUTES))) {
                    $now = now();
                    DB::table('users')
                        ->where('id', $user->id)
                        ->update(['last_seen_at' => $now]);

                    $user->last_seen_at = $now;
                }
            } catch (\Throwable $e) {
                // Transient cache or DB hiccups must never interrupt an API request.
            }
        }

        return $next($request);
    }
}
