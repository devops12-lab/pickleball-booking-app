<?php

namespace App\Http\Controllers\Api\V1\Compat;

use App\Http\Controllers\Controller;
use App\Http\Traits\ApiResponse;
use App\Models\ClubMember;
use App\Support\Compat\CommunityView;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * `GET /player/clubs` — the clubs a player belongs to or asked to join.
 *
 * Each entry pairs the club's public listing with the player's own membership
 * and whether they can host sessions for it. A banned member is left out, the
 * same as a rejected membership in the SPA.
 */
class PlayerClubController extends Controller
{
    use ApiResponse;

    public function index(Request $request): JsonResponse
    {
        $userId = (int) $request->user()->id;

        $memberships = ClubMember::query()
            ->with(['club.homeVenue', 'plan', 'payments'])
            ->where('user_id', $userId)
            ->where('status', '!=', 'banned')
            ->get();

        $clubs = $memberships
            ->filter(fn (ClubMember $membership): bool => $membership->club !== null)
            ->map(function (ClubMember $membership) use ($userId): array {
                $club = $membership->club;

                // A club still waiting for review is runnable by its owner and admins, so
                // it stays in their organizer lists; only hosting waits for approval.
                $canManage = CommunityView::canManageCommunity($club, $userId);

                return [
                    'club' => CommunityView::communityListing($club),
                    'membership' => CommunityView::memberSummary($membership),
                    'can_manage' => $canManage,
                    'can_host' => $membership->status === 'active'
                        && ($club->status ?: 'active') === 'active'
                        && $canManage,
                ];
            })
            ->values()
            ->all();

        return $this->successResponse(data: $clubs);
    }

    /**
     * `GET /organizer/clubs` — clubs the authenticated organizer owns or administers.
     */
    public function organizerIndex(Request $request): JsonResponse
    {
        $userId = (int) $request->user()->id;

        $memberships = ClubMember::query()
            ->with(['club.homeVenue', 'plan', 'payments'])
            ->where('user_id', $userId)
            ->where('status', '!=', 'banned')
            ->get();

        $clubs = $memberships
            ->filter(function (ClubMember $membership) use ($userId): bool {
                return $membership->club !== null
                    && CommunityView::canManageCommunity($membership->club, $userId);
            })
            ->map(function (ClubMember $membership): array {
                $club = $membership->club;

                return [
                    'club' => CommunityView::communityListing($club),
                    'membership' => CommunityView::memberSummary($membership),
                    'can_manage' => true,
                    'can_host' => $membership->status === 'active'
                        && ($club->status ?: 'active') === 'active',
                ];
            })
            ->values()
            ->all();

        return $this->successResponse(data: $clubs);
    }
}
