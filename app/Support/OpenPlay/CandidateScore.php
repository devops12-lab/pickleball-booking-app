<?php

namespace App\Support\OpenPlay;

/**
 * Value object holding the sub-scores for a candidate matchup evaluation.
 */
final readonly class CandidateScore
{
    public function __construct(
        public float $skillBalance,
        public float $partnerRepeatPenalty,
        public float $opponentRepeatPenalty,
        public float $fairnessScore,
    ) {}

    /**
     * Combined quality score. Lower penalties and higher balance = better matchup.
     */
    public function total(): float
    {
        return $this->skillBalance
            + $this->fairnessScore
            - $this->partnerRepeatPenalty
            - $this->opponentRepeatPenalty;
    }
}
