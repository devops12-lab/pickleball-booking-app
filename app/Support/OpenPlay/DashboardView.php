<?php

namespace App\Support\OpenPlay;

use App\Enums\ParticipantState;
use App\Models\OpenPlayMatch;
use App\Models\OpenPlaySession;
use App\Services\OpenPlay\CourtAllocator;
use App\Services\OpenPlay\MatchLifecycleManager;
use App\Services\OpenPlay\QueueManager;
use App\Support\Compat\QueueView;

/**
 * Assembles the consolidated dashboard payload for the session management UI.
 *
 * Composes data from QueueView, CourtAllocator, active match states,
 * and standings to produce a single response for the dashboard endpoint.
 */
class DashboardView
{
    public function __construct(
        private readonly QueueManager $queueManager,
        private readonly CourtAllocator $courtAllocator,
        private readonly MatchLifecycleManager $matchLifecycleManager,
    ) {}

    /**
     * Build the full dashboard state for a session.
     *
     * @return array<string, mixed>
     */
    public function build(OpenPlaySession $session): array
    {
        $session->loadMissing([
            'participants.user.playerProfile',
            'matches',
            'courts',
            'court',
        ]);

        return [
            'session' => $this->sessionSummary($session),
            'courts' => $this->courtStatus($session),
            'up_next' => $this->upNextMatches($session),
            'queue' => $this->queueState($session),
            'standings' => $this->standings($session),
            'recent_matches' => $this->recentMatches($session),
            'timer' => $this->timer($session),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function sessionSummary(OpenPlaySession $session): array
    {
        return [
            'id' => (string) $session->id,
            'title' => (string) $session->title,
            'status' => $session->status->value,
            'status_label' => $session->status->label(),
            'play_mode' => $session->play_mode ?? 'doubles',
            'players_per_match' => ($session->play_mode ?? 'doubles') === 'singles' ? 2 : 4,
            'match_format' => $session->match_format ?? 'random',
            'rotation_strategy_label' => $session->rotationStrategy()->label(),
            'starts_at' => $session->starts_at?->toIso8601String(),
            'ends_at' => $session->ends_at?->toIso8601String(),
            'participant_count' => $session->participants
                ->whereNotIn('status', ['cancelled', 'no_show'])
                ->count(),
            'max_participants' => $session->max_participants,
            'queue_version' => (int) $session->queue_version,
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function courtStatus(OpenPlaySession $session): array
    {
        $allocations = $this->courtAllocator->getCourtStatus($session);

        return $allocations->map(function ($allocation) use ($session) {
            $matchData = null;

            if ($allocation->currentMatch !== null) {
                $match = $allocation->currentMatch;
                $matchData = [
                    'id' => (string) $match->id,
                    'game_match_id' => $match->match_id ? (string) $match->match_id : null,
                    'team_a' => $this->formatTeam($match, 'team_a', $session),
                    'team_b' => $this->formatTeam($match, 'team_b', $session),
                    'score' => $match->score,
                    'status' => $match->status->value,
                    'started_at' => $match->started_at?->toIso8601String(),
                    'duration_minutes' => $match->started_at
                        ? (int) now()->diffInMinutes($match->started_at)
                        : null,
                ];

                // Add live scoring state if available
                $liveState = $this->matchLifecycleManager->getMatchState($match);
                if ($liveState !== null) {
                    $matchData['live_state'] = $liveState;
                }
            }

            return [
                'court_id' => (string) $allocation->court_id,
                'court_name' => (string) ($allocation->court?->name ?? 'Court'),
                'status' => $allocation->status->value,
                'current_match' => $matchData,
            ];
        })->values()->all();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function upNextMatches(OpenPlaySession $session): array
    {
        // A match that already sits on a court is the present match, not an upcoming one.
        $onCourtMatchIds = $this->courtAllocator->getCourtStatus($session)
            ->pluck('current_match_id')
            ->filter()
            ->map(fn ($id): int => (int) $id)
            ->all();

        return $session->matches()
            ->whereIn('status', ['generated', 'reserved', 'called', 'court_assigned', 'ready'])
            ->whereNotIn('id', $onCourtMatchIds)
            // A match called while every court was busy goes first.
            ->orderByRaw('case when queued_next_at is null then 1 else 0 end')
            ->orderBy('queued_next_at')
            ->orderBy('created_at')
            ->limit(8)
            ->get()
            ->map(fn (OpenPlayMatch $match) => [
                'id' => (string) $match->id,
                'team_a' => $this->formatTeam($match, 'team_a', $session),
                'team_b' => $this->formatTeam($match, 'team_b', $session),
                'status' => $match->status->value,
                'court_id' => $match->court_id ? (string) $match->court_id : null,
                'created_at' => $match->created_at?->toIso8601String(),
            ])
            ->values()
            ->all();
    }

    /**
     * @return array<string, mixed>
     */
    private function queueState(OpenPlaySession $session): array
    {
        $ranked = $this->queueManager->rankQueue($session);
        $rankedIds = $ranked->pluck('id')->map(fn ($id): int => (int) $id)->all();

        $activeMatches = $session->matches()
            ->whereIn('status', ['generated', 'reserved', 'called', 'court_assigned', 'ready', 'in_progress', 'paused'])
            ->get();

        $matchByParticipant = [];
        foreach ($activeMatches as $match) {
            foreach ($match->allPlayerIds() as $participantId) {
                $matchByParticipant[(int) $participantId] = $match;
            }
        }

        $participantEntry = function ($p, int $position) use ($matchByParticipant): array {
            $state = $p->participant_state;
            $since = $p->queue_since ?? $p->created_at ?? now();
            $match = $matchByParticipant[(int) $p->id] ?? null;

            return [
                'participant_id' => (string) $p->id,
                'player' => QueueView::player($p),
                'position' => $position,
                'state' => $state?->value ?? (string) $p->status,
                'state_label' => $state?->label() ?? ucfirst((string) $p->status),
                'games_played' => (int) $p->games_played,
                'fairness_score' => round((float) $p->fairness_score, 4),
                'waiting_since' => $since->toIso8601String(),
                'waiting_minutes' => $position > 0 ? (int) max(0, now()->diffInMinutes($since)) : 0,
                'last_played_at' => $p->last_played_at?->toIso8601String(),
                'consecutive_sits' => (int) $p->consecutive_sits,
                'unique_partners_count' => (int) $p->unique_partners_count,
                'unique_opponents_count' => (int) $p->unique_opponents_count,
                'match_id' => $match?->id ? (string) $match->id : null,
                'match_status' => $match?->status?->value,
                'court_id' => $match?->court_id ? (string) $match->court_id : null,
            ];
        };

        $entries = $ranked->values()
            ->map(fn ($p, int $index): array => $participantEntry($p, $index + 1))
            ->all();

        $activeStates = [
            ParticipantState::Reserved->value,
            ParticipantState::Called->value,
            ParticipantState::OnCourt->value,
            ParticipantState::Playing->value,
            ParticipantState::Resting->value,
            ParticipantState::Unavailable->value,
            ParticipantState::CheckedIn->value,
        ];

        foreach ($session->participants as $participant) {
            if (in_array((int) $participant->id, $rankedIds, true)) {
                continue;
            }

            $state = $participant->participant_state?->value ?? (string) $participant->status;
            if (in_array($state, $activeStates, true)) {
                $entries[] = $participantEntry($participant, 0);
            }
        }

        $waitMinutes = $ranked->map(function ($p): int {
            $since = $p->queue_since ?? $p->created_at ?? now();

            return (int) max(0, now()->diffInMinutes($since));
        });

        return [
            'total_waiting' => $ranked->count(),
            'avg_wait_minutes' => round($waitMinutes->avg() ?: 0, 1),
            'longest_wait_minutes' => (int) ($waitMinutes->max() ?: 0),
            'participants' => $entries,
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function standings(OpenPlaySession $session): array
    {
        $participants = $session->participants
            ->filter(fn ($p) => in_array($p->participant_state?->value ?? $p->status, [
                ParticipantState::Waiting->value,
                ParticipantState::Playing->value,
                ParticipantState::Resting->value,
                ParticipantState::Reserved->value,
                ParticipantState::Called->value,
                ParticipantState::OnCourt->value,
                ParticipantState::CheckedIn->value,
                ParticipantState::CheckedOut->value,
            ]));

        // Count wins from completed matches
        ['wins' => $winsMap, 'losses' => $lossesMap] = StandingsTally::forSession($session);

        return $participants
            ->map(function ($p) use ($winsMap, $lossesMap) {
                $pid = (int) $p->id;
                $wins = $winsMap[$pid] ?? 0;
                $losses = $lossesMap[$pid] ?? 0;
                $games = (int) $p->games_played;

                return [
                    'participant_id' => (string) $p->id,
                    'player' => QueueView::player($p),
                    'games' => $games,
                    'wins' => $wins,
                    'losses' => $losses,
                    'win_pct' => $games > 0 ? round($wins / $games * 100, 1) : 0.0,
                ];
            })
            ->sortByDesc('wins')
            ->values()
            ->all();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function recentMatches(OpenPlaySession $session): array
    {
        return $session->matches()
            ->where('status', 'completed')
            ->orderByDesc('ended_at')
            ->limit(5)
            ->get()
            ->map(fn (OpenPlayMatch $match) => [
                'id' => (string) $match->id,
                'team_a' => $this->formatTeam($match, 'team_a', $session),
                'team_b' => $this->formatTeam($match, 'team_b', $session),
                'score' => $match->score,
                'winner_side' => $match->winner_side,
                'ended_at' => $match->ended_at?->toIso8601String(),
            ])
            ->values()
            ->all();
    }

    /**
     * @return array{elapsed_minutes: int|null, remaining_minutes: int|null}
     */
    private function timer(OpenPlaySession $session): array
    {
        $elapsed = null;
        $remaining = null;

        if ($session->starts_at !== null && $session->status->isActive()) {
            $elapsed = (int) $session->starts_at->diffInMinutes(now());

            if ($session->ends_at !== null) {
                $remaining = max(0, (int) now()->diffInMinutes($session->ends_at, false));
            }
        }

        return [
            'elapsed_minutes' => $elapsed,
            'remaining_minutes' => $remaining,
        ];
    }

    /**
     * Format team player IDs into player arrays.
     *
     * @return list<array<string, mixed>>
     */
    private function formatTeam(OpenPlayMatch $match, string $teamKey, OpenPlaySession $session): array
    {
        $ids = $match->{$teamKey} ?? [];

        if (! $session->relationLoaded('participants')) {
            $session->loadMissing('participants.user.playerProfile');
        }

        $participants = $session->participants->keyBy('id');

        return collect($ids)
            ->map(function ($id) use ($participants) {
                $p = $participants->get((int) $id);

                return $p !== null ? QueueView::player($p) : null;
            })
            ->filter()
            ->values()
            ->all();
    }
}
