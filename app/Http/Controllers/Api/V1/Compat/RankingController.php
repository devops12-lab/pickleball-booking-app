<?php

namespace App\Http\Controllers\Api\V1\Compat;

use App\Http\Controllers\Controller;
use App\Http\Traits\ApiResponse;
use App\Support\Compat\CompetitionView;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

class RankingController extends Controller
{
    use ApiResponse;

    public function index(Request $request): JsonResponse
    {
        $type = (string) $request->query('type', 'doubles');
        $scope = (string) $request->query('scope', 'country');

        if (! in_array($type, ['singles', 'doubles'], true)) {
            return $this->errorResponse(
                message: 'The given data was invalid.',
                errors: ['type' => ['Choose singles or doubles.']],
                code: Response::HTTP_UNPROCESSABLE_ENTITY,
            );
        }

        if (! in_array($scope, CompetitionView::SCOPES, true)) {
            return $this->errorResponse(
                message: 'The given data was invalid.',
                errors: ['scope' => ['Choose barangay, city, province, country or global.']],
                code: Response::HTTP_UNPROCESSABLE_ENTITY,
            );
        }

        // The global board has no area: one list, everywhere CourtFlex plays.
        if ($scope === 'global') {
            $viewer = $request->user() ?? Auth::guard('web')->user();
            $viewerId = $viewer === null ? null : (int) $viewer->id;

            return $this->successResponse(
                data: CompetitionView::leaderboard($type, 'global', 'global', $viewerId),
            );
        }

        $viewer = $request->user() ?? Auth::guard('web')->user();
        $viewerId = $viewer === null ? null : (int) $viewer->id;
        $myAreas = $viewerId === null ? [] : CompetitionView::homeAreas($viewerId);
        $homeArea = collect($myAreas)->firstWhere('scope', $scope);
        $areaId = trim((string) $request->query('area', ''));
        $areaId = $areaId !== '' ? $areaId : ($homeArea['id'] ?? ($scope === 'country' ? 'ph' : null));

        // When a signed-in player has not set a home barangay yet, fall back to the
        // national leaderboard instead of failing with a 422 "Choose an area" error.
        if ($areaId === null && $scope !== 'country') {
            $scope = 'country';
            $areaId = 'ph';
        }

        if ($areaId === null) {
            return $this->errorResponse(
                message: 'The given data was invalid.',
                errors: ['area' => ['Choose an area.']],
                code: Response::HTTP_UNPROCESSABLE_ENTITY,
            );
        }

        if (CompetitionView::area($scope, $areaId) === null) {
            return $this->errorResponse(message: "That area doesn't exist.", code: Response::HTTP_NOT_FOUND);
        }

        return $this->successResponse(data: CompetitionView::leaderboard($type, $scope, $areaId, $viewerId));
    }

    public function areas(Request $request): JsonResponse
    {
        // `all` is the location search box: every barangay, city and province in one list.
        // `q` searches the whole PSGC tree, not just the places that already have a board.
        $scope = (string) $request->query('scope', '');

        if ($scope !== 'all' && (! in_array($scope, CompetitionView::SCOPES, true) || $scope === 'global')) {
            return $this->errorResponse(
                message: 'The given data was invalid.',
                errors: ['scope' => ['Choose barangay, city, province, country or all.']],
                code: Response::HTTP_UNPROCESSABLE_ENTITY,
            );
        }

        $query = mb_substr(trim((string) $request->query('q', '')), 0, 60);

        return $this->successResponse(data: CompetitionView::areas($scope, $query));
    }
}
