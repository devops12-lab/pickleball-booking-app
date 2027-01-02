<?php

namespace App\Support\Compat;

use App\Models\Club;
use App\Models\ClubMembershipPayment;
use App\Models\OpenPlayFeePayment;
use App\Models\Payment;
use App\Models\Tenant;
use App\Models\TournamentFeePayment;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;

/**
 * One person's own payments: courts, sessions, tournaments and club dues.
 */
class MyPaymentsView
{
    /**
     * Newest first.
     *
     * @return list<array<string, mixed>>
     */
    public static function entries(int $userId): array
    {
        $bookings = Payment::query()
            ->with(['booking.court', 'booking.tenant', 'refunds'])
            ->where('payer_id', $userId)
            ->whereNotNull('booking_id')
            ->get()
            ->map(fn (Payment $payment): array => self::row(
                $payment,
                'court_booking',
                trim(($payment->booking?->court?->name ?? 'Court').' · '.($payment->booking?->booking_reference ?? '')),
                (string) ($payment->booking?->tenant?->name ?? 'Venue'),
                (string) $payment->payment_method,
                $payment->transaction_reference,
                $payment->created_at,
                $payment->booking?->publicPath() ?? "/bookings/{$payment->booking_id}",
            ));

        $sessions = OpenPlayFeePayment::query()
            ->with(['session', 'refunds'])
            ->where('payer_id', $userId)
            ->get()
            ->map(fn (OpenPlayFeePayment $payment): array => self::row(
                $payment,
                (string) $payment->kind,
                (string) ($payment->session?->title ?? 'Open play'),
                self::recipient($payment->beneficiary_type, $payment->beneficiary_id),
                (string) $payment->method,
                $payment->reference_number,
                $payment->received_at,
                $payment->session?->publicPath() ?? "/sessions/{$payment->open_play_session_id}",
            ));

        $tournaments = TournamentFeePayment::query()
            ->with(['tournament', 'refunds'])
            ->where('payer_id', $userId)
            ->get()
            ->map(fn (TournamentFeePayment $payment): array => self::row(
                $payment,
                'tournament_fee',
                (string) ($payment->tournament?->name ?? 'Tournament'),
                self::recipient($payment->beneficiary_type, $payment->beneficiary_id),
                (string) $payment->method,
                $payment->reference_number,
                $payment->received_at,
                $payment->tournament === null ? null : "/tournaments/{$payment->tournament->slug}",
            ));

        $dues = ClubMembershipPayment::query()
            ->where('payer_id', $userId)
            ->get()
            ->map(fn (ClubMembershipPayment $payment): array => self::row(
                $payment,
                'membership_dues',
                (string) $payment->description,
                self::recipient('community', $payment->club_id === null ? null : (int) $payment->club_id),
                (string) $payment->method,
                $payment->reference_number,
                $payment->received_at,
                null,
            ));

        return $bookings->concat($sessions)->concat($tournaments)->concat($dues)
            ->sortByDesc('paid_at')
            ->values()
            ->all();
    }

    /**
     * @return array<string, mixed>
     */
    private static function row(
        Model $payment,
        string $kind,
        string $description,
        string $paidTo,
        string $method,
        ?string $reference,
        ?CarbonInterface $paidAt,
        ?string $link,
    ): array {
        return [
            'id' => "{$kind}:{$payment->getKey()}",
            'kind' => $kind,
            'description' => $description,
            'paid_to' => $paidTo,
            'amount' => Contract::money($payment->getAttribute('amount')),
            'refunded' => Contract::money($payment->relationLoaded('refunds') ? $payment->getRelation('refunds')->sum('amount') : 0),
            'currency' => Contract::CURRENCY,
            'method' => $method,
            'reference_number' => $reference,
            'status' => match ((string) ($payment->getAttributes()['status'] ?? 'confirmed')) {
                'pending' => 'pending',
                'rejected', 'failed' => 'rejected',
                default => 'paid',
            },
            'paid_at' => ($paidAt ?? now())->toIso8601String(),
            'link' => $link,
        ];
    }

    private static function recipient(?string $type, ?int $id): string
    {
        $name = match ($type) {
            'venue' => Tenant::query()->whereKey($id)->value('name'),
            'community' => Club::query()->whereKey($id)->value('name'),
            'personal' => User::query()->whereKey($id)->value('name'),
            default => null,
        };

        return (string) ($name ?? 'Host');
    }
}
