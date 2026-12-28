<?php

namespace App\Services\Tournaments;

use App\Models\Tournament;
use App\Models\TournamentCategory;
use App\Models\TournamentParticipant;
use App\Models\User;
use App\Services\AuditLogService;
use App\Services\OpenPlay\SkillGroups;
use App\Support\Compat\CompetitionView;
use App\Support\Compat\Contract;
use App\Support\Compat\NotificationService;
use App\Support\Tournaments\DivisionEligibility;
use App\Support\Tournaments\Divisions;
use App\Support\Tournaments\DrawFormats;
use App\Support\Tournaments\GameInput;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/** Saves the divisions of a tournament and moves entries between them. */
class TournamentDivisions
{
    public function __construct(private readonly AuditLogService $auditLog) {}

    /**
     * Check the divisions a form sent. Errors are keyed like `divisions.0.name`.
     *
     * @return array{errors: array<string, list<string>>, rows: list<array<string, mixed>>}
     */
    public function read(mixed $input): array
    {
        $validator = Validator::make(['divisions' => $input], [
            'divisions' => ['array', 'max:'.Divisions::MAX],
            'divisions.*' => ['array'],
            'divisions.*.id' => ['nullable', 'integer'],
            'divisions.*.name' => ['required', 'string', 'min:2', 'max:60', 'distinct:ignore_case'],
            'divisions.*.match_type' => ['required', Rule::in(['singles', 'doubles'])],
            'divisions.*.gender_rule' => ['nullable', Rule::in(Divisions::GENDER_RULES)],
            'divisions.*.levels' => ['nullable', 'array'],
            'divisions.*.levels.*' => [Rule::in(SkillGroups::LEVELS)],
            'divisions.*.min_rating' => ['nullable', 'integer', 'min:0', 'max:5000'],
            'divisions.*.max_rating' => ['nullable', 'integer', 'min:0', 'max:5000'],
            'divisions.*.format' => ['required', Rule::in(DrawFormats::ALL)],
            'divisions.*.pools' => ['nullable', 'integer', 'min:2', 'max:4'],
            'divisions.*.capacity' => ['required', 'integer', 'min:4', 'max:32'],
            'divisions.*.entry_fee' => ['nullable', 'numeric', 'min:0', 'max:5000'],
            'divisions.*.game' => ['nullable', 'array'],
            'divisions.*.grand_final_reset' => ['nullable', 'boolean'],
        ], [
            'divisions.max' => 'A tournament can have up to '.Divisions::MAX.' divisions.',
            'divisions.*.name.required' => 'Name this division.',
            'divisions.*.name.min' => 'Use 2 to 60 characters.',
            'divisions.*.name.max' => 'Use 2 to 60 characters.',
            'divisions.*.name.distinct' => 'Give each division its own name.',
            'divisions.*.capacity.*' => 'Choose 4 to 32 entries.',
            'divisions.*.pools.*' => 'Choose 2 to 4 pools.',
            'divisions.*.entry_fee.*' => 'Enter ₱0 to ₱5,000.',
            'divisions.*.min_rating.*' => 'Enter a rating from 0 to 5000, or leave it empty.',
            'divisions.*.max_rating.*' => 'Enter a rating from 0 to 5000, or leave it empty.',
            'divisions.*.format.*' => 'Choose a format.',
            'divisions.*.match_type.*' => 'Choose singles or doubles.',
        ]);

        if ($validator->fails()) {
            return ['errors' => $validator->errors()->toArray(), 'rows' => []];
        }

        $errors = [];
        $rows = [];

        foreach (array_values(is_array($input) ? $input : []) as $index => $row) {
            $key = "divisions.{$index}";
            $format = (string) $row['format'];
            $pools = DrawFormats::hasPools($format) ? (int) ($row['pools'] ?? 2) : null;
            $capacity = (int) $row['capacity'];
            $gender = (string) ($row['gender_rule'] ?? 'open');
            $levels = array_values(array_intersect(SkillGroups::LEVELS, $row['levels'] ?? []));
            $min = isset($row['min_rating']) ? (int) $row['min_rating'] : null;
            $max = isset($row['max_rating']) ? (int) $row['max_rating'] : null;
            $game = isset($row['game']) ? (array) $row['game'] : null;

            if ($pools !== null && $capacity < $pools * 3) {
                $errors["{$key}.capacity"][] = "{$pools} pools need at least ".($pools * 3).' entries.';
            }

            if ($gender === 'mixed' && $row['match_type'] !== 'doubles') {
                $errors["{$key}.gender_rule"][] = 'Mixed is for doubles only.';
            }

            if ($min !== null && $max !== null && $min > $max) {
                $errors["{$key}.max_rating"][] = "The highest rating can't be below the lowest.";
            }

            if ($game !== null && ($problem = GameInput::problem($game)) !== null) {
                $errors["{$key}.game"][] = $problem;
            }

            $rows[] = [
                'id' => isset($row['id']) ? (int) $row['id'] : null,
                'name' => trim((string) $row['name']),
                'division' => $gender === 'mixed' ? 'mixed' : (string) $row['match_type'],
                'match_type' => (string) $row['match_type'],
                'gender_rule' => $gender,
                'levels' => $levels === [] || count($levels) === count(SkillGroups::LEVELS) ? null : $levels,
                'min_rating' => $min,
                'max_rating' => $max,
                'format' => $format,
                'pools' => $pools,
                'capacity' => $capacity,
                'entry_fee' => round((float) ($row['entry_fee'] ?? 0), 2),
                'game' => $game === null ? null : CompetitionView::game($game),
                'grand_final_reset' => (bool) ($row['grand_final_reset'] ?? true),
                'sort_order' => $index,
            ];
        }

        return ['errors' => $errors, 'rows' => $rows];
    }

    /**
     * Make the tournament's divisions match the list. Runs inside the caller's
     * transaction, with the tournament locked. Cancelled divisions stay as they are.
     *
     * @param  list<array<string, mixed>>  $rows  from read()
     * @return Collection<int, TournamentCategory> the listed divisions, in the order of the list
     */
    public function save(Tournament $tournament, array $rows): Collection
    {
        $existing = $tournament->divisions()->get()->where('status', '!=', 'cancelled')->keyBy('id');
        $entries = $tournament->participants()->where('status', '!=', 'withdrawn')->get();

        if ($existing->isEmpty() && $rows !== [] && $entries->isNotEmpty()) {
            throw ValidationException::withMessages([
                'divisions' => "Players have already entered without a division, so divisions can't be added now.",
            ]);
        }

        $kept = collect($rows)->pluck('id')->filter()->all();

        foreach ($existing->except($kept) as $division) {
            $count = $entries->where('tournament_category_id', $division->id)->count();

            if ($count > 0) {
                throw ValidationException::withMessages([
                    'divisions' => "{$division->name} has {$count} ".($count === 1 ? 'entry' : 'entries').'. Move them to another division, or cancel the division.',
                ]);
            }

            $division->delete();
        }

        $saved = collect($rows)->map(function (array $row, int $index) use ($tournament, $existing, $entries): TournamentCategory {
            $division = $row['id'] === null ? null : $existing->get($row['id']);

            if ($row['id'] !== null && $division === null) {
                throw ValidationException::withMessages(["divisions.{$index}.name" => 'This division was removed or cancelled. Reload the page.']);
            }

            unset($row['id']);

            if ($division === null) {
                return $tournament->categories()->create($row);
            }

            $count = $entries->where('tournament_category_id', $division->id)->count();

            if ($count > 0 && $division->match_type !== $row['match_type']) {
                throw ValidationException::withMessages(["divisions.{$index}.match_type" => "Players have entered, so singles or doubles can't change."]);
            }

            if ($row['capacity'] < $count) {
                throw ValidationException::withMessages(["divisions.{$index}.capacity" => "There are already {$count} entries, so the field can't be smaller."]);
            }

            $division->update($row);

            return $division;
        });

        $tournament->unsetRelation('divisions');
        $this->summarize($tournament);

        return $saved;
    }

    /** Call off one division before the draw. Its entries are withdrawn and told why. */
    public function cancel(Tournament $tournament, TournamentCategory $division, string $reason, User $actor): void
    {
        $entries = DB::transaction(function () use ($tournament, $division, $reason, $actor): Collection {
            $locked = $this->lockOpen($tournament);
            $target = $this->playedDivision($locked, (int) $division->id);

            if (Divisions::of($locked)->where('status', '!=', 'cancelled')->count() < 2) {
                throw new ConflictHttpException('This is the only division left. Cancel the tournament instead.');
            }

            $entries = $locked->participants()
                ->where('tournament_category_id', $target->id)
                ->where('status', '!=', 'withdrawn')
                ->get();
            $target->update(['status' => 'cancelled', 'cancel_reason' => $reason]);
            $locked->participants()->whereKey($entries->modelKeys())->update(['status' => 'withdrawn']);
            $locked->unsetRelation('divisions');
            $this->summarize($locked);
            $this->auditLog->log('tournament.division.cancelled', $target, (int) $locked->tenant_id, $actor, null, [
                'reason' => $reason,
                'entries' => $entries->modelKeys(),
            ]);

            return $entries;
        });

        foreach ($entries as $entry) {
            foreach (array_filter([$entry->user_id, $entry->partner_id]) as $playerId) {
                NotificationService::notify(
                    (int) $playerId,
                    'tournaments',
                    'tournament_division_cancelled',
                    "{$tournament->name}: {$division->name} was cancelled",
                    $reason.((float) $entry->fee_due > 0 ? ' Ask the organizer about your entry fee.' : ''),
                    "/tournaments/{$tournament->slug}",
                );
            }
        }
    }

    /**
     * Put an entry in another division before the draw. The organizer can accept
     * players the division wouldn't take, which is recorded.
     */
    public function moveEntry(Tournament $tournament, int $entryId, int $divisionId, bool $allowIneligible, User $actor): void
    {
        [$entry, $target] = DB::transaction(function () use ($tournament, $entryId, $divisionId, $allowIneligible, $actor): array {
            $locked = $this->lockOpen($tournament);
            $target = $this->playedDivision($locked, $divisionId);
            $entry = $locked->participants()
                ->with(['user.playerProfile', 'partner.playerProfile'])
                ->where('status', '!=', 'withdrawn')
                ->find($entryId) ?? throw new ConflictHttpException('This entry is no longer in the tournament.');

            if ((int) $entry->tournament_category_id === (int) $target->id) {
                throw new ConflictHttpException("They're already in {$target->name}.");
            }

            if (($entry->partner_id !== null) !== ($target->match_type === 'doubles')) {
                throw new ConflictHttpException($target->match_type === 'doubles'
                    ? "{$target->name} is doubles, and this entry has one player."
                    : "{$target->name} is singles, and this entry is a team.");
            }

            $fee = Divisions::fee($locked, $target);

            if (abs($fee - (float) $entry->fee_due) >= 0.01) {
                throw new ConflictHttpException("{$target->name} costs ".Contract::money($fee).' and this entry was made for '.Contract::money($entry->fee_due)
                    .'. Ask the player to withdraw and enter again, so the payment stays right.');
            }

            if ($locked->participants()->where('tournament_category_id', $target->id)->where('status', '!=', 'withdrawn')->count() >= Divisions::capacity($target)) {
                throw new ConflictHttpException("{$target->name} is full.");
            }

            $problem = $entry->user === null ? null : DivisionEligibility::problem($target, $entry->user, $entry->partner);

            if ($problem !== null && ! $allowIneligible) {
                throw ValidationException::withMessages(['division_id' => $problem]);
            }

            $from = $entry->tournament_category_id;
            $entry->update(['tournament_category_id' => $target->id]);
            $this->auditLog->log('tournament.entry.moved', $entry, (int) $locked->tenant_id, $actor, ['division_id' => $from], [
                'division_id' => (int) $target->id,
                'allowed_ineligible' => $problem,
            ]);

            return [$entry, $target];
        });

        foreach (array_filter([$entry->user_id, $entry->partner_id]) as $playerId) {
            NotificationService::notify(
                (int) $playerId,
                'tournaments',
                'tournament_entry_moved',
                "{$tournament->name}: you're in {$target->name}",
                'The organizer moved your entry to this division.',
                "/tournaments/{$tournament->slug}",
            );
        }
    }

    /**
     * Entries that go into each draw. Those with an unconfirmed fee wait outside.
     *
     * @return list<array{division: TournamentCategory|null, format: string, entries: Collection<int, TournamentParticipant>, pools: int|null}>
     */
    public function draws(Tournament $tournament): array
    {
        $entries = CompetitionView::activeEntries($tournament)
            ->reject(fn (TournamentParticipant $entry): bool => $entry->status === 'pending_payment');
        $divisions = Divisions::of($tournament)->where('status', '!=', 'cancelled');
        $draw = function (?TournamentCategory $division) use ($entries, $tournament): array {
            $matchType = CompetitionView::matchType($division?->match_type ?? $tournament->match_type);

            return [
                'division' => $division,
                'format' => CompetitionView::format($division?->format ?? $tournament->format),
                'pools' => $division === null ? $tournament->pools : $division->pools,
                'entries' => $entries
                    ->filter(fn (TournamentParticipant $entry): bool => $division === null
                        || (int) $entry->tournament_category_id === (int) $division->id)
                    ->sort(fn (TournamentParticipant $a, TournamentParticipant $b): int => CompetitionView::entryRating($b, $matchType) <=> CompetitionView::entryRating($a, $matchType)
                        ?: (($a->created_at?->timestamp ?? 0) <=> ($b->created_at?->timestamp ?? 0)))
                    ->values(),
            ];
        };

        return $divisions->isEmpty() ? [$draw(null)] : $divisions->map($draw)->values()->all();
    }

    /** Lists and cards show the tournament as a whole: all places, and the lowest fee. */
    private function summarize(Tournament $tournament): void
    {
        $divisions = $tournament->divisions()->where('status', '!=', 'cancelled')->get();

        if ($divisions->isEmpty()) {
            return;
        }

        $first = $divisions->first();
        $places = $divisions->sum(fn (TournamentCategory $division): int => Divisions::capacity($division));

        $tournament->update([
            'format' => $first->format,
            'match_type' => $first->match_type,
            'pools' => $first->pools,
            'capacity' => $places,
            'max_teams' => $places,
            'entry_fee' => $divisions->min(fn (TournamentCategory $division): float => Divisions::fee($tournament, $division)),
        ]);
    }

    private function lockOpen(Tournament $tournament): Tournament
    {
        $locked = Tournament::query()->lockForUpdate()->findOrFail($tournament->id);

        if (CompetitionView::status($locked->status) !== 'registration') {
            throw new ConflictHttpException("The draw is made, so divisions can't change any more.");
        }

        return $locked;
    }

    private function playedDivision(Tournament $tournament, int $divisionId): TournamentCategory
    {
        $division = Divisions::find($tournament, $divisionId);

        if ($division === null || $division->status === 'cancelled') {
            throw new ConflictHttpException('That division was removed or cancelled.');
        }

        return $division;
    }
}
