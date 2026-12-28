<?php

namespace App\Services\Tournaments;

use App\Models\GameMatch;
use App\Models\Tournament;
use App\Models\TournamentMatch;
use App\Models\User;
use App\Services\AuditLogService;
use App\Services\OpenPlay\SkillGroups;
use App\Services\UmpireAssignmentManager;
use App\Support\Compat\CompetitionView;
use App\Support\Compat\TournamentDraw;
use App\Support\Tournaments\CourtRules;
use App\Support\Tournaments\Divisions;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * What each court of a tournament takes, and which court a match is played on.
 * Only matches that haven't started ever move.
 *
 * @phpstan-import-type Rule from CourtRules
 */
class TournamentCourts
{
    public function __construct(
        private readonly TournamentDivisions $divisions,
        private readonly UmpireAssignmentManager $umpires,
        private readonly AuditLogService $auditLog,
    ) {}

    /**
     * Check court rules. A new tournament has no ids yet, so its form sends
     * positions in its own lists of courts and divisions instead.
     *
     * @param  list<int>  $courts  the court ids, or positions, that can be named
     * @param  list<int>  $divisions  the division ids, or positions, that can be named
     * @return array{errors: array<string, list<string>>, rules: list<Rule>}
     */
    public function read(mixed $input, array $courts, array $divisions): array
    {
        $validator = Validator::make(['court_rules' => $input], [
            'court_rules' => ['array', 'max:'.max(1, count($courts))],
            'court_rules.*' => ['array'],
            'court_rules.*.court_id' => ['required', 'integer', 'distinct', Rule::in($courts)],
            'court_rules.*.open' => ['nullable', 'boolean'],
            'court_rules.*.division_ids' => ['nullable', 'array'],
            'court_rules.*.division_ids.*' => ['integer', Rule::in($divisions)],
            'court_rules.*.categories' => ['nullable', 'array'],
            'court_rules.*.categories.*' => [Rule::in(Divisions::GENDER_RULES)],
            'court_rules.*.levels' => ['nullable', 'array'],
            'court_rules.*.levels.*' => [Rule::in(SkillGroups::LEVELS)],
            'court_rules.*.stages' => ['nullable', 'array'],
            'court_rules.*.stages.*' => [Rule::in(array_keys(CourtRules::STAGES))],
            'court_rules.*.rounds' => ['nullable', 'array'],
            'court_rules.*.rounds.*' => ['integer', 'min:1', 'max:'.CourtRules::MAX_ROUND],
        ], [
            'court_rules.*.court_id.*' => "Choose one of the tournament's courts.",
            'court_rules.*.division_ids.*.*' => "Choose from the tournament's divisions.",
        ]);

        if ($validator->fails()) {
            return ['errors' => $validator->errors()->toArray(), 'rules' => []];
        }

        $ints = fn (mixed $list): array => array_values(array_unique(array_map('intval', $list ?? [])));
        $rules = array_map(fn (array $rule): array => [
            'court_id' => (int) $rule['court_id'],
            'open' => (bool) ($rule['open'] ?? true),
            'division_ids' => $ints($rule['division_ids'] ?? []),
            'categories' => array_values(array_unique($rule['categories'] ?? [])),
            'levels' => array_values(array_intersect(SkillGroups::LEVELS, $rule['levels'] ?? [])),
            'stages' => array_values(array_intersect(array_keys(CourtRules::STAGES), $rule['stages'] ?? [])),
            'rounds' => $ints($rule['rounds'] ?? []),
        ], array_values(is_array($input) ? $input : []));

        // A court that takes anything needs no rule.
        return ['errors' => [], 'rules' => array_values(array_filter($rules, fn (array $rule): bool => ! $rule['open']
            || $rule['division_ids'] !== [] || $rule['categories'] !== [] || $rule['levels'] !== []
            || $rule['stages'] !== [] || $rule['rounds'] !== []))];
    }

    /**
     * Rules written with positions, now that the courts and divisions have ids.
     *
     * @param  list<Rule>  $rules
     * @param  list<int>  $courtIds
     * @param  list<int>  $divisionIds
     * @return list<Rule>
     */
    public function withIds(array $rules, array $courtIds, array $divisionIds): array
    {
        return array_map(fn (array $rule): array => [
            ...$rule,
            'court_id' => (int) $courtIds[$rule['court_id']],
            'division_ids' => array_map(fn (int $position): int => (int) $divisionIds[$position], $rule['division_ids']),
        ], $rules);
    }

    /**
     * Refuse rules that leave some match without a court.
     *
     * @param  list<Rule>  $rules
     */
    public function assertCovered(Tournament $tournament, array $rules): void
    {
        $gap = $this->gap($tournament, $rules);

        if ($gap !== null) {
            throw ValidationException::withMessages(['court_rules' => $gap]);
        }
    }

    /**
     * Which match no court takes. Before the draw a full field is assumed, unless
     * the entries that are in now are asked for.
     *
     * @param  list<Rule>|null  $rules
     */
    public function gap(Tournament $tournament, ?array $rules = null, bool $byEntries = false): ?string
    {
        $isDrawn = CompetitionView::status($tournament->status) !== 'registration';

        return CourtRules::of($tournament, $rules)->gap(array_map(fn (array $draw): array => [
            ...$draw,
            'entries' => $isDrawn || $byEntries
                ? $draw['entries']->count()
                : ($draw['division'] === null ? CompetitionView::capacity($tournament) : Divisions::capacity($draw['division'])),
        ], $this->divisions->draws($tournament)));
    }

    /**
     * Save the rules. During play, matches that haven't started leave courts
     * that no longer take them.
     *
     * @param  list<Rule>  $rules
     * @return int how many matches moved
     */
    public function save(Tournament $tournament, array $rules, User $actor): int
    {
        return DB::transaction(function () use ($tournament, $rules, $actor): int {
            $locked = $this->lock($tournament);
            $this->assertCovered($locked, $rules);
            $old = $locked->court_rules;
            $locked->update(['court_rules' => $rules === [] ? null : $rules]);
            $moved = $this->resettle($locked);
            $this->auditLog->log('tournament.court_rules.updated', $locked, (int) $locked->tenant_id, $actor, ['court_rules' => $old], [
                'court_rules' => $rules,
                'moved_matches' => $moved,
            ]);

            if ($moved > 0) {
                $this->umpires->announceTournamentMatches($locked);
            }

            return $moved;
        });
    }

    /** Play one match on another court. A court the rules keep for others takes a second yes. */
    public function moveMatch(Tournament $tournament, int $slotId, int $courtId, bool $ignoreRules, User $actor): void
    {
        DB::transaction(function () use ($tournament, $slotId, $courtId, $ignoreRules, $actor): void {
            $locked = $this->lock($tournament);
            $slot = TournamentMatch::query()
                ->with('game')
                ->where('tournament_id', $locked->id)
                ->lockForUpdate()
                ->find($slotId);

            if ($slot === null || ! $this->canMove($slot)) {
                throw new ConflictHttpException("Only a match that hasn't started, with both sides known, can change courts.");
            }

            $rules = CourtRules::of($locked);

            if (! $rules->isOpen($courtId)) {
                throw new ConflictHttpException("That court isn't open in this tournament.");
            }

            $isAllowed = $rules->allows($courtId, Divisions::find($locked, $slot->tournament_category_id), TournamentDraw::stageOf($slot), (int) $slot->round_number);

            if (! $isAllowed && ! $ignoreRules) {
                throw ValidationException::withMessages(['court_id' => 'Your court rules keep this court for other matches.']);
            }

            $from = $slot->court_id;
            $this->place($locked, $slot, $courtId);
            $this->auditLog->log('tournament.match.court_changed', $slot, (int) $locked->tenant_id, $actor, ['court_id' => $from], [
                'court_id' => $courtId,
                'outside_rules' => ! $isAllowed,
            ]);
            $this->umpires->announceTournamentMatches($locked);
        });
    }

    /** Move waiting matches off courts that no longer take them. */
    private function resettle(Tournament $tournament): int
    {
        $rules = CourtRules::of($tournament);
        $moved = 0;

        foreach ($this->waiting($tournament) as $slot) {
            $division = Divisions::find($tournament, $slot->tournament_category_id);

            if ($rules->allows((int) $slot->court_id, $division, TournamentDraw::stageOf($slot), (int) $slot->round_number)) {
                continue;
            }

            $courtId = TournamentDraw::nextCourt($slot);

            if ($courtId !== null) {
                $this->place($tournament, $slot, $courtId);
                $moved++;
            }
        }

        return $moved;
    }

    /**
     * @return Collection<int, TournamentMatch>
     */
    private function waiting(Tournament $tournament): Collection
    {
        return TournamentMatch::query()
            ->with('game')
            ->where('tournament_id', $tournament->id)
            ->whereNull('winner_id')
            ->whereNotNull('match_id')
            ->orderBy('id')
            ->get()
            ->filter(fn (TournamentMatch $slot): bool => $this->canMove($slot));
    }

    private function canMove(TournamentMatch $slot): bool
    {
        return $slot->winner_id === null && $slot->game?->status === 'scheduled';
    }

    /** A scorer the organizer chose by hand keeps the match. Otherwise the new court's umpire takes it. */
    private function place(Tournament $tournament, TournamentMatch $slot, int $courtId): void
    {
        /** @var GameMatch $game */
        $game = $slot->game;
        $followsCourt = $game->scorer_id === null
            || (int) $game->scorer_id === (int) $this->umpires->tournamentScorerId($tournament, $slot->court_id === null ? null : (int) $slot->court_id);
        $slot->update(['court_id' => $courtId]);
        $game->update([
            'court_id' => $courtId,
            ...($followsCourt ? ['scorer_id' => $this->umpires->tournamentScorerId($tournament, $courtId)] : []),
        ]);
    }

    private function lock(Tournament $tournament): Tournament
    {
        $locked = Tournament::query()->lockForUpdate()->findOrFail($tournament->id);

        if (in_array(CompetitionView::status($locked->status), ['completed', 'cancelled'], true)) {
            throw new ConflictHttpException('This tournament is over.');
        }

        return $locked;
    }
}
