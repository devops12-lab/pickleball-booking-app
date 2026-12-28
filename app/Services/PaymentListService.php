<?php

namespace App\Services;

use App\Models\Payment;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Validation\ValidationException;

/**
 * Shared list behaviour for every payments table: server-side search,
 * filters, sorting and pagination, plus a summary computed over the whole
 * filtered set so totals never depend on the visible page.
 */
class PaymentListService
{
    public const STATUSES = ['pending', 'verified', 'paid', 'rejected', 'refunded'];

    public const METHODS = ['cash', 'gcash', 'maya', 'card', 'other', 'gcash_at_venue', 'maya_at_venue', 'pay_at_court'];

    public const SORTS = ['created_at', 'amount'];

    public const MAX_PER_PAGE = 100;

    /**
     * Apply the shared filters to a payments query and paginate it.
     *
     * @param  Builder<Payment>  $query
     * @return array{paginator: LengthAwarePaginator, summary: array{count: int, total_amount: string}}
     */
    public static function paginate(Request $request, Builder $query, int $defaultPerPage = 20): array
    {
        $search = mb_strtolower(trim((string) $request->query('search', '')));
        $status = trim((string) $request->query('status', ''));
        $method = trim((string) $request->query('payment_method', ''));
        $from = trim((string) $request->query('date_from', ''));
        $to = trim((string) $request->query('date_to', ''));
        $sortBy = in_array($request->query('sort_by'), self::SORTS, true)
            ? (string) $request->query('sort_by')
            : 'created_at';
        $direction = strtolower((string) $request->query('sort_direction', 'desc')) === 'asc' ? 'asc' : 'desc';

        $errors = [];

        if ($status !== '' && ! in_array($status, self::STATUSES, true)) {
            $errors['status'] = ['Choose a payment status.'];
        }

        if ($method !== '' && ! in_array($method, self::METHODS, true)) {
            $errors['payment_method'] = ['Choose a payment method.'];
        }

        foreach (['date_from' => $from, 'date_to' => $to] as $field => $value) {
            if ($value !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) !== 1) {
                $errors[$field] = ['Use YYYY-MM-DD dates.'];
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        if ($search !== '') {
            $query->where(function (Builder $q) use ($search): void {
                $q->where('transaction_reference', 'like', "%{$search}%")
                    ->orWhereHas('user', fn (Builder $u) => $u
                        ->where(fn (Builder $w) => $w
                            ->whereRaw('lower(name) like ?', ["%{$search}%"])
                            ->orWhereRaw('lower(email) like ?', ["%{$search}%"])))
                    ->orWhereHas('booking', fn (Builder $b) => $b->whereRaw(
                        'lower(booking_reference) like ?',
                        ["%{$search}%"],
                    ));
            });
        }

        if ($status !== '') {
            $query->where('status', $status);
        }

        if ($method !== '') {
            $query->where('payment_method', $method);
        }

        if ($from !== '') {
            $query->whereDate('created_at', '>=', $from);
        }

        if ($to !== '') {
            $query->whereDate('created_at', '<=', $to);
        }

        // Totals come from the filtered set, before the page slice.
        $summary = [
            'count' => (clone $query)->count(),
            'total_amount' => number_format((float) (clone $query)->sum('amount'), 2, '.', ''),
        ];

        $perPage = min(max($request->integer('per_page', $defaultPerPage), 1), self::MAX_PER_PAGE);

        $paginator = $query
            ->with(['user:id,name,email,avatar', 'booking:id,booking_reference,court_id,user_id,guest_name'])
            ->orderBy($sortBy, $direction)
            ->orderBy('id', $direction)
            ->paginate($perPage, ['*'], 'page', max(1, $request->integer('page', 1)));

        return ['paginator' => $paginator, 'summary' => $summary];
    }

    /**
     * Full pagination metadata for the SPA.
     *
     * @return array<string, mixed>
     */
    public static function meta(LengthAwarePaginator $paginator): array
    {
        return [
            'current_page' => $paginator->currentPage(),
            'last_page' => $paginator->lastPage(),
            'per_page' => $paginator->perPage(),
            'total' => $paginator->total(),
            'from' => $paginator->firstItem(),
            'to' => $paginator->lastItem(),
        ];
    }
}
