<?php

namespace App\Support\OpenPlay;

use App\Enums\MatchLifecycleStatus;
use App\Models\OpenPlayMatch;
use App\Models\OpenPlaySession;

/**
 * How long someone joining a line now would wait, from how long this session's
 * matches have really taken. Nothing is guessed before a few matches are done.
 */
final class WaitEstimate
{
    private const int ENOUGH_MATCHES = 3;

    private function __construct(private readonly ?float $matchMinutes, private readonly int $playersPerMatch) {}

    public static function for(OpenPlaySession $session): self
    {
        $minutes = $session->matches()
            ->where('status', MatchLifecycleStatus::Completed->value)
            ->whereNotNull('started_at')
            ->whereNotNull('ended_at')
            ->latest('ended_at')
            ->limit(20)
            ->get(['id', 'started_at', 'ended_at'])
            ->map(fn (OpenPlayMatch $match): float => abs($match->started_at->diffInMinutes($match->ended_at)));

        return new self(
            $minutes->count() < self::ENOUGH_MATCHES ? null : (float) $minutes->avg(),
            GroupPlayoffs::isSingles($session) ? 2 : 4,
        );
    }

    /** @param  list<int>  $courtIds */
    public function minutes(int $waiting, array $courtIds): ?int
    {
        if ($this->matchMinutes === null || $courtIds === []) {
            return null;
        }

        $matchesAhead = intdiv($waiting, $this->playersPerMatch);

        return (int) ceil($matchesAhead / count($courtIds) * $this->matchMinutes);
    }
}
