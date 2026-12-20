<?php

namespace App\Contracts\OpenPlay;

use App\Models\OpenPlayParticipant;
use App\Models\OpenPlaySession;
use App\Support\OpenPlay\Matchup;
use Illuminate\Support\Collection;

/**
 * Contract for rotation-specific matchmaking strategies.
 *
 * Each strategy receives the ranked queue and returns proposed matchups.
 */
interface MatchmakingStrategy
{
    /**
     * Generate matchup proposals for available courts.
     *
     * @param  Collection<int, OpenPlayParticipant>  $rankedQueue  Participants ordered by fairness score.
     * @param  int  $availableCourts  Number of courts needing a match.
     * @return Collection<int, Matchup>
     */
    public function generateMatchups(
        OpenPlaySession $session,
        Collection $rankedQueue,
        int $availableCourts,
    ): Collection;
}
