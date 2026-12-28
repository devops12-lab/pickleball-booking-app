<?php

namespace App\Support\Tournaments;

use App\Models\TournamentCategory;
use App\Models\User;
use App\Services\OpenPlay\SkillGroups;
use App\Support\Compat\CompetitionView;
use App\Support\Compat\Contract;
use Illuminate\Support\Str;

/** Who may enter a division: skill level, rating and gender, for both players of a team. */
final class DivisionEligibility
{
    /**
     * Why these players can't enter together, or null when they can. A missing
     * partner is not a problem here, so the page can check the player first.
     */
    public static function problem(TournamentCategory $division, User $player, ?User $partner = null): ?string
    {
        $problem = self::playerProblem($division, $player, 'Your', 'you');

        if ($problem !== null || $partner === null) {
            return $problem;
        }

        $problem = self::playerProblem($division, $partner, "{$partner->name}'s", (string) $partner->name);

        if ($problem !== null) {
            return $problem;
        }

        return $division->gender_rule === 'mixed' && self::gender($player) === self::gender($partner)
            ? "{$division->name} is mixed doubles: one man and one woman on each team."
            : null;
    }

    private static function playerProblem(TournamentCategory $division, User $player, string $owner, string $name): ?string
    {
        $levels = $division->levels ?? [];
        $level = $player->playerProfile?->skill_level;

        if ($levels !== [] && ! in_array($level, $levels, true)) {
            $allowed = collect($levels)->map(fn (string $item): string => Str::ucfirst($item))->join(', ', ' and ');

            return in_array($level, SkillGroups::LEVELS, true)
                ? "{$division->name} is for {$allowed} players. {$owner} profile says ".Str::ucfirst($level).'.'
                : "{$division->name} is for {$allowed} players. Set a skill level in {$owner} profile first.";
        }

        $rating = CompetitionView::ratingFor((int) $player->id, (string) $division->match_type);

        if ($division->min_rating !== null && $rating < $division->min_rating) {
            return "{$division->name} needs a rating of {$division->min_rating} or more. {$owner} rating is {$rating}.";
        }

        if ($division->max_rating !== null && $rating > $division->max_rating) {
            return "{$division->name} takes ratings up to {$division->max_rating}. {$owner} rating is {$rating}.";
        }

        if ($division->gender_rule === 'open') {
            return null;
        }

        $gender = self::gender($player);

        if ($gender === null) {
            return "{$division->name} checks gender. Add it to {$owner} profile first.";
        }

        return match ([$division->gender_rule, $gender]) {
            ['men', 'female'] => "{$division->name} is for men, so {$name} can't enter it.",
            ['women', 'male'] => "{$division->name} is for women, so {$name} can't enter it.",
            default => null,
        };
    }

    private static function gender(User $player): ?string
    {
        return Contract::normalizeGender($player->gender);
    }
}
