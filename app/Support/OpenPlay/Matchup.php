<?php

namespace App\Support\OpenPlay;

/**
 * Value object representing a proposed match between two teams.
 */
final readonly class Matchup
{
    /**
     * @param  list<int>  $teamA  Participant IDs for Team A.
     * @param  list<int>  $teamB  Participant IDs for Team B.
     * @param  int|null  $courtId  Suggested court allocation ID.
     * @param  float  $score  Composite quality score (higher = better matchup).
     * @param  list<array{player_a: int, player_b: int, type: string, times: int}>  $warnings  Repeat matchup warnings.
     */
    public function __construct(
        public array $teamA,
        public array $teamB,
        public ?int $courtId = null,
        public float $score = 0.0,
        public array $warnings = [],
    ) {}

    /**
     * Get all participant IDs in this matchup.
     *
     * @return list<int>
     */
    public function allPlayerIds(): array
    {
        return array_values(array_unique(array_merge($this->teamA, $this->teamB)));
    }

    public function teamSize(): int
    {
        return count($this->teamA);
    }

    public function isDoubles(): bool
    {
        return $this->teamSize() === 2;
    }

    public function isSingles(): bool
    {
        return $this->teamSize() === 1;
    }
}
