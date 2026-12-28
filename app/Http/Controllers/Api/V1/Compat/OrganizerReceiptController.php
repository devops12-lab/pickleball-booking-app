<?php

namespace App\Http\Controllers\Api\V1\Compat;

use App\Http\Controllers\Controller;
use App\Http\Traits\ApiResponse;
use App\Models\OpenPlayParticipant;
use App\Models\OpenPlaySession;
use App\Models\TournamentParticipant;
use App\Support\Compat\CompetitionView;
use App\Support\Compat\Contract;
use App\Support\Compat\TournamentFeeView;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * `GET /organizer/payment-reviews` — the GCash and Maya receipts waiting for a
 * decision across the sessions and tournaments this account runs. The organizer
 * dashboard shows who is still unconfirmed without opening every event first.
 *
 * The screenshots themselves stay on the event detail; this list carries only
 * what the dashboard needs to point the host at the right player.
 */
class OrganizerReceiptController extends Controller
{
    use ApiResponse;

    public function index(Request $request): JsonResponse
    {
        $viewer = $request->user() === null ? null : (int) $request->user()->id;

        return $this->successResponse(data: $this->reviews($viewer));
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function reviews(?int $viewer): array
    {
        if ($viewer === null) {
            return [];
        }

        $rows = [...$this->sessionReviews($viewer), ...$this->tournamentReviews($viewer)];

        // Newest receipts first: the dashboard answers "who just paid?".
        usort($rows, fn (array $a, array $b): int => strcmp((string) $b['submitted_at'], (string) $a['submitted_at']));

        return $rows;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function sessionReviews(int $viewer): array
    {
        $sessions = OpenPlaySession::query()
            ->whereHas('feePayments', fn ($query) => $query
                ->where('kind', 'session_fee')
                ->where('status', 'pending'))
            ->with(['participants.user', 'feePayments'])
            ->get();

        $rows = [];

        foreach ($sessions as $session) {
            if (! Contract::ownsOpenPlay($session, $viewer)) {
                continue;
            }

            if (in_array(Contract::openPlayStatus($session), ['cancelled', 'rejected'], true)) {
                continue;
            }

            foreach ($session->feePayments as $payment) {
                if (
                    $payment->kind !== 'session_fee'
                    || $payment->status !== 'pending'
                    || ($payment->receipt_url === null && $payment->receipt_path === null)
                ) {
                    continue;
                }

                $participant = $session->participants->firstWhere('id', $payment->open_play_participant_id);

                // A player who left has no spot to keep; their old receipt is moot.
                if ($participant === null || in_array($participant->status, OpenPlayParticipant::OUT, true)) {
                    continue;
                }

                $rows[] = [
                    'kind' => 'session',
                    'event_id' => (string) $session->id,
                    'event_slug' => null,
                    'event_title' => (string) $session->title,
                    'event_starts_at' => $session->starts_at?->toIso8601String(),
                    'player_name' => (string) ($participant->user?->name ?? 'Player'),
                    'amount' => Contract::money($payment->amount),
                    'method' => (string) $payment->method,
                    'reference' => $payment->reference_number,
                    'submitted_at' => ($payment->received_at ?? $payment->created_at)?->toIso8601String(),
                ];
            }
        }

        return $rows;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function tournamentReviews(int $viewer): array
    {
        $entries = TournamentParticipant::query()
            ->where('payment_status', 'pending')
            ->where('status', 'pending_payment')
            ->with(['tournament', 'user', 'partner'])
            ->get();

        $rows = [];

        foreach ($entries as $entry) {
            $tournament = $entry->tournament;

            if ($tournament === null || ! CompetitionView::canManage($tournament, $viewer)) {
                continue;
            }

            if (CompetitionView::status($tournament->status) === 'cancelled') {
                continue;
            }

            $rows[] = [
                'kind' => 'tournament',
                'event_id' => (string) $tournament->id,
                'event_slug' => (string) $tournament->slug,
                'event_title' => (string) $tournament->name,
                'event_starts_at' => $tournament->starts_at?->toIso8601String(),
                // The dashboard has room for both names of a doubles entry.
                'player_name' => collect([$entry->user?->name, $entry->partner?->name])
                    ->filter()
                    ->implode(' & ') ?: 'Player',
                'amount' => Contract::money(TournamentFeeView::due($entry, $tournament)),
                'method' => (string) $entry->payment_method,
                'reference' => $entry->payment_reference,
                'submitted_at' => ($entry->created_at ?? now())->toIso8601String(),
            ];
        }

        return $rows;
    }
}
