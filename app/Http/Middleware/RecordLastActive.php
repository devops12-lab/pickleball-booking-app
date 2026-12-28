<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Notes when a signed-in person last used CourtFlex, for the Admin's user
 * lists. It writes at most once every few minutes per person, and never
 * fails the request it rides on.
 */
class RecordLastActive
{
    /** Minutes between writes for the same person. */
    public const EVERY_MINUTES = 5;

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        try {
            $user = $request->user();

            if ($user !== null && Cache::add('last-active:'.$user->getAuthIdentifier(), true, now()->addMinutes(self::EVERY_MINUTES))) {
                // Straight to the table: no model events, and updated_at stays as it was.
                DB::table('users')->where('id', $user->getAuthIdentifier())->update(['last_active_at' => now()]);
            }
        } catch (Throwable) {
            // Activity is a convenience; a cache or database hiccup must not break the request.
        }

        return $response;
    }
}
