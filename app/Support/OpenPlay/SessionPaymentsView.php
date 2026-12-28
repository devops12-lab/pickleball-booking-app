<?php

namespace App\Support\OpenPlay;

use App\Models\OpenPlayFeePayment;
use App\Models\OpenPlayFeeRefund;
use App\Models\OpenPlaySession;
use App\Services\OpenPlay\SessionFees;
use App\Support\Compat\Contract;
use Illuminate\Database\Eloquent\Builder;

/** What players paid the host for one session. */
class SessionPaymentsView
{
    /**
     * @param  array{search?: string|null, status?: string|null}  $filters
     * @return Builder<OpenPlayFeePayment>
     */
    public static function query(OpenPlaySession $session, array $filters = []): Builder
    {
        $search = trim((string) ($filters['search'] ?? ''));
        $status = $filters['status'] ?? null;
        // Typed % and _ are letters here, not wildcards.
        $like = '%'.addcslashes($search, '\\%_').'%';
        $matches = fn (Builder $query, string $column): Builder => $query->whereRaw("{$column} like ? escape '\\\\'", [$like]);

        if ($session->getConnection()->getDriverName() === 'sqlite') {
            $matches = fn (Builder $query, string $column): Builder => $query->whereRaw("{$column} like ? escape '\\'", [$like]);
        }

        return OpenPlayFeePayment::query()
            ->where('open_play_session_id', $session->id)
            ->where('kind', 'session_fee')
            ->with(['participant.user', 'payer', 'receiver', 'refunds'])
            ->when($status === 'refunded', fn (Builder $query) => $query->whereHas('refunds'))
            ->when($status !== null && $status !== 'refunded', fn (Builder $query) => $query->where('status', $status))
            ->when($search !== '', fn (Builder $query) => $query->where(fn (Builder $any) => $any
                ->where(fn (Builder $q) => $matches($q, 'reference_number'))
                ->orWhereHas('payer', fn (Builder $q) => $matches($q, 'name'))
                ->orWhereHas('participant', fn (Builder $q) => $matches($q, 'guest_name'))))
            ->latest('id');
    }

    /** @return array<string, mixed> */
    public static function row(OpenPlaySession $session, OpenPlayFeePayment $payment): array
    {
        return [
            'id' => (string) $payment->id,
            'participant_id' => $payment->open_play_participant_id === null ? null : (string) $payment->open_play_participant_id,
            'player_name' => (string) ($payment->participant?->user?->name ?? $payment->payer?->name ?? 'Player'),
            'paid_by' => $payment->payer?->name,
            'amount' => Contract::money($payment->amount),
            'refunded' => Contract::money($payment->refunds->sum('amount')),
            'method' => (string) $payment->method,
            'method_label' => SessionFees::methodName((string) $payment->method),
            'reference' => $payment->reference_number,
            'status' => (string) $payment->status,
            'rejection_reason' => $payment->rejection_reason,
            'receipt_url' => self::receiptUrl($session, $payment),
            'answered_by' => $payment->receiver?->name,
            'at' => $payment->received_at->toIso8601String(),
            'refunds' => $payment->refunds->map(fn (OpenPlayFeeRefund $refund): array => [
                'amount' => Contract::money($refund->amount),
                'reason' => (string) $refund->reason,
                'at' => $refund->created_at?->toIso8601String(),
            ])->values()->all(),
        ];
    }

    /** @return array<string, string|int> */
    public static function summary(OpenPlaySession $session): array
    {
        $payments = self::query($session)->get();
        $confirmed = $payments->where('status', 'confirmed');
        $refunded = (float) $confirmed->sum(fn (OpenPlayFeePayment $payment): float => (float) $payment->refunds->sum('amount'));

        return [
            'collected' => Contract::money((float) $confirmed->sum('amount') - $refunded),
            'refunded' => Contract::money($refunded),
            'waiting' => Contract::money((float) $payments->where('status', 'pending')->sum('amount')),
            'waiting_count' => $payments->where('status', 'pending')->count(),
        ];
    }

    /**
     * Where the app opens a receipt, behind sign-in. It never holds the picture itself,
     * so lists stay small and nothing private is saved on a device.
     */
    public static function receiptUrl(OpenPlaySession $session, ?OpenPlayFeePayment $payment): ?string
    {
        return $payment === null || ($payment->receipt_path === null && $payment->receipt_url === null)
            ? null
            : "/open-play/{$session->id}/receipts/{$payment->id}";
    }

    /** @param  array{search?: string|null, status?: string|null}  $filters */
    public static function writeCsv(OpenPlaySession $session, array $filters): void
    {
        $timezone = (string) ($session->tenant?->venueProfile?->timezone ?: 'Asia/Manila');
        $out = fopen('php://output', 'w');
        // So Excel reads ñ and é correctly.
        fwrite($out, "\xEF\xBB\xBF");
        fputcsv($out, ['Date', 'Player', 'Paid by', 'Method', 'Reference', 'Amount (PHP)', 'Refunded (PHP)', 'Status', 'Answered by', 'Reason'], escape: '');

        self::query($session, $filters)->chunk(200, function ($payments) use ($session, $out, $timezone): void {
            foreach ($payments as $payment) {
                $row = self::row($session, $payment);
                fputcsv($out, array_map(self::cell(...), [
                    $payment->received_at->copy()->setTimezone($timezone)->format('Y-m-d H:i'),
                    $row['player_name'], $row['paid_by'], $row['method_label'], $row['reference'], $row['amount'], $row['refunded'],
                    ucfirst($row['status']), $row['answered_by'], $row['rejection_reason'],
                ]), escape: '');
            }
        });

        fclose($out);
    }

    /** A name such as "=HYPERLINK(…)" would run as a formula when the file is opened. */
    private static function cell(mixed $value): string
    {
        $text = (string) $value;

        return preg_match('/^[=+\-@\t\r]/', $text) === 1 ? "'{$text}" : $text;
    }
}
