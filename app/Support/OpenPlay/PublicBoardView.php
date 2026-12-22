<?php

namespace App\Support\OpenPlay;

use App\Enums\CompetitionStage;
use App\Models\OpenPlayMatch;
use App\Models\OpenPlaySession;
use App\Services\OpenPlay\CourtAllocator;
use App\Services\OpenPlay\MatchLifecycleManager;
use App\Services\OpenPlay\PlayoffBracketEngine;

/**
 * Sanitized public payload for the live viewing page.
 *
 * Strips sensitive data (player details, fairness scores) while preserving
 * the live scoring experience for spectators.
 */
class PublicBoardView
{
    public function __construct(
        private readonly CourtAllocator $courtAllocator,
        private readonly MatchLifecycleManager $matchLifecycleManager,
    ) {}

    /**
     * Build the public live view payload.
     *
     * @return array<string, mixed>
     */
    public function build(OpenPlaySession $session, bool $showQueue = true): array
    {
        $session->loadMissing([
            'participants.user.playerProfile',
            'matches',
            'courts',
            'court',
        ]);

        return [
            'session' => $this->sessionInfo($session),
            'courts' => $this->liveCourts($session),
            'up_next' => $this->upNext($session),
            'queue' => $showQueue ? $this->publicQueue($session) : null,
            'standings' => $this->publicStandings($session),
            'recent_results' => $this->recentResults($session),
            'playoffs' => app(PlayoffBracketEngine::class)->bracketPayload($session),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function sessionInfo(OpenPlaySession $session): array
    {
        return [
            'title' => (string) $session->title,
            'status' => $session->status->value,
            'status_label' => $session->status->label(),
            'competition_stage' => $session->competitionStage()->value,
            'play_mode' => $session->play_mode ?? 'doubles',
            'starts_at' => $session->starts_at?->toIso8601String(),
            'ends_at' => $session->ends_at?->toIso8601String(),
            'participant_count' => $session->participants
                ->whereNotIn('status', ['cancelled', 'no_show'])
                ->count(),
            'is_live' => $session->status->isActive(),
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function liveCourts(OpenPlaySession $session): array
    {
        $allocations = $this->courtAllocator->getCourtStatus($session);

        return $allocations->map(function ($allocation) {
            $matchData = null;

            if ($allocation->currentMatch !== null) {
                $match = $allocation->currentMatch;
                $matchData = [
                    'team_a' => $this->publicTeam($match, 'team_a'),
                    'team_b' => $this->publicTeam($match, 'team_b'),
                    'score' => $match->score,
                    'status' => $match->status->value,
                    'started_at' => $match->started_at?->toIso8601String(),
                ];

                $liveState = $this->matchLifecycleManager->getMatchState($match);
                if ($liveState !== null) {
                    $matchData['live_score'] = $liveState['score'] ?? null;
                    $matchData['serving'] = $liveState['serving'] ?? null;
                }
            }

            return [
                'court_name' => (string) ($allocation->court?->name ?? 'Court'),
                'status' => $allocation->status->value,
                'current_match' => $matchData,
            ];
        })->values()->all();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function upNext(OpenPlaySession $session): array
    {
        $stage = $session->competitionStage();

        if ($stage === CompetitionStage::Completed) {
            return [];
        }

        // A match that already sits on a court is the present match, not an upcoming one.
        $onCourtMatchIds = $this->courtAllocator->getCourtStatus($session)
            ->pluck('current_match_id')
            ->filter()
            ->map(fn ($id): int => (int) $id)
            ->all();

        $query = $session->matches()
            ->whereIn('status', ['generated', 'reserved', 'called', 'court_assigned', 'ready'])
            ->whereNotIn('id', $onCourtMatchIds);

        if ($stage === CompetitionStage::Playoffs) {
            $query
                ->where('stage', 'playoff')
                ->where('is_bye', false)
                ->orderByRaw('case when queued_next_at is null then 1 else 0 end')
                ->orderBy('queued_next_at')
                ->orderBy('round_number')
                ->orderBy('slot_index');
        } else {
            $query
                ->where(function ($q): void {
                    $q->where('stage', 'qualifying')->orWhereNull('stage');
                })
                // A match called while every court was busy goes first.
                ->orderByRaw('case when queued_next_at is null then 1 else 0 end')
                ->orderBy('queued_next_at')
                ->orderBy('created_at');
        }

        return $query
            ->get()
            ->filter(fn (OpenPlayMatch $match): bool => ! empty($match->team_a) && ! empty($match->team_b))
            ->take(8)
            ->map(fn (OpenPlayMatch $match) => [
                'team_a' => $this->publicTeam($match, 'team_a'),
                'team_b' => $this->publicTeam($match, 'team_b'),
                'round_name' => $match->round_name,
                'status' => $match->status->value,
            ])
            ->values()
            ->all();
    }

    /**
     * @return array{count: int, names: list<string>}
     */
    private function publicQueue(OpenPlaySession $session): array
    {
        $waiting = $session->participants
            ->where('participant_state', 'waiting')
            ->sortBy('queue_since')
            ->values();

        return [
            'count' => $waiting->count(),
            'names' => $waiting->map(fn ($p) => (string) ($p->user?->name ?? 'Player'))->all(),
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function publicStandings(OpenPlaySession $session): array
    {
        $completedMatches = $session->matches()
            ->where('status', 'completed')
            ->get();

        $winsMap = [];
        $gamesMap = [];

        foreach ($completedMatches as $match) {
            $winnerIds = $match->winner_side === 0
                ? ($match->team_a ?? [])
                : ($match->team_b ?? []);
            $allIds = array_merge($match->team_a ?? [], $match->team_b ?? []);

            foreach ($allIds as $id) {
                $gamesMap[(int) $id] = ($gamesMap[(int) $id] ?? 0) + 1;
            }
            foreach ($winnerIds as $id) {
                $winsMap[(int) $id] = ($winsMap[(int) $id] ?? 0) + 1;
            }
        }

        $participants = $session->participants->keyBy('id');

        return collect($gamesMap)
            ->map(function (int $games, int $pid) use ($winsMap, $participants) {
                $p = $participants->get($pid);
                if ($p === null) {
                    return null;
                }

                return [
                    'name' => (string) ($p->user?->name ?? 'Player'),
                    'games' => $games,
                    'wins' => $winsMap[$pid] ?? 0,
                ];
            })
            ->filter()
            ->sortByDesc('wins')
            ->values()
            ->all();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function recentResults(OpenPlaySession $session): array
    {
        return $session->matches()
            ->where('status', 'completed')
            ->orderByDesc('ended_at')
            ->limit(5)
            ->get()
            ->map(fn (OpenPlayMatch $match) => [
                'team_a' => $this->publicTeam($match, 'team_a'),
                'team_b' => $this->publicTeam($match, 'team_b'),
                'score' => $match->score,
                'winner_side' => $match->winner_side,
            ])
            ->values()
            ->all();
    }

    /**
     * @return list<string>
     */
    private function publicTeam(OpenPlayMatch $match, string $teamKey): array
    {
        $ids = $match->{$teamKey} ?? [];
        $session = $match->session;
        $session?->loadMissing('participants.user');
        $participants = $session?->participants->keyBy('id') ?? collect();

        return collect($ids)
            ->map(fn ($id) => (string) ($participants->get((int) $id)?->user?->name ?? 'Player'))
            ->values()
            ->all();
    }
}
