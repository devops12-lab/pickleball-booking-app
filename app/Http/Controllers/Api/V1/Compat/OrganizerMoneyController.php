<?php

namespace App\Http\Controllers\Api\V1\Compat;

use App\Http\Controllers\Controller;
use App\Http\Traits\ApiResponse;
use App\Models\Club;
use App\Models\Tenant;
use App\Models\User;
use App\Support\Compat\CommunityView;
use App\Support\Compat\OrganizerLedgerView;
use App\Support\EventMoneyAccess;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * `GET /organizers/:type/:id/payments` and `/reports/revenue`.
 * Both organizers read the same persisted ledger; only their own money is
 * included, and refunds reduce the revenue totals without hiding the entries.
 */
class OrganizerMoneyController extends Controller
{
    use ApiResponse;

    /**
     * `GET /organizers/:type/:id/payments?from=&to=&kind=&search=&page=&per_page=&sort_by=&sort_direction=`
     * Server-side filtered, sorted and paginated. The summary always covers
     * the filtered set, never just the visible page.
     */
    public function payments(Request $request, string $type, int $id): JsonResponse
    {
        [$organizer, $error] = $this->organizer($type, $id);

        if ($error !== null) {
            return $error;
        }

        if (! $this->canSeeMoney($request, $type, $id)) {
            return $this->errorResponse(
                message: "Only managers can see the club's payments.",
                code: Response::HTTP_FORBIDDEN,
            );
        }

        [$from, $to, $invalid] = $this->range($request);

        if ($invalid !== null) {
            return $invalid;
        }

        $kind = trim((string) $request->query('kind', ''));
        $entries = OrganizerLedgerView::entries($type, $id, $from, $to);

        if ($kind !== '') {
            $entries = array_values(array_filter(
                $entries,
                fn (array $entry): bool => $entry['kind'] === $kind,
            ));
        }

        $search = mb_strtolower(trim((string) $request->query('search', '')));

        if ($search !== '') {
            $entries = array_values(array_filter(
                $entries,
                fn (array $entry): bool => str_contains(mb_strtolower((string) $entry['description']), $search)
                    || str_contains(mb_strtolower((string) $entry['payer']), $search)
                    || str_contains(mb_strtolower((string) ($entry['reference_number'] ?? '')), $search),
            ));
        }

        $sortBy = in_array($request->query('sort_by'), ['received_at', 'amount'], true)
            ? (string) $request->query('sort_by')
            : 'received_at';
        $direction = strtolower((string) $request->query('sort_direction', 'desc')) === 'asc' ? 'asc' : 'desc';

        usort($entries, function (array $a, array $b) use ($sortBy, $direction): int {
            $cmp = $sortBy === 'amount'
                ? (float) $a['amount'] <=> (float) $b['amount']
                : strcmp((string) $a['received_at'], (string) $b['received_at']);

            return $direction === 'asc' ? $cmp : -$cmp;
        });

        $totalAmount = 0.0;

        foreach ($entries as $entry) {
            $totalAmount += (float) $entry['amount'] - (float) $entry['refunded'];
        }

        $perPage = min(max($request->integer('per_page', 20), 1), 100);
        $total = count($entries);
        $lastPage = max(1, (int) ceil($total / $perPage));
        $page = min(max($request->integer('page', 1), 1), $lastPage);
        $slice = array_slice($entries, ($page - 1) * $perPage, $perPage);

        return $this->successResponse(
            data: $slice,
            meta: [
                'current_page' => $page,
                'last_page' => $lastPage,
                'per_page' => $perPage,
                'total' => $total,
                'summary' => [
                    'count' => $total,
                    'total_amount' => number_format($totalAmount, 2, '.', ''),
                ],
            ],
        );
    }

    /**
     * `GET /organizers/:type/:id/reports/revenue?from=&to=&kind=`
     */
    public function revenue(Request $request, string $type, int $id): JsonResponse
    {
        [$organizer, $error] = $this->organizer($type, $id);

        if ($error !== null) {
            return $error;
        }

        if (! $this->canSeeMoney($request, $type, $id)) {
            return $this->errorResponse(
                message: "Only managers can see the club's revenue.",
                code: Response::HTTP_FORBIDDEN,
            );
        }

        [$from, $to, $invalid] = $this->range($request);

        if ($invalid !== null) {
            return $invalid;
        }

        $kind = trim((string) $request->query('kind', ''));
        $entries = OrganizerLedgerView::entries($type, $id, $from, $to);

        if ($kind !== '') {
            $entries = array_values(array_filter(
                $entries,
                fn (array $entry): bool => $entry['kind'] === $kind,
            ));
        }

        return $this->successResponse(
            data: OrganizerLedgerView::report($from->toDateString(), $to->toDateString(), $entries)
                + ['pending' => OrganizerLedgerView::pending($type, $id)],
        );
    }

    /**
     * @return array{0: object|null, 1: JsonResponse|null}
     */
    private function organizer(string $type, int $id): array
    {
        if ($type === 'community') {
            $club = Club::query()->find($id);

            return $club === null
                ? [null, $this->errorResponse(message: 'Club not found.', code: Response::HTTP_NOT_FOUND)]
                : [$club, null];
        }

        if ($type === 'venue') {
            $tenant = Tenant::query()->find($id);

            return $tenant === null
                ? [null, $this->errorResponse(message: 'Club not found.', code: Response::HTTP_NOT_FOUND)]
                : [$tenant, null];
        }

        if ($type === 'personal') {
            $user = User::query()->find($id);

            return $user === null
                ? [null, $this->errorResponse(message: 'Organizer not found.', code: Response::HTTP_NOT_FOUND)]
                : [$user, null];
        }

        return [null, $this->errorResponse(message: 'Club not found.', code: Response::HTTP_NOT_FOUND)];
    }

    private function canSeeMoney(Request $request, string $type, int $id): bool
    {
        $user = $request->user();

        if ($user === null) {
            return false;
        }

        // Platform admins read every host's ledger to settle disputes.
        if ($user->isAdmin() || $user->isSysadmin()) {
            return true;
        }

        if ($type === 'community') {
            $club = Club::query()->find($id);

            return $club !== null && $user->isOrganizer() && CommunityView::canManageCommunity($club, (int) $user->id);
        }

        if ($type === 'personal') {
            return (int) $user->id === $id && $user->isOrganizer();
        }

        return EventMoneyAccess::hasVenueRole($id, (int) $user->id, ['manager']);
    }

    /**
     * @return array{0: CarbonImmutable, 1: CarbonImmutable, 2: JsonResponse|null}
     */
    private function range(Request $request): array
    {
        $today = CarbonImmutable::now('Asia/Manila')->toDateString();
        $fromRaw = trim((string) $request->query('from', $today));
        $toRaw = trim((string) $request->query('to', $today));

        $validator = Validator::make(
            ['from' => $fromRaw, 'to' => $toRaw],
            ['from' => ['required', 'date_format:Y-m-d'], 'to' => ['required', 'date_format:Y-m-d']],
        );

        $errors = $validator->errors()->toArray();

        if ($errors === []) {
            try {
                $from = CarbonImmutable::parse($fromRaw, 'Asia/Manila');
                $to = CarbonImmutable::parse($toRaw, 'Asia/Manila');

                if ($from->greaterThan($to)) {
                    $errors['to'] = ['The end date must be on or after the start date.'];
                }
            } catch (Throwable) {
                $errors['from'] = ['Enter a valid date.'];
            }
        }

        if ($errors !== []) {
            return [
                CarbonImmutable::now('Asia/Manila'),
                CarbonImmutable::now('Asia/Manila'),
                $this->errorResponse(
                    message: 'The given data was invalid.',
                    errors: $errors,
                    code: Response::HTTP_UNPROCESSABLE_ENTITY,
                ),
            ];
        }

        return [$from, $to, null];
    }
}
