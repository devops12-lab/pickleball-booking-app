<?php

namespace App\Http\Controllers\Api\V1\Compat;

use App\Http\Controllers\Controller;
use App\Http\Traits\ApiResponse;
use App\Support\Compat\MyPaymentsView;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * `GET /me/payments?kind=&page=&per_page=` — everything the signed-in person
 * paid. An organizer finds the courts they booked for their events here.
 */
class MyPaymentController extends Controller
{
    use ApiResponse;

    public function index(Request $request): JsonResponse
    {
        $kind = trim((string) $request->query('kind', ''));
        $entries = collect(MyPaymentsView::entries((int) $request->user()->id))
            ->when($kind !== '', fn ($all) => $all->where('kind', $kind))
            ->values();
        $perPage = min(max($request->integer('per_page', 20), 1), 100);
        $lastPage = max(1, (int) ceil($entries->count() / $perPage));
        $page = min(max($request->integer('page', 1), 1), $lastPage);
        $paid = $entries->where('status', 'paid');

        return $this->successResponse(
            data: $entries->forPage($page, $perPage)->values()->all(),
            meta: [
                'current_page' => $page,
                'last_page' => $lastPage,
                'per_page' => $perPage,
                'total' => $entries->count(),
                'summary' => [
                    'count' => $paid->count(),
                    'total_amount' => number_format((float) $paid->sum(fn (array $entry): float => (float) $entry['amount'] - (float) $entry['refunded']), 2, '.', ''),
                ],
            ],
        );
    }
}
