<?php

namespace App\Services\OpenPlay;

use App\Support\OpenPlay\ParticipantMetrics;

/**
 * Pure computation class that produces a fairness score from participant metrics.
 *
 * Higher score = higher queue priority (should play next).
 *
 * Default weights:
 *   waiting_time:      35%
 *   games_played:      30% (inverse — fewer games = higher score)
 *   partner_diversity:  15%
 *   opponent_diversity: 10%
 *   skill_balance:      10%
 */
class FairnessCalculator
{
    /** @var array<string, float> */
    public const array DEFAULT_WEIGHTS = [
        'waiting_time' => 0.35,
        'games_played' => 0.30,
        'partner_diversity' => 0.15,
        'opponent_diversity' => 0.10,
        'skill_balance' => 0.10,
    ];

    /**
     * Anti-starvation multiplier applied when waiting time exceeds the threshold.
     */
    private const float STARVATION_MULTIPLIER = 1.5;

    /**
     * Calculate a fairness score for a single participant.
     *
     * @param  array<string, float>  $weights  Configurable weights per session.
     * @param  int  $maxWaitSeconds  The maximum waiting time among all participants in the session.
     * @param  int  $maxGamesPlayed  The maximum games played among all participants in the session.
     * @param  float  $avgWaitSeconds  Average waiting time across the session for starvation detection.
     * @return float Score between 0.0 and ~1.5 (can exceed 1.0 with starvation bonus).
     */
    public function calculate(
        array $weights,
        ParticipantMetrics $metrics,
        int $maxWaitSeconds,
        int $maxGamesPlayed,
        float $avgWaitSeconds,
    ): float {
        $w = array_merge(self::DEFAULT_WEIGHTS, $weights);

        $waitingScore = $this->normalizeWaitingTime($metrics->waitingSeconds, $maxWaitSeconds);
        $gamesScore = $this->normalizeGamesPlayed($metrics->gamesPlayed, $maxGamesPlayed);
        $partnerScore = $this->normalizeDiversity($metrics->uniquePartners, $metrics->totalPossiblePartners);
        $opponentScore = $this->normalizeDiversity($metrics->uniqueOpponents, $metrics->totalPossibleOpponents);
        $skillScore = $this->normalizeSkillBalance($metrics->skillRating, $metrics->sessionAvgRating);

        $baseScore = ($w['waiting_time'] * $waitingScore)
            + ($w['games_played'] * $gamesScore)
            + ($w['partner_diversity'] * $partnerScore)
            + ($w['opponent_diversity'] * $opponentScore)
            + ($w['skill_balance'] * $skillScore);

        // Anti-starvation: boost players who have waited more than 2x the average
        if ($avgWaitSeconds > 0 && $metrics->waitingSeconds > ($avgWaitSeconds * 2)) {
            $baseScore *= self::STARVATION_MULTIPLIER;
        }

        return round($baseScore, 4);
    }

    /**
     * Normalize waiting time: longer wait = higher score (0.0 to 1.0).
     */
    private function normalizeWaitingTime(int $seconds, int $maxSeconds): float
    {
        if ($maxSeconds <= 0) {
            return 0.5; // Everyone just joined
        }

        return $seconds / $maxSeconds;
    }

    /**
     * Normalize games played: fewer games = higher score (0.0 to 1.0).
     */
    private function normalizeGamesPlayed(int $gamesPlayed, int $maxGamesPlayed): float
    {
        if ($maxGamesPlayed <= 0) {
            return 1.0; // Nobody has played yet
        }

        return 1.0 - ($gamesPlayed / $maxGamesPlayed);
    }

    /**
     * Normalize diversity: more unique partners/opponents = lower score (need new ones).
     * Returns the inverse ratio — fewer unique = higher priority.
     */
    private function normalizeDiversity(int $uniqueCount, int $totalPossible): float
    {
        if ($totalPossible <= 0) {
            return 1.0; // No possible partners/opponents yet
        }

        // Inverse: players who haven't met many others get higher priority
        return 1.0 - min(1.0, $uniqueCount / $totalPossible);
    }

    /**
     * Normalize skill balance: closer to session average = higher score.
     */
    private function normalizeSkillBalance(?float $rating, ?float $avgRating): float
    {
        if ($rating === null || $avgRating === null || $avgRating <= 0) {
            return 0.5; // Unrated or no session average — neutral priority
        }

        // Max reasonable difference is ~1000 ELO points
        $maxDiff = 1000.0;
        $diff = abs($rating - $avgRating);

        return 1.0 - min(1.0, $diff / $maxDiff);
    }
}
