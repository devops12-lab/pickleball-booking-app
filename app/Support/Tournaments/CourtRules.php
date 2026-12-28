<?php

namespace App\Support\Tournaments;

use App\Models\Court;
use App\Models\Tournament;
use App\Models\TournamentCategory;
use App\Models\TournamentMatch;
use App\Services\OpenPlay\SkillGroups;
use Illuminate\Support\Collection;

/**
 * Which matches each court of a tournament takes. A court can be kept for some
 * divisions, categories, skill levels, rounds or stages, or be closed. An empty
 * choice means "any", and a tournament without rules uses every court.
 *
 * @phpstan-type Rule array{court_id: int, open: bool, division_ids: list<int>, categories: list<string>, levels: list<string>, stages: list<string>, rounds: list<int>}
 */
final class CourtRules
{
    /** @var array<string, string> */
    public const array STAGES = [
        'group' => 'group matches',
        'early_rounds' => 'early rounds',
        'quarterfinals' => 'quarterfinals',
        'semifinals' => 'semifinals',
        'finals' => 'finals',
        'losers' => 'losers bracket',
    ];

    public const int MAX_ROUND = 31;

    /**
     * @param  list<int>  $courtIds
     * @param  Collection<int, Rule>  $rules  keyed by court id
     */
    private function __construct(private readonly array $courtIds, private readonly Collection $rules) {}

    /**
     * @param  list<array<string, mixed>>|null  $rules  checked instead of the saved ones
     */
    public static function of(Tournament $tournament, ?array $rules = null): self
    {
        $courtIds = is_array($tournament->court_ids) ? array_values(array_map('intval', $tournament->court_ids)) : [];

        if ($courtIds === []) {
            $courtIds = Court::query()
                ->where('tenant_id', $tournament->venue_id ?? $tournament->tenant_id)
                ->orderBy('id')
                ->pluck('id')
                ->map(fn ($id): int => (int) $id)
                ->all();
        }

        return new self($courtIds, collect($rules ?? $tournament->court_rules ?? [])
            ->keyBy(fn (array $rule): int => (int) $rule['court_id'])
            ->only($courtIds));
    }

    public function isEmpty(): bool
    {
        return $this->rules->isEmpty();
    }

    /**
     * @return list<int>
     */
    public function courtIds(): array
    {
        return $this->courtIds;
    }

    /** Whether the court takes any match at all. */
    public function isOpen(int $courtId): bool
    {
        return in_array($courtId, $this->courtIds, true) && ($this->rules->get($courtId)['open'] ?? true);
    }

    public function allows(int $courtId, ?TournamentCategory $division, string $stage, int $round): bool
    {
        if (! $this->isOpen($courtId)) {
            return false;
        }

        $rule = $this->rules->get($courtId);

        return $rule === null || (
            self::matches($rule['division_ids'], [(int) $division?->id])
            && self::matches($rule['categories'], [(string) $division?->gender_rule])
            // A division for several levels needs a court that takes all of them.
            && self::matches($rule['levels'], $division?->levels ?? SkillGroups::LEVELS)
            && self::matches($rule['stages'], [$stage])
            && self::matches($rule['rounds'], [$round])
        );
    }

    /**
     * Courts for this kind of match. A court kept for the stage or the round
     * comes before one that takes anything, so finals go to the finals court.
     *
     * @return list<int>
     */
    public function courtsFor(?TournamentCategory $division, string $stage, int $round): array
    {
        $allowed = array_values(array_filter(
            $this->courtIds,
            fn (int $courtId): bool => $this->allows($courtId, $division, $stage, $round),
        ));
        $kept = array_values(array_filter($allowed, function (int $courtId): bool {
            $rule = $this->rules->get($courtId);

            return $rule !== null && ($rule['stages'] !== [] || $rule['rounds'] !== []);
        }));

        return $kept === [] ? $allowed : $kept;
    }

    /**
     * Kinds of match no court takes, in words, or null when all are covered.
     *
     * @param  list<array{division: TournamentCategory|null, format: string, entries: int, pools: int|null}>  $draws
     */
    public function gap(array $draws): ?string
    {
        if ($this->isEmpty()) {
            return null;
        }

        foreach ($draws as $draw) {
            foreach (DrawFormats::kinds($draw['format'], $draw['entries'], $draw['pools']) as [$stage, $round]) {
                if ($this->courtsFor($draw['division'], $stage, $round) === []) {
                    $where = self::STAGES[$stage].(in_array($stage, ['group', 'early_rounds', 'losers'], true) ? " (round {$round})" : '');

                    return "No open court takes the {$where}".($draw['division'] === null ? '' : " of {$draw['division']->name}")
                        .'. Change the court rules.';
                }
            }
        }

        return null;
    }

    /**
     * The stage of a match in the draw. `$rounds` is the last round of the
     * winners bracket it belongs to.
     */
    public static function stageOf(TournamentMatch $match, int $rounds, bool $isDouble): string
    {
        return $match->stage === 'knockout'
            ? DrawFormats::knockoutStage((string) ($match->bracket_side ?? 'winners'), (int) $match->round_number, $rounds, $isDouble)
            : 'group';
    }

    /**
     * @param  list<int|string>  $chosen
     * @param  list<int|string>  $needed
     */
    private static function matches(array $chosen, array $needed): bool
    {
        return $chosen === [] || array_diff($needed, $chosen) === [];
    }
}
