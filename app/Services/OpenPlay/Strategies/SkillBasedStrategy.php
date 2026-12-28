<?php

namespace App\Services\OpenPlay\Strategies;

use App\Models\OpenPlayGroup;
use App\Models\OpenPlayParticipant;
use App\Models\OpenPlaySession;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;

/**
 * Skill-Based Rotation: group players by rating band, then apply fair queue within bands.
 * Unrated players are placed in a default band. Bands never share a match unless
 * the host allows mixed skill for the session; a host can still add one by hand.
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
        ?OpenPlayGroup $group = null,
    ): Collection {
        $matchups = collect();
        $usedPlayerIds = [];
        $playMode = $session->play_mode ?? 'doubles';
        $playersPerMatch = $playMode === 'singles' ? 2 : 4;

        // The queue arrives without profiles, and the level is on the profile.
        (new EloquentCollection($rankedQueue->all()))->loadMissing('user.playerProfile');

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
            $bandMatchups = parent::generateMatchups($session, $available, $remaining, $group);

            foreach ($bandMatchups as $matchup) {
                $matchups->push($matchup);
                $usedPlayerIds = array_merge($usedPlayerIds, $matchup->allPlayerIds());
            }
        }

        // Mix bands on the courts left over only when the host allows it.
        $remaining = $availableCourts - $matchups->count();
        if ($remaining > 0 && self::allowsMixedSkill($session)) {
            $available = $rankedQueue->reject(
                fn (OpenPlayParticipant $p) => in_array((int) $p->id, $usedPlayerIds, true)
            );

            $mixedMatchups = parent::generateMatchups($session, $available, $remaining, $group);
            $matchups = $matchups->merge($mixedMatchups);
        }

        return $matchups;
    }

    public static function allowsMixedSkill(OpenPlaySession $session): bool
    {
        return (bool) data_get($session->settings, 'allow_mixed_skill', false);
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
            $level = $p->user?->playerProfile?->skill_level ?? 'unrated';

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
