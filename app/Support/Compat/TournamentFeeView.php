<?php

namespace App\Support\Compat;

use App\Models\Tournament;
use App\Models\TournamentFeePayment;
use App\Models\TournamentFeeRefund;
use App\Models\TournamentParticipant;
use Illuminate\Support\Collection;

/**
 * What each tournament entry owes, paid and got back.
 */
class TournamentFeeView
{
    /** The fee when the player entered. Older entries never stored it. */
    public static function due(TournamentParticipant $entry, Tournament $tournament): float
    {
        return (float) ($entry->fee_due ?? $tournament->entry_fee);
    }

    /** Confirmed money the host still holds for the entry. */
    public static function held(TournamentParticipant $entry): float
    {
        return round(self::collected($entry) - self::refunded($entry), 2);
    }

    /**
     * Withdrawn entries stay on the list while they have money on record.
     *
     * @return array{summary: array<string, string>, entries: list<array<string, mixed>>}
     */
    public static function list(Tournament $tournament): array
    {
        $entries = $tournament->participants()
            ->with(['user', 'partner', 'feePayments.refunds.refunder', 'feePayments.receiver'])
            ->orderBy('id')
            ->get()
            ->filter(fn (TournamentParticipant $entry): bool => $entry->status !== 'withdrawn' || $entry->feePayments->isNotEmpty())
            ->values();
        $active = $entries->where('status', '!=', 'withdrawn');

        return [
            'summary' => [
                'expected' => Contract::money($active->sum(fn (TournamentParticipant $entry): float => self::due($entry, $tournament))),
                'collected' => Contract::money($entries->sum(fn (TournamentParticipant $entry): float => self::collected($entry))),
                'refunded' => Contract::money($entries->sum(fn (TournamentParticipant $entry): float => self::refunded($entry))),
                'pending' => Contract::money($entries->sum(fn (TournamentParticipant $entry): float => (float) $entry->feePayments->where('status', 'pending')->sum('amount'))),
            ],
            'entries' => $entries
                ->map(fn (TournamentParticipant $entry): array => self::entry($entry, $tournament))
                ->all(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function entry(TournamentParticipant $entry, Tournament $tournament): array
    {
        $isWithdrawn = $entry->status === 'withdrawn';
        $due = $isWithdrawn ? 0.0 : self::due($entry, $tournament);
        $held = self::held($entry);
        $refunded = self::refunded($entry);
        $pending = $entry->feePayments->where('status', 'pending')->sortByDesc('id')->first();

        return [
            'id' => (string) $entry->id,
            'name' => CompetitionView::entryName($entry),
            'withdrawn' => $isWithdrawn,
            'fee_due' => Contract::money($due),
            'paid' => Contract::money($held),
            'refunded' => Contract::money($refunded),
            'balance' => Contract::money(max($due - $held, 0)),
            'status' => match (true) {
                $pending !== null => 'pending',
                $due > 0 && $held >= $due => 'paid',
                $held > 0 => $isWithdrawn ? 'refund_due' : 'partially_paid',
                $refunded > 0 => 'refunded',
                $due <= 0 => 'free',
                default => 'unpaid',
            },
            'pending_payment' => $pending === null ? null : [
                'amount' => Contract::money($pending->amount),
                'method' => (string) $pending->method,
                'reference' => $pending->reference_number,
                'receipt_url' => $entry->receiptUrl(),
                'submitted_at' => $pending->received_at->toIso8601String(),
            ],
            'history' => self::history($entry->feePayments),
        ];
    }

    /**
     * @param  Collection<int, TournamentFeePayment>  $payments
     * @return list<array<string, mixed>>
     */
    private static function history(Collection $payments): array
    {
        return $payments
            ->flatMap(fn (TournamentFeePayment $payment): array => [
                [
                    'id' => "payment:{$payment->id}",
                    'type' => 'payment',
                    'status' => (string) $payment->status,
                    'amount' => Contract::money($payment->amount),
                    'method' => (string) $payment->method,
                    'note' => $payment->reference_number,
                    'by' => $payment->receiver?->name,
                    'at' => $payment->received_at->toIso8601String(),
                ],
                ...$payment->refunds->map(fn (TournamentFeeRefund $refund): array => [
                    'id' => "refund:{$refund->id}",
                    'type' => 'refund',
                    'status' => 'confirmed',
                    'amount' => Contract::money($refund->amount),
                    'method' => (string) $payment->method,
                    'note' => $refund->reason,
                    'by' => $refund->refunder?->name,
                    'at' => $refund->created_at->toIso8601String(),
                ])->all(),
            ])
            ->sortBy('at')
            ->values()
            ->all();
    }

    private static function collected(TournamentParticipant $entry): float
    {
        return (float) $entry->feePayments->where('status', 'confirmed')->sum('amount');
    }

    private static function refunded(TournamentParticipant $entry): float
    {
        return (float) $entry->feePayments
            ->where('status', 'confirmed')
            ->sum(fn (TournamentFeePayment $payment): float => (float) $payment->refunds->sum('amount'));
    }
}
