<?php

namespace App\Http\Middleware;

use App\Models\OpenPlaySession;
use App\Services\Sync\OfflineHoldService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * While one device runs a session offline, only that device may change its queue,
 * matches, courts and lifecycle, online too. Otherwise a second device could plan
 * matches the offline one can't see. Front-desk check-in and check-out stay open.
 * Changes replayed by sync were already checked when they arrived.
 */
class EnsureOfflineHold
{
    public function __construct(private readonly OfflineHoldService $holds) {}

    public function handle(Request $request, Closure $next): Response
    {
        $session = $request->route('session');

        if (! $session instanceof OpenPlaySession || $request->attributes->get('sync_replay') === true) {
            return $next($request);
        }

        $hold = $this->holds->heldElsewhere(OfflineHoldService::typeOf($session), (int) $session->id, (string) $request->header('X-Device-Id', ''));

        if ($hold === null) {
            return $next($request);
        }

        $who = OfflineHoldService::view($hold);

        return response()->json([
            'success' => false,
            'message' => "{$who['user_name']} runs this session offline on ".($who['device_label'] ?? 'another device').'. Choose "Run it on this device instead" on the session page to change it here.',
            'errors' => ['hold' => [$who]],
        ], Response::HTTP_CONFLICT);
    }
}
