<?php

namespace App\Http\Controllers\Api\V1\Compat;

use App\Http\Controllers\Api\V1\Compat\Concerns\ChecksCollectedFees;
use App\Http\Controllers\Controller;
use App\Http\Traits\ApiResponse;
use App\Models\Tournament;
use App\Models\TournamentFeePayment;
use App\Models\TournamentFeeRefund;
use App\Models\TournamentParticipant;
use App\Services\AuditLogService;
use App\Support\Compat\TournamentFeeView;
use App\Support\EventMoneyAccess;
use App\Support\IdempotencyKey;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/**
 * Entry fees of one tournament. They belong to its host, whoever records them.
 */
class TournamentPaymentController extends Controller
{
    use ApiResponse, ChecksCollectedFees;

    public function __construct(private readonly AuditLogService $auditLog) {}

    /** `GET /tournaments/{tournament}/payments` */
    public function index(Request $request, Tournament $tournament): JsonResponse
    {
        if (! EventMoneyAccess::canRecord($tournament, (int) $request->user()->id)) {
            return $this->errorResponse(
                message: "Only the tournament's organizers can see its payments.",
                code: Response::HTTP_FORBIDDEN,
            );
        }

        return $this->payments($request, $tournament);
    }

    /** `POST /tournaments/{tournament}/entries/{participant}/payments` */
    public function store(Request $request, Tournament $tournament, int $participant): JsonResponse
    {
        if (! EventMoneyAccess::canRecord($tournament, (int) $request->user()->id)) {
            return $this->errorResponse(
                message: "Only the tournament's organizers can record entry fees.",
                code: Response::HTTP_FORBIDDEN,
            );
        }

        return DB::transaction(fn (): JsonResponse => $this->record($request, $tournament, $participant));
    }

    /** `POST /tournaments/{tournament}/entries/{participant}/refund` */
    public function refund(Request $request, Tournament $tournament, int $participant): JsonResponse
    {
        if (! EventMoneyAccess::canRefund($tournament, (int) $request->user()->id)) {
            return $this->errorResponse(
                message: "Only the tournament's organizers can refund entry fees.",
                code: Response::HTTP_FORBIDDEN,
            );
        }

        return DB::transaction(fn (): JsonResponse => $this->giveBack($request, $tournament, $participant));
    }

    private function record(Request $request, Tournament $tournament, int $participant): JsonResponse
    {
        // Locked, so tapping twice can't record the same money twice.
        $entry = $this->lockedEntry($tournament, $participant);

        if ($entry === null) {
            return $this->errorResponse(message: 'Entry not found.', code: Response::HTTP_NOT_FOUND);
        }

        $key = IdempotencyKey::from($request);

        if ($key !== null && $entry->feePayments->contains('idempotency_key', $key)) {
            return $this->payments($request, $tournament);
        }

        if ($entry->status === 'withdrawn') {
            return $this->errorResponse(message: 'This entry was withdrawn, so nothing is owed.', code: Response::HTTP_CONFLICT);
        }

        if ($entry->payment_status === 'pending') {
            return $this->errorResponse(
                message: 'This player already sent a receipt. Confirm it or turn it down first.',
                code: Response::HTTP_CONFLICT,
            );
        }

        $owed = TournamentFeeView::due($entry, $tournament) - TournamentFeeView::held($entry);

        if ($error = $this->paymentError($request, $owed, "This entry doesn't owe anything.")) {
            return $error;
        }

        $payment = TournamentFeePayment::query()->create([
            'tournament_id' => $tournament->id,
            'tournament_participant_id' => $entry->id,
            'payer_id' => $entry->user_id,
            'amount' => (string) $request->input('amount'),
            'method' => (string) $request->input('method'),
            'status' => 'confirmed',
            'reference_number' => trim((string) $request->input('reference_number', '')) ?: null,
            'received_by' => (int) $request->user()->id,
            'received_at' => now(),
            'idempotency_key' => $key,
        ]);

        $this->syncEntryStatus($entry, $tournament);
        $this->auditLog->log(
            'tournament.fee.recorded',
            $payment,
            (int) $tournament->tenant_id,
            $request->user(),
            null,
            $payment->only(['amount', 'method', 'payer_id', 'beneficiary_type', 'beneficiary_id']),
        );

        return $this->payments($request, $tournament, 'Payment recorded.');
    }

    private function giveBack(Request $request, Tournament $tournament, int $participant): JsonResponse
    {
        $entry = $this->lockedEntry($tournament, $participant);

        if ($entry === null) {
            return $this->errorResponse(message: 'Entry not found.', code: Response::HTTP_NOT_FOUND);
        }

        $payments = $entry->feePayments->where('status', 'confirmed')->sortByDesc('id');
        $key = IdempotencyKey::from($request);

        if ($key !== null && $payments->contains(fn (TournamentFeePayment $payment): bool => $payment->refunds->contains('idempotency_key', $key))) {
            return $this->payments($request, $tournament);
        }

        $held = TournamentFeeView::held($entry);
        $amount = $request->input('amount');
        $reason = trim((string) $request->input('reason', ''));
        $errors = [];

        if (! is_numeric($amount) || (float) $amount <= 0) {
            $errors['amount'][] = 'Enter an amount above zero.';
        } elseif ((float) $amount > round($held, 2)) {
            $errors['amount'][] = 'Only ₱'.number_format($held, 2).' was collected for this entry.';
        }

        if ($reason === '' || mb_strlen($reason) > 255) {
            $errors['reason'][] = $reason === ''
                ? "Add a reason. It's kept in the payment history."
                : 'Keep the reason under 255 characters.';
        }

        if ($errors !== []) {
            return $this->errorResponse(
                message: 'The given data was invalid.',
                errors: $errors,
                code: Response::HTTP_UNPROCESSABLE_ENTITY,
            );
        }

        $left = round((float) $amount, 2);

        foreach ($payments as $payment) {
            $take = min(round((float) $payment->amount - (float) $payment->refunds->sum('amount'), 2), $left);

            if ($take <= 0) {
                continue;
            }

            $refund = TournamentFeeRefund::query()->create([
                'tournament_fee_payment_id' => $payment->id,
                'amount' => number_format($take, 2, '.', ''),
                'reason' => $reason,
                'refunded_by' => (int) $request->user()->id,
                'idempotency_key' => $key,
            ]);
            $this->auditLog->log(
                'tournament.fee.refunded',
                $refund,
                (int) $tournament->tenant_id,
                $request->user(),
                null,
                $refund->only(['tournament_fee_payment_id', 'amount', 'reason']),
            );
            $left = round($left - $take, 2);
        }

        $this->syncEntryStatus($entry, $tournament);

        return $this->payments($request, $tournament, 'Refund recorded.');
    }

    private function lockedEntry(Tournament $tournament, int $participant): ?TournamentParticipant
    {
        return TournamentParticipant::query()
            ->where('tournament_id', $tournament->id)
            ->with('feePayments.refunds')
            ->lockForUpdate()
            ->find($participant);
    }

    /** An entry reads as paid only while the host holds its whole fee. */
    private function syncEntryStatus(TournamentParticipant $entry, Tournament $tournament): void
    {
        $entry->load('feePayments.refunds');
        $isPaid = TournamentFeeView::held($entry) >= TournamentFeeView::due($entry, $tournament);
        $entry->update(['payment_status' => $isPaid ? 'paid' : 'cash']);
    }

    private function payments(Request $request, Tournament $tournament, ?string $message = null): JsonResponse
    {
        $data = TournamentFeeView::list($tournament->fresh())
            + ['can_refund' => EventMoneyAccess::canRefund($tournament, (int) $request->user()->id)];

        return $message === null
            ? $this->successResponse(data: $data)
            : $this->successResponse(data: $data, message: $message);
    }
}
