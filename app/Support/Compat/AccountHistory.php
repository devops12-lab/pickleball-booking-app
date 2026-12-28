<?php

namespace App\Support\Compat;

use App\Models\Booking;
use App\Models\GameMatch;
use App\Models\MatchRatingChange;
use App\Models\OpenPlayParticipant;
use App\Models\OpenPlaySession;
use App\Models\Tournament;
use App\Models\TournamentParticipant;
use Illuminate\Database\Eloquent\Builder;

/**
 * Recent activity on one account, for the Admin's user pages. Each list is
 * short and newest first; the full record lives on its own page.
 */
class AccountHistory
{
    private const LIMIT = 20;

    /**
     * @return list<array<string, mixed>>
     */
    public static function recentMatches(int $userId): array
    {
        return GameMatch::query()
            ->with(['players.user.playerProfile', 'venue', 'court', 'session', 'scorer', 'creator'])
            ->whereIn('status', ['completed', 'voided'])
            ->whereHas('players', fn (Builder $q): Builder => $q->where('user_id', $userId))
            ->orderByDesc('ended_at')
            ->orderByDesc('id')
            ->limit(self::LIMIT)
            ->get()
            ->map(fn (GameMatch $match): array => MatchView::summary($match))
            ->all();
    }

    /**
     * @return list<array<string, mixed>>
     */
    public static function ratingHistory(int $userId): array
    {
        return MatchRatingChange::query()
            ->where('player_id', $userId)
            ->orderByDesc('id')
            ->limit(self::LIMIT)
            ->get()
            ->map(fn (MatchRatingChange $row): array => [
                'at' => $row->created_at?->toIso8601String(),
                'match_id' => (string) $row->match_id,
                'type' => (string) $row->type,
                'kind' => (string) $row->kind,
                'old' => (int) $row->old_rating,
                'change' => (int) $row->change,
                'new' => (int) $row->new_rating,
                'result' => $row->result,
                'reason' => $row->reason,
            ])
            ->all();
    }

    /**
     * @return list<array<string, mixed>>
     */
    public static function bookings(int $userId): array
    {
        return Booking::query()
            ->with(['tenant', 'court'])
            ->where('user_id', $userId)
            ->orderByDesc('starts_at')
            ->limit(self::LIMIT)
            ->get()
            ->map(fn (Booking $booking): array => [
                'id' => (string) $booking->id,
                'reference' => (string) $booking->booking_reference,
                'venue' => (string) ($booking->tenant?->name ?? ''),
                'court' => (string) ($booking->court?->name ?? ''),
                'starts_at' => $booking->starts_at?->toIso8601String(),
                'status' => (string) $booking->status,
                'amount' => Contract::money($booking->total_amount ?? 0),
            ])
            ->all();
    }

    /**
     * @return list<array<string, mixed>>
     */
    public static function openPlay(int $userId): array
    {
        return OpenPlayParticipant::query()
            ->with('session')
            ->where('user_id', $userId)
            ->orderByDesc('id')
            ->limit(self::LIMIT)
            ->get()
            ->filter(fn (OpenPlayParticipant $row): bool => $row->session !== null)
            ->map(fn (OpenPlayParticipant $row): array => [
                'id' => (string) $row->session->id,
                'title' => (string) $row->session->title,
                'starts_at' => $row->session->starts_at?->toIso8601String(),
                'status' => Contract::openPlayStatus($row->session),
                'registration' => (string) ($row->getAttributes()['status'] ?? ''),
                'games_played' => (int) ($row->games_played ?? 0),
            ])
            ->values()
            ->all();
    }

    /**
     * @return list<array<string, mixed>>
     */
    public static function tournaments(int $userId): array
    {
        return TournamentParticipant::query()
            ->with('tournament')
            ->where(fn (Builder $q): Builder => $q->where('user_id', $userId)->orWhere('partner_id', $userId))
            ->orderByDesc('id')
            ->limit(self::LIMIT)
            ->get()
            ->filter(fn (TournamentParticipant $row): bool => $row->tournament !== null)
            ->map(fn (TournamentParticipant $row): array => [
                'id' => (string) $row->tournament->id,
                'slug' => (string) $row->tournament->slug,
                'name' => (string) $row->tournament->name,
                'starts_at' => $row->tournament->starts_at?->toIso8601String(),
                'status' => CompetitionView::status($row->tournament->status),
                'entry_status' => (string) ($row->status ?: 'registered'),
            ])
            ->values()
            ->all();
    }

    /**
     * @return list<array<string, mixed>>
     */
    public static function hostedSessions(int $userId): array
    {
        return OpenPlaySession::query()
            ->where('host_id', $userId)
            ->orderByDesc('starts_at')
            ->limit(self::LIMIT)
            ->get()
            ->map(fn (OpenPlaySession $session): array => self::session($session))
            ->all();
    }

    /**
     * @return list<array<string, mixed>>
     */
    public static function organizedTournaments(int $userId): array
    {
        return Tournament::query()
            ->where('organizer_id', $userId)
            ->orderByDesc('starts_at')
            ->limit(self::LIMIT)
            ->get()
            ->map(fn (Tournament $tournament): array => self::tournament($tournament))
            ->all();
    }

    /**
     * Sessions and tournaments this organizer runs that haven't started yet.
     *
     * @return list<array<string, mixed>>
     */
    public static function upcomingEvents(int $userId): array
    {
        $sessions = OpenPlaySession::query()
            ->where('host_id', $userId)
            ->where('starts_at', '>', now())
            ->whereNotIn('status', ['cancelled', 'rejected'])
            ->orderBy('starts_at')
            ->limit(self::LIMIT)
            ->get()
            ->map(fn (OpenPlaySession $session): array => self::session($session));
        $tournaments = Tournament::query()
            ->where('organizer_id', $userId)
            ->where('starts_at', '>', now())
            ->where('status', '!=', 'cancelled')
            ->orderBy('starts_at')
            ->limit(self::LIMIT)
            ->get()
            ->map(fn (Tournament $tournament): array => self::tournament($tournament));

        return $sessions->concat($tournaments)->sortBy('starts_at')->take(self::LIMIT)->values()->all();
    }

    /**
     * @return array<string, mixed>
     */
    private static function session(OpenPlaySession $session): array
    {
        return [
            'type' => 'open_play',
            'id' => (string) $session->id,
            'title' => (string) $session->title,
            'starts_at' => $session->starts_at?->toIso8601String(),
            'status' => Contract::openPlayStatus($session),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function tournament(Tournament $tournament): array
    {
        return [
            'type' => 'tournament',
            'id' => (string) $tournament->id,
            'slug' => (string) $tournament->slug,
            'title' => (string) $tournament->name,
            'starts_at' => $tournament->starts_at?->toIso8601String(),
            'status' => CompetitionView::status($tournament->status),
        ];
    }
}
