<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureBracketsEnabled
{
    /**
     * Block bracket & public sharing endpoints when the production kill switch is off.
     *
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        if (! config('brackets.enabled', false)) {
            return response()->json([
                'success' => false,
                'message' => 'Bracket management and public sharing are currently disabled.',
                'errors' => [
                    'code' => ['brackets_disabled'],
                ],
            ], Response::HTTP_SERVICE_UNAVAILABLE);
        }

        return $next($request);
    }
}
