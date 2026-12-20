<?php

namespace App\Support\OpenPlay;

/**
 * Value object holding the raw metrics for a participant used by the fairness calculator.
 */
final readonly class ParticipantMetrics
{
    public function __construct(
        public int $waitingSeconds,
        public int $gamesPlayed,
        public int $uniquePartners,
        public int $totalPossiblePartners,
        public int $uniqueOpponents,
        public int $totalPossibleOpponents,
        public ?float $skillRating,
        public ?float $sessionAvgRating,
    ) {}
}
