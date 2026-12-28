<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureSyncEnabled
{
    /**
     * Block sync endpoints cleanly when the production kill switch is off.
     *
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        if (! config('sync.enabled', false)) {
            return response()->json([
                'success' => false,
                'message' => 'Saving changes while offline is turned off right now.',
                'errors' => [
                    'code' => ['sync_disabled'],
                ],
            ], Response::HTTP_SERVICE_UNAVAILABLE);
        }

        return $next($request);
    }
}
