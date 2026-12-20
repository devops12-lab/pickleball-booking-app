<?php

namespace App\Services\OpenPlay\Strategies;

use App\Models\OpenPlayParticipant;
use App\Models\OpenPlaySession;
use Illuminate\Support\Collection;

/**
 * Skill-Based Rotation: group players by rating band, then apply fair queue within bands.
 * Unrated players are placed in a default band.
 */
class SkillBasedStrategy extends FairQueueStrategy
{
    /** Default skill bands for grouping. */
    private const array DEFAULT_BANDS = [
        'beginner' => [0, 2.5],
        'intermediate' => [2.5, 3.5],
        'advanced' => [3.5, 4.5],
        'pro' => [4.5, 10.0],
    ];

    public function generateMatchups(
        OpenPlaySession $session,
        Collection $rankedQueue,
        int $availableCourts,
    ): Collection {
        $matchups = collect();
        $usedPlayerIds = [];
        $playMode = $session->play_mode ?? 'doubles';
        $playersPerMatch = $playMode === 'singles' ? 2 : 4;

        // Group by skill level
        $bands = $this->groupBySkillBand($rankedQueue);

        // Try to fill courts from each band, largest bands first
        $bands = $bands->sortByDesc(fn (Collection $group) => $group->count());

        foreach ($bands as $band) {
            if ($matchups->count() >= $availableCourts) {
                break;
            }

            $available = $band->reject(
                fn (OpenPlayParticipant $p) => in_array((int) $p->id, $usedPlayerIds, true)
            );

            if ($available->count() < $playersPerMatch) {
                continue;
            }

            $remaining = $availableCourts - $matchups->count();
            $bandMatchups = parent::generateMatchups($session, $available, $remaining);

            foreach ($bandMatchups as $matchup) {
                $matchups->push($matchup);
                $usedPlayerIds = array_merge($usedPlayerIds, $matchup->allPlayerIds());
            }
        }

        // If still have courts available, mix bands
        $remaining = $availableCourts - $matchups->count();
        if ($remaining > 0) {
            $available = $rankedQueue->reject(
                fn (OpenPlayParticipant $p) => in_array((int) $p->id, $usedPlayerIds, true)
            );

            $mixedMatchups = parent::generateMatchups($session, $available, $remaining);
            $matchups = $matchups->merge($mixedMatchups);
        }

        return $matchups;
    }

    /**
     * Group participants into skill bands based on their profile skill level.
     *
     * @param  Collection<int, OpenPlayParticipant>  $participants
     * @return Collection<string, Collection<int, OpenPlayParticipant>>
     */
    private function groupBySkillBand(Collection $participants): Collection
    {
        return $participants->groupBy(function (OpenPlayParticipant $p): string {
            // Use the session's skill_level if available on the user relationship
            $user = $p->relationLoaded('user') ? $p->user : null;
            $level = $user?->playerProfile?->skill_level ?? 'unrated';

            return match ($level) {
                'beginner', 'novice' => 'beginner',
                'intermediate' => 'intermediate',
                'advanced' => 'advanced',
                'pro' => 'pro',
                default => 'unrated',
            };
        });
    }
}
