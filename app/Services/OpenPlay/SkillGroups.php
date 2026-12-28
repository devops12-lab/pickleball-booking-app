<?php

namespace App\Services\OpenPlay;

use App\Enums\CompetitionStage;
use App\Enums\MatchLifecycleStatus;
use App\Enums\ParticipantState;
use App\Models\OpenPlayGroup;
use App\Models\OpenPlayMatch;
use App\Models\OpenPlayParticipant;
use App\Models\OpenPlaySession;
use App\Models\OpenPlayTeam;
use App\Models\PlayerStatistic;
use App\Models\User;
use App\Services\AuditLogService;
use App\Support\Compat\NotificationService;
use App\Support\OpenPlay\GameRules;
use App\Support\OpenPlay\GroupPlayoffs;
use App\Support\OpenPlay\RetriesTransactions;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * Splits a session into skill groups and decides who plays in which.
 *
 * A player is never put where their level, rating or the group's size says no.
 * Only the host can do that, by hand and with a reason.
 */
class SkillGroups
{
    use RetriesTransactions;

    public const array LEVELS = ['beginner', 'novice', 'intermediate', 'advanced', 'pro'];

    /** Automatic places players itself, hybrid suggests and waits for the host, manual leaves it to the host. */
    public const array ASSIGNMENTS = ['automatic', 'hybrid', 'manual'];

    private const array SEATED = ['registered', 'checked_in', 'completed'];

    private const array FINISHED_MATCH = [
        MatchLifecycleStatus::Completed->value,
        MatchLifecycleStatus::Cancelled->value,
        MatchLifecycleStatus::Voided->value,
    ];

    /** The bracket is made, so its settings and players stay. */
    private const array IN_PLAYOFFS = [CompetitionStage::Playoffs, CompetitionStage::Completed];

    public function __construct(private readonly AuditLogService $auditLog) {}

    /** @return EloquentCollection<int, OpenPlayGroup> */
    public function of(OpenPlaySession $session): EloquentCollection
    {
        return OpenPlayGroup::query()
            ->where('open_play_session_id', $session->id)
            ->with('courts')
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();
    }

    public static function assignment(OpenPlaySession $session): string
    {
        $mode = data_get($session->settings, 'group_assignment');

        return in_array($mode, self::ASSIGNMENTS, true) ? $mode : 'hybrid';
    }

    public static function allowsMixing(OpenPlaySession $session): bool
    {
        return (bool) data_get($session->settings, 'allow_mixed_skill', false);
    }

    /** The host's level for this session, or the player's own. Null when neither is set. */
    public static function level(OpenPlayParticipant $participant): ?string
    {
        $level = $participant->event_level ?? $participant->user?->playerProfile?->skill_level;

        return in_array($level, self::LEVELS, true) ? $level : null;
    }

    /**
     * Replace the session's groups. An empty list goes back to a single queue.
     *
     * @param  array{groups: list<array<string, mixed>>, assignment?: string|null, allow_mixed?: bool|null}  $data
     */
    public function save(OpenPlaySession $session, array $data, User $actor): void
    {
        $this->transaction(function () use ($session, $data, $actor): void {
            $locked = OpenPlaySession::query()->lockForUpdate()->findOrFail($session->id);

            if ($locked->status->isTerminal()) {
                throw new RuntimeException('This session has already finished, so its groups cannot be changed.');
            }

            $existing = $this->of($locked)->keyBy('id');
            $courtIds = $this->sessionCourtIds($locked);
            $this->check($locked, $data['groups'], $existing, $courtIds);

            $before = $this->summary($existing);
            $kept = [];
            $owner = [];

            foreach (array_values($data['groups']) as $index => $input) {
                $levels = array_values(array_intersect(self::LEVELS, $input['levels'] ?? []));
                $group = $existing->get((int) ($input['id'] ?? 0)) ?? new OpenPlayGroup(['open_play_session_id' => $locked->id]);
                $group->fill([
                    'name' => trim((string) $input['name']),
                    'sort_order' => $index,
                    'levels' => $levels === [] || count($levels) === count(self::LEVELS) ? null : $levels,
                    'min_rating' => $input['min_rating'] ?? null,
                    'max_rating' => $input['max_rating'] ?? null,
                    'max_players' => $input['max_players'] ?? null,
                    'match_format' => $input['match_format'] ?? null,
                    'games_per_player' => $input['games_per_player'] ?? null,
                    'target_score' => $input['target_score'] ?? null,
                    'win_by' => $input['win_by'] ?? null,
                    'score_cap' => $input['score_cap'] ?? null,
                    'time_limit_minutes' => $input['time_limit_minutes'] ?? null,
                    // Settings can't change under a bracket that is being played. A form
                    // that doesn't know about playoffs leaves them alone.
                    'playoff_config' => ! array_key_exists('playoff_config', $input) || in_array($group->competitionStage(), self::IN_PLAYOFFS, true)
                        ? $group->playoff_config
                        : GroupPlayoffs::clean($input['playoff_config']),
                    'auto_match' => (bool) ($input['auto_match'] ?? true),
                    'rules' => filled($input['rules'] ?? null) ? trim((string) $input['rules']) : null,
                ])->save();
                $kept[] = (int) $group->id;

                foreach ($input['court_ids'] as $courtId) {
                    $owner[(int) $courtId] = (int) $group->id;
                }
            }

            $this->remove($locked, $existing->keys()->map(fn ($id): int => (int) $id)->diff($kept)->values()->all());

            // Older sessions keep their only court on the session itself.
            $locked->courts()->syncWithoutDetaching($courtIds);

            foreach ($courtIds as $courtId) {
                DB::table('open_play_session_courts')
                    ->where('open_play_session_id', $locked->id)
                    ->where('court_id', $courtId)
                    ->update(['open_play_group_id' => $owner[$courtId] ?? null]);
            }

            $settings = is_array($locked->settings) ? $locked->settings : [];
            $settings['group_assignment'] = $data['assignment'] ?? self::assignment($locked);
            $settings['allow_mixed_skill'] = (bool) ($data['allow_mixed'] ?? self::allowsMixing($locked));
            $locked->update(['settings' => $settings]);

            $groups = $this->of($locked);
            $this->releaseMisplaced($locked, $groups);
            $locked->increment('queue_version');

            $this->auditLog->log(
                'open_play.groups.updated',
                $locked,
                (int) $locked->tenant_id,
                $actor,
                ['groups' => $before],
                ['groups' => $this->summary($groups), 'assignment' => $settings['group_assignment'], 'allow_mixed' => $settings['allow_mixed_skill']],
            );
        });

        app(RoundSchedules::class)->prune($session->fresh());
        $this->settle($session->fresh());
        // A bigger or new group can have room for someone who was waiting.
        app(Registrations::class)->moveUp($session->fresh());
    }

    /**
     * Place everyone who has no group yet, when the session does that by itself.
     * The host hears about each player who fits nowhere, once.
     *
     * @return int How many players were placed.
     */
    public function settle(OpenPlaySession $session): int
    {
        if (self::assignment($session) !== 'automatic' || ! $session->groups()->exists()) {
            return 0;
        }

        return $this->placeWaiting($session, true);
    }

    /** Put every player with a suggestion in it: the host's one tap in hybrid. */
    public function acceptSuggestions(OpenPlaySession $session): int
    {
        return $this->placeWaiting($session, false);
    }

    /**
     * Move a player to a group, or set their level for this session. Their
     * profile and ratings don't change.
     *
     * @param  array{group_id?: int|null, level?: string|null, reason?: string|null}  $change
     */
    public function assign(OpenPlaySession $session, OpenPlayParticipant $participant, array $change, User $actor): void
    {
        $this->transaction(function () use ($session, $participant, $change, $actor): void {
            OpenPlaySession::query()->lockForUpdate()->findOrFail($session->id);
            $locked = OpenPlayParticipant::query()->lockForUpdate()->findOrFail($participant->id);
            $locked->load('user.playerProfile');

            if (in_array($locked->status, ['cancelled', 'no_show'], true)) {
                throw new RuntimeException('This player is no longer in the session.');
            }

            $old = ['group_id' => $locked->open_play_group_id, 'level' => $locked->event_level];
            $reason = filled($change['reason'] ?? null) ? trim((string) $change['reason']) : null;

            if (array_key_exists('level', $change)) {
                $locked->event_level = $change['level'];
            }

            if (array_key_exists('group_id', $change)) {
                $moves = (int) $change['group_id'] !== (int) $locked->open_play_group_id;

                if ($moves && $this->isInMatch($locked)) {
                    throw new RuntimeException('This player is in a match. Finish or cancel it before moving them.');
                }

                if ($moves && $this->isInPlayoffs($locked)) {
                    throw new RuntimeException('This player is still in the playoffs of their group. They can move once their team is out.');
                }

                $group = $change['group_id'] === null ? null : $this->of($session)->find((int) $change['group_id']);

                if ($change['group_id'] !== null && $group === null) {
                    throw ValidationException::withMessages(['group_id' => 'Choose a group in this session.']);
                }

                if ($group !== null && $moves && $reason === null
                    && ($why = $this->whyNot($session, $group, $locked, $this->headcount($session))) !== null) {
                    throw ValidationException::withMessages(['reason' => "{$why} Give a reason to place them there anyway."]);
                }

                $locked->open_play_group_id = $group?->id;
                $locked->group_source = 'host';
            } elseif (! $this->isInMatch($locked) && $locked->group_source !== 'host') {
                // A new level can mean a new group for someone placed automatically.
                $group = $this->of($session)->find($locked->open_play_group_id);

                if ($group === null || $this->whyNot($session, $group, $locked, []) !== null) {
                    $locked->open_play_group_id = null;
                    $locked->group_source = null;
                }
            }

            $locked->save();
            $session->increment('queue_version');
            $this->tellMovedPlayer($session, $locked, $old['group_id'], $actor);

            $this->auditLog->log(
                'open_play.participant.grouped',
                $locked,
                (int) $session->tenant_id,
                $actor,
                $old,
                ['group_id' => $locked->open_play_group_id, 'level' => $locked->event_level, 'reason' => $reason],
            );
        });
    }

    /**
     * The group a player belongs in: the one they asked for when they fit,
     * then the closest level, then the one with the most room per court.
     *
     * @param  Collection<int, OpenPlayGroup>  $groups
     * @param  array<int, int>  $headcount
     */
    public function suggest(OpenPlaySession $session, Collection $groups, OpenPlayParticipant $participant, array $headcount): ?OpenPlayGroup
    {
        return $groups
            ->filter(fn (OpenPlayGroup $group): bool => $this->whyNot($session, $group, $participant, $headcount) === null)
            ->sortBy(fn (OpenPlayGroup $group): array => [
                (int) $group->id === (int) $participant->preferred_group_id ? 0 : 1,
                $group->levels === null ? count(self::LEVELS) : count($group->levels),
                ($headcount[(int) $group->id] ?? 0) / max(1, count($group->courtIds())),
                $group->sort_order,
            ])
            ->first();
    }

    /**
     * Why a player can't be placed in a group, or null when they fit.
     *
     * @param  array<int, int>  $headcount  Players per group id.
     */
    public function whyNot(OpenPlaySession $session, OpenPlayGroup $group, OpenPlayParticipant $participant, array $headcount): ?string
    {
        $level = self::level($participant);

        if ($group->levels !== null && ! in_array($level, $group->levels, true)) {
            return $level === null
                ? "This player has no skill level yet, and {$group->name} is for set levels."
                : ucfirst($level)." players don't match {$group->name}.";
        }

        if ($group->min_rating !== null || $group->max_rating !== null) {
            $rating = $this->rating($session, $participant);

            if ($rating === null) {
                return "This player has no CourtFlex rating yet, and {$group->name} needs one.";
            }

            if (($group->min_rating !== null && $rating < $group->min_rating)
                || ($group->max_rating !== null && $rating > $group->max_rating)) {
                return "This player's CourtFlex rating is outside the range for {$group->name}.";
            }
        }

        if ((int) $participant->open_play_group_id !== (int) $group->id
            && $group->competitionStage() !== CompetitionStage::Qualifying) {
            return "{$group->name} already locked its standings for the playoffs.";
        }

        if ($group->max_players !== null
            && (int) $participant->open_play_group_id !== (int) $group->id
            && ($headcount[(int) $group->id] ?? 0) >= $group->max_players) {
            return "{$group->name} is full.";
        }

        return null;
    }

    /** @return array<int, int> Players per group id. */
    public function headcount(OpenPlaySession $session): array
    {
        return $session->participants()
            ->whereIn('status', self::SEATED)
            ->whereNotNull('open_play_group_id')
            ->selectRaw('open_play_group_id, count(*) as players')
            ->groupBy('open_play_group_id')
            ->pluck('players', 'open_play_group_id')
            ->map(fn ($count): int => (int) $count)
            ->all();
    }

    /**
     * The group a hand-made match belongs to. Null when its players mix groups.
     *
     * @param  list<int>  $participantIds
     *
     * @throws RuntimeException When mixing isn't allowed or the court is another group's.
     */
    public function forMatch(OpenPlaySession $session, array $participantIds, ?int $courtId): ?int
    {
        $groups = $this->of($session);

        if ($groups->isEmpty()) {
            return null;
        }

        $ids = $session->participants()->whereIn('id', $participantIds)->pluck('open_play_group_id')->unique();
        $groupId = $ids->count() === 1 && $ids->first() !== null ? (int) $ids->first() : null;

        if (self::allowsMixing($session)) {
            return $groupId;
        }

        if ($groupId === null) {
            throw new RuntimeException('These players are in different groups. Turn on mixed matches in the group settings to play them together.');
        }

        $this->checkCourt($session, $groupId, $courtId);

        return $groupId;
    }

    /** @throws RuntimeException When the court belongs to another group. */
    public function checkCourt(OpenPlaySession $session, ?int $groupId, ?int $courtId): void
    {
        if ($groupId === null || $courtId === null || self::allowsMixing($session)) {
            return;
        }

        $owner = $this->of($session)->first(fn (OpenPlayGroup $group): bool => in_array($courtId, $group->courtIds(), true));

        if ($owner !== null && (int) $owner->id !== $groupId) {
            throw new RuntimeException("That court is for {$owner->name}. Choose one of this group's courts.");
        }
    }

    /**
     * The courts a match may use by itself. Null means any court.
     *
     * @return list<int>|null
     */
    public function courtsFor(OpenPlayMatch $match): ?array
    {
        $courtIds = $match->open_play_group_id === null
            ? null
            : OpenPlayGroup::query()->with('courts')->find($match->open_play_group_id)?->courtIds();

        // A court the host picked for this match counts too.
        return $courtIds === null || $match->court_id === null
            ? $courtIds
            : array_values(array_unique([...$courtIds, (int) $match->court_id]));
    }

    /**
     * Groups that take one of the same levels, for a group that is short of players.
     *
     * @param  Collection<int, OpenPlayGroup>  $groups
     * @return Collection<int, OpenPlayGroup>
     */
    public function alternatives(OpenPlayGroup $group, Collection $groups): Collection
    {
        return $groups->filter(fn (OpenPlayGroup $other): bool => $other->id !== $group->id
            && ($other->levels === null || $group->levels === null || array_intersect($other->levels, $group->levels) !== []))
            ->values();
    }

    private function placeWaiting(OpenPlaySession $session, bool $tellHost): int
    {
        return $this->transaction(function () use ($session, $tellHost): int {
            $locked = OpenPlaySession::query()->lockForUpdate()->findOrFail($session->id);
            $groups = $this->of($locked);
            $headcount = $this->headcount($locked);
            $unplaced = $locked->participants()
                ->whereNull('open_play_group_id')
                // The host took this player out of the groups, so they stay out.
                ->where(fn ($query) => $query->whereNull('group_source')->orWhere('group_source', '!=', 'host'))
                ->whereIn('status', self::SEATED)
                ->with('user.playerProfile')
                ->orderBy('id')
                ->get();
            $placed = 0;

            foreach ($unplaced as $participant) {
                $group = $this->suggest($locked, $groups, $participant, $headcount);

                if ($group === null) {
                    if ($tellHost) {
                        $this->tellHost($locked, $participant);
                    }

                    continue;
                }

                $participant->update(['open_play_group_id' => $group->id, 'group_source' => 'auto']);
                $headcount[(int) $group->id] = ($headcount[(int) $group->id] ?? 0) + 1;
                $placed++;
            }

            if ($placed > 0) {
                $locked->increment('queue_version');
            }

            return $placed;
        });
    }

    /** One notice per player: group_source keeps that the host was told. */
    private function tellHost(OpenPlaySession $session, OpenPlayParticipant $participant): void
    {
        if ($participant->group_source === 'none') {
            return;
        }

        $participant->update(['group_source' => 'none']);
        $name = $participant->user?->name ?? 'A player';

        NotificationService::notify(
            $session->host_id === null ? null : (int) $session->host_id,
            'clubs',
            'open_play_ungrouped',
            'Player needs a group',
            "{$name} doesn't fit any group in {$session->title}. Choose where they play.",
            "/sessions/{$session->id}",
        );
    }

    /**
     * Players the host placed stay. Players placed automatically leave a group
     * whose rules no longer take them, unless they're in a match.
     *
     * @param  Collection<int, OpenPlayGroup>  $groups
     */
    private function releaseMisplaced(OpenPlaySession $session, Collection $groups): void
    {
        $counts = [];

        $session->participants()
            ->whereNotNull('open_play_group_id')
            ->whereIn('status', self::SEATED)
            ->with('user.playerProfile')
            ->orderBy('id')
            ->get()
            // Host picks take their seats first.
            ->sortBy(fn (OpenPlayParticipant $p): int => $p->group_source === 'host' ? 0 : 1)
            ->each(function (OpenPlayParticipant $participant) use ($session, $groups, &$counts): void {
                $group = $groups->find($participant->open_play_group_id);
                $groupId = (int) $participant->open_play_group_id;
                $stays = $group !== null && ($participant->group_source === 'host'
                    || $this->isInMatch($participant)
                    || ($this->whyNot($session, $group, $participant, []) === null
                        && ($group->max_players === null || ($counts[$groupId] ?? 0) < $group->max_players)));

                if ($stays) {
                    $counts[$groupId] = ($counts[$groupId] ?? 0) + 1;
                } else {
                    $participant->update(['open_play_group_id' => null, 'group_source' => null]);
                }
            });
    }

    /** @param  list<int>  $groupIds */
    private function remove(OpenPlaySession $session, array $groupIds): void
    {
        if ($groupIds === []) {
            return;
        }

        $busy = OpenPlayMatch::query()
            ->whereIn('open_play_group_id', $groupIds)
            ->whereNotIn('status', self::FINISHED_MATCH)
            ->exists();

        if ($busy) {
            throw new RuntimeException('A group you removed still has a match. Finish or cancel it first.');
        }

        // Its bracket and locked standings are part of the session's results.
        if (OpenPlayGroup::query()->whereIn('id', $groupIds)->where('competition_stage', '!=', CompetitionStage::Qualifying->value)->exists()) {
            throw new RuntimeException('A group you removed already locked its standings for the playoffs, so it has to stay.');
        }

        $session->participants()->whereIn('open_play_group_id', $groupIds)->update(['open_play_group_id' => null, 'group_source' => null]);
        $session->participants()->whereIn('preferred_group_id', $groupIds)->update(['preferred_group_id' => null]);
        $session->matches()->whereIn('open_play_group_id', $groupIds)->update(['open_play_group_id' => null]);
        OpenPlayGroup::query()->whereIn('id', $groupIds)->delete();
    }

    /**
     * @param  list<array<string, mixed>>  $inputs
     * @param  Collection<int, OpenPlayGroup>  $existing
     * @param  list<int>  $courtIds
     */
    private function check(OpenPlaySession $session, array $inputs, Collection $existing, array $courtIds): void
    {
        $capacity = (int) $session->max_participants;
        $errors = [];
        $names = [];
        $taken = [];

        foreach (array_values($inputs) as $index => $input) {
            $name = mb_strtolower(trim((string) $input['name']));

            if (isset($names[$name])) {
                $errors["groups.{$index}.name"] = 'Give each group its own name.';
            }

            $names[$name] = true;

            if (isset($input['id']) && ! $existing->has((int) $input['id'])) {
                $errors["groups.{$index}.id"] = 'That group was removed. Refresh and try again.';
            }

            foreach ($input['court_ids'] as $courtId) {
                if (! in_array((int) $courtId, $courtIds, true)) {
                    $errors["groups.{$index}.court_ids"] = "Choose from this session's courts.";
                } elseif (isset($taken[(int) $courtId])) {
                    $errors["groups.{$index}.court_ids"] = 'A court can belong to one group only.';
                }

                $taken[(int) $courtId] = true;
            }

            if (isset($input['min_rating'], $input['max_rating']) && $input['max_rating'] < $input['min_rating']) {
                $errors["groups.{$index}.max_rating"] = 'The highest rating has to be at or above the lowest.';
            }

            $target = (int) ($input['target_score'] ?? GameRules::for($session)['target']);
            $capProblem = GameRules::capProblem(isset($input['score_cap']) ? (int) $input['score_cap'] : null, $target);

            if ($capProblem !== null) {
                $errors["groups.{$index}.score_cap"] = $capProblem;
            }

            $maxPlayers = isset($input['max_players']) ? (int) $input['max_players'] : null;

            foreach (GroupPlayoffs::problems($session, $input['playoff_config'] ?? null, $maxPlayers) as $field => $problem) {
                $errors["groups.{$index}.playoff_config.{$field}"] = $problem;
            }

            if (($input['max_players'] ?? null) !== null && $capacity > 0 && $input['max_players'] > $capacity) {
                $errors["groups.{$index}.max_players"] = "The session takes {$capacity} players in all.";
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }

    /** @return list<int> */
    private function sessionCourtIds(OpenPlaySession $session): array
    {
        return $session->courts()->pluck('courts.id')
            ->push($session->court_id)
            ->filter()
            ->map(fn ($id): int => (int) $id)
            ->unique()
            ->values()
            ->all();
    }

    /** On a playoff team that is still in, so a bracket match can call them any time. */
    private function isInPlayoffs(OpenPlayParticipant $participant): bool
    {
        return OpenPlayTeam::query()
            ->where('open_play_session_id', $participant->open_play_session_id)
            ->where('is_playoff_team', true)
            ->whereNull('eliminated_at')
            ->whereHas('members', fn ($query) => $query->where('open_play_participant_id', $participant->id))
            ->whereIn('open_play_group_id', OpenPlayGroup::query()
                ->select('id')
                ->where('open_play_session_id', $participant->open_play_session_id)
                ->where('competition_stage', CompetitionStage::Playoffs->value))
            ->exists();
    }

    /** Someone moved while the session is on needs to know which courts to watch. */
    private function tellMovedPlayer(OpenPlaySession $session, OpenPlayParticipant $participant, ?int $from, User $actor): void
    {
        $to = $participant->open_play_group_id;

        if ($to === null || (int) $to === (int) $from || $participant->user_id === null
            || (int) $participant->user_id === (int) $actor->id || ! $session->status->isActive()) {
            return;
        }

        $group = OpenPlayGroup::query()->with('courts:courts.id,name')->find($to);
        $courts = $group?->courts->pluck('name')->join(', ', ' and ');

        NotificationService::notify(
            (int) $participant->user_id,
            'clubs',
            'open_play_group_changed',
            'You have a new group',
            "The host of {$session->title} moved you to {$group?->name}".(filled($courts) ? ". You now play on {$courts}." : '.'),
            "/sessions/{$session->id}",
        );
    }

    private function isInMatch(OpenPlayParticipant $participant): bool
    {
        return in_array($participant->participant_state, [
            ParticipantState::Reserved,
            ParticipantState::Called,
            ParticipantState::OnCourt,
            ParticipantState::Playing,
        ], true);
    }

    /** The CourtFlex rating in the session's format, once the player has a rated match in it. */
    private function rating(OpenPlaySession $session, OpenPlayParticipant $participant): ?float
    {
        $format = ($session->play_mode ?? 'doubles') === 'singles' ? 'singles' : 'doubles';
        $statistic = PlayerStatistic::query()->where('user_id', $participant->user_id)->first();

        return $statistic === null || (int) $statistic->{"{$format}_matches"} === 0
            ? null
            : (float) ($statistic->{"{$format}_rating"} ?? $statistic->current_rating);
    }

    /**
     * @param  Collection<int, OpenPlayGroup>  $groups
     * @return list<array<string, mixed>>
     */
    private function summary(Collection $groups): array
    {
        return $groups->map(fn (OpenPlayGroup $group): array => [
            'name' => $group->name,
            'levels' => $group->levels,
            'courts' => $group->courtIds(),
        ])->values()->all();
    }
}
