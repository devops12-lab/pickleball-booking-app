<?php

namespace App\Services\OpenPlay;

use App\Enums\TenantPaymentMethodType;
use App\Models\OpenPlayFeePayment;
use App\Models\OpenPlayParticipant;
use App\Models\OpenPlaySession;
use App\Models\User;
use App\Services\EventReceipts;
use App\Support\Compat\Contract;
use App\Support\Compat\NotificationService;
use App\Support\EventFeeReference;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Proof that a player paid the host. The money goes straight to the host; CourtFlex
 * only keeps the receipt and the host's answer.
 */
class SessionFees
{
    public function __construct(private readonly EventReceipts $receipts) {}

    /**
     * What is wrong with a payment before it's sent, as a field and its message.
     *
     * @return array{0: string, 1: string}|null
     */
    public function problem(OpenPlaySession $session, string $method, string $reference, UploadedFile|string|null $receipt, int $payerId): ?array
    {
        $accepted = array_column(Contract::hostPaymentChannels(
            $session->organizer_type,
            $session->host_id === null ? null : (int) $session->host_id,
            $session->tenant,
        ), 'type');

        return match (true) {
            $method === '' => ['payment_method', 'Choose how you will pay the fee.'],
            $method === 'cash' => null,
            ! in_array($method, $accepted, true) => ['payment_method', 'Choose a payment channel the host accepts.'],
            mb_strlen($reference) < 4 => ['reference', 'Enter the reference number from your receipt.'],
            mb_strlen($reference) > 100 => ['reference', 'That reference number is too long. Check your receipt.'],
            EventFeeReference::isUsed($session, $method, $reference, $payerId) => ['reference', EventFeeReference::MESSAGE],
            default => ($problem = $this->receipts->problem($receipt)) === null ? null : ['receipt', $problem],
        };
    }

    /**
     * Send a receipt for the host to check. One that is still unanswered is replaced,
     * so the host always sees the latest.
     *
     * @throws RuntimeException When nothing is owed, or the picture can't be read.
     */
    public function send(OpenPlaySession $session, OpenPlayParticipant $participant, User $payer, string $method, string $reference, UploadedFile|string $receipt): OpenPlayFeePayment
    {
        $path = $this->receipts->store($receipt);
        $replaced = null;

        try {
            $payment = DB::transaction(function () use ($session, $participant, $payer, $method, $reference, $path, &$replaced): OpenPlayFeePayment {
                $row = $session->participants()->lockForUpdate()->findOrFail($participant->id);
                $owed = round((float) $row->fee_due - $this->held($row), 2);

                if (! in_array($row->status, OpenPlayParticipant::SEATED, true)) {
                    throw new RuntimeException('You can pay once you have a spot in this session.');
                }

                if ($owed <= 0) {
                    throw new RuntimeException('The fee for this spot is already paid.');
                }

                $pending = $row->feePayments()->where('kind', 'session_fee')->where('status', 'pending')->latest('id')->first();
                $replaced = $pending?->receipt_path;
                $payment = $pending ?? new OpenPlayFeePayment([
                    'open_play_session_id' => $session->id,
                    'open_play_participant_id' => $row->id,
                    'kind' => 'session_fee',
                    'status' => 'pending',
                ]);
                $payment->fill([
                    'payer_id' => $payer->id,
                    'amount' => number_format($owed, 2, '.', ''),
                    'method' => $method,
                    'reference_number' => $reference,
                    'receipt_url' => null,
                    'receipt_path' => $path,
                    'received_by' => null,
                    'received_at' => now(),
                ])->save();
                $row->update(['fee_status' => 'pending']);

                return $payment;
            });
        } catch (\Throwable $e) {
            $this->receipts->delete($path);

            throw $e;
        }

        $this->receipts->delete($replaced);

        // The host checks every receipt by hand, so tell them there is one waiting.
        NotificationService::notify(
            $session->host_id === null ? null : (int) $session->host_id,
            'clubs',
            'open_play_payment_received',
            "Payment sent for {$session->title}",
            sprintf(
                '%s sent ₱%s by %s · ref %s. Check the receipt, then confirm %s spot.',
                (string) $payer->name,
                number_format((float) $payment->amount, 2),
                self::methodName($method),
                $reference,
                $participant->isGuest() ? "{$participant->guest_name}'s" : 'their',
            ),
            "/open-play/{$session->id}",
        );

        return $payment;
    }

    /** Tell the payer what the host decided about their receipt. */
    public function tellDecision(OpenPlaySession $session, OpenPlayParticipant $participant, bool $isConfirmed, ?string $reason): void
    {
        $who = $participant->isGuest() ? " for {$participant->guest_name}" : '';

        NotificationService::send(
            $participant->contactId(),
            'clubs',
            $isConfirmed ? 'open_play_payment_confirmed' : 'open_play_payment_rejected',
            $isConfirmed ? 'Payment confirmed' : 'Payment not accepted',
            $isConfirmed
                ? "The host confirmed your payment{$who} for {$session->title}."
                : "The host didn't accept your payment{$who} for {$session->title}.".($reason === null ? '' : " Reason: {$reason}").' Open the session to send a new receipt.',
            "/sessions/{$session->id}",
        );
    }

    /** Confirmed money for this spot that wasn't given back. */
    public function held(OpenPlayParticipant $participant): float
    {
        return (float) $participant->feePayments()
            ->where('kind', 'session_fee')
            ->where('status', 'confirmed')
            ->with('refunds')
            ->get()
            ->sum(fn (OpenPlayFeePayment $payment): float => (float) $payment->amount - (float) $payment->refunds->sum('amount'));
    }

    public static function methodName(string $method): string
    {
        return match ($method) {
            'gcash_at_venue' => 'GCash at the venue',
            'maya_at_venue' => 'Maya at the venue',
            'card_at_venue' => 'Card at the venue',
            default => TenantPaymentMethodType::tryFrom($method)?->label() ?? ucfirst($method),
        };
    }
}
