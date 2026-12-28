<?php

namespace App\Services\OpenPlay;

use App\Enums\CourtAllocationStatus;
use App\Enums\MatchLifecycleStatus;
use App\Enums\ParticipantState;
use App\Models\OpenPlayCourtAllocation;
use App\Models\OpenPlayGroup;
use App\Models\OpenPlayMatch;
use App\Models\OpenPlayParticipant;
use App\Models\OpenPlaySchedule;
use App\Models\OpenPlayScheduleMatch;
use App\Models\OpenPlaySession;
use App\Models\User;
use App\Services\AuditLogService;
use App\Support\OpenPlay\RetriesTransactions;
use App\Support\OpenPlay\RoundRobinScheduler;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * Round-robin schedules: previewed, saved, followed and rebuilt.
 *
 * A session with skill groups has one schedule per group. While a line has a
 * schedule, its automatic matches come from it and not from the queue.
 *
 * @phpstan-type Settings array{target: string, amount: int|null, minutes: int, break: int, synchronized: bool}
 */
class RoundSchedules
{
    use RetriesTransactions;

    public const int MAX_ROUNDS = 60;

    /** How far a match can come forward to fill an empty court. */
    private const int ROUNDS_AHEAD = 2;

    private const array NOT_PLAYED = [
        MatchLifecycleStatus::Cancelled->value,
        MatchLifecycleStatus::Voided->value,
    ];

    /** Here, and free now or after their match. */
    private const array PRESENT = [
        ParticipantState::Waiting,
        ParticipantState::Reserved,
        ParticipantState::Called,
        ParticipantState::OnCourt,
        ParticipantState::Playing,
    ];

    public function __construct(
        private readonly SkillGroups $skillGroups,
        private readonly AuditLogService $auditLog,
    ) {}

    /** The schedule a line follows now, if any. */
    public function active(OpenPlaySession $session, ?OpenPlayGroup $group = null): ?OpenPlaySchedule
    {
        return OpenPlaySchedule::query()
            ->where('open_play_session_id', $session->id)
            ->where('open_play_group_id', $group?->id)
            ->whereNull('ended_at')
            ->with('slots.match')
            ->latest('id')
            ->first();
    }

    /** Whether a line has a schedule and nothing in it is left to play. */
    public function isPlayedOut(OpenPlaySession $session, ?OpenPlayGroup $group = null): bool
    {
        $schedule = $this->active($session, $group);

        return $schedule !== null
            && $schedule->slots->isNotEmpty()
            && $schedule->slots->every(fn (OpenPlayScheduleMatch $slot): bool => in_array($slot->state(), ['done', 'skipped'], true));
    }

    /**
     * Every line of the session: its groups, or the session itself.
     *
     * @return Collection<int, OpenPlayGroup|null>
     */
    public function lines(OpenPlaySession $session): Collection
    {
        $groups = $this->skillGroups->of($session);

        return $groups->isEmpty() ? collect([null]) : $groups->toBase();
    }

    /**
     * Build a line's rounds without saving them.
     *
     * Problems stop the schedule and come with choices that would work. Warnings don't.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function draft(OpenPlaySession $session, ?OpenPlayGroup $group, array $input): array
    {
        $line = $this->line($session, $group);
        $settings = $this->settings($line, $input);
        $seed = (int) ($input['seed'] ?? random_int(1, 2_147_483_647));
        $draft = [
            'group' => $group,
            'format' => $line['format'],
            'settings' => $settings,
            'seed' => $seed,
            'token' => $this->token($session, $line, $settings, $seed),
            'line' => $line,
            'rounds' => [],
            'problems' => $this->problems($line, $settings),
        ];

        if ($draft['problems'] === []) {
            $draft['rounds'] = $this->build($line, $settings, $seed);
            $tooLong = $this->tooLong($line, $settings, count($draft['rounds']));

            if ($tooLong !== null) {
                $draft['problems'][] = $tooLong;
            }
        }

        $draft['summary'] = $this->summary($line, $settings, $draft['rounds']);
        $draft['warnings'] = $this->warnings($line, $settings, $draft['rounds'], $draft['summary']);

        return $draft;
    }

    /**
     * Save previewed rounds. Matches already played or on court stay as they are;
     * only the ones not started are replaced.
     *
     * @param  list<array<string, mixed>>  $lines
     *
     * @throws RuntimeException When something changed since the preview.
     */
    public function save(OpenPlaySession $session, array $lines, User $actor): void
    {
        $drafts = [];

        // Built before the lock: a big schedule takes a moment.
        foreach ($lines as $index => $input) {
            $group = $this->groupOf($session, $input['group_id'] ?? null);
            $draft = $this->draft($session, $group, $input);

            if ($draft['problems'] !== []) {
                throw ValidationException::withMessages(["lines.{$index}" => array_column($draft['problems'], 'message')]);
            }

            if (! hash_equals($draft['token'], (string) $input['token'])) {
                throw new RuntimeException('Players, courts or results changed since the preview. Preview it again.');
            }

            $drafts[] = $draft;
        }

        $this->transaction(function () use ($session, $drafts, $actor): void {
            $locked = OpenPlaySession::query()->lockForUpdate()->findOrFail($session->id);
            $this->ensureOpen($locked);

            foreach ($drafts as $draft) {
                $group = $draft['group'];

                if ($this->token($locked, $this->line($locked, $group), $draft['settings'], $draft['seed']) !== $draft['token']) {
                    throw new RuntimeException('Players, courts or results changed since the preview. Preview it again.');
                }

                $this->store($locked, $draft, $actor);
            }

            $locked->increment('queue_version');
        });
    }

    /** Stop following a schedule. Matches already made stay. */
    public function remove(OpenPlaySession $session, ?OpenPlayGroup $group, User $actor): void
    {
        $this->transaction(function () use ($session, $group, $actor): void {
            $locked = OpenPlaySession::query()->lockForUpdate()->findOrFail($session->id);
            $schedule = $this->active($locked, $group);

            if ($schedule === null) {
                return;
            }

            $this->end($schedule);
            $locked->increment('queue_version');
            $this->auditLog->log('open_play.schedule.removed', $locked, (int) $locked->tenant_id, $actor, ['schedule' => $schedule->id, 'group' => $group?->name], []);
        });
    }

    /** End the schedules of lines that no longer exist, after the groups changed. */
    public function prune(OpenPlaySession $session): void
    {
        $lines = $this->lines($session)->map(fn (?OpenPlayGroup $group): int => (int) $group?->id);

        OpenPlaySchedule::query()
            ->where('open_play_session_id', $session->id)
            ->whereNull('ended_at')
            ->get()
            ->reject(fn (OpenPlaySchedule $schedule): bool => $lines->contains((int) $schedule->open_play_group_id))
            ->each(fn (OpenPlaySchedule $schedule) => $this->end($schedule));
    }

    /** Leave out a planned match, or put it back. */
    public function skip(OpenPlaySession $session, OpenPlayScheduleMatch $slot, bool $isSkipped): void
    {
        $this->transaction(function () use ($session, $slot, $isSkipped): void {
            $locked = OpenPlaySession::query()->lockForUpdate()->findOrFail($session->id);
            $this->ensureOpen($locked);
            $current = OpenPlayScheduleMatch::query()->with('match')->findOrFail($slot->id);

            if (! in_array($current->state(), ['planned', 'skipped'], true)) {
                throw new RuntimeException('That match already started. Cancel it from its court instead.');
            }

            $current->update(['open_play_match_id' => null, 'skipped_at' => $isSkipped ? now() : null]);
            $locked->increment('queue_version');
        });
    }

    /**
     * Fill a planned match with one the host's device made from it while offline.
     *
     * The match was played either way, so one that no longer fits the plan (the
     * schedule was rebuilt, or its players differ) stays a match of its own.
     */
    public function attach(OpenPlaySession $session, int $slotId, OpenPlayMatch $match): void
    {
        $slot = OpenPlayScheduleMatch::query()
            ->whereHas('schedule', fn ($query) => $query->where('open_play_session_id', $session->id)->whereNull('ended_at'))
            ->with('match')
            ->lockForUpdate()
            ->find($slotId);
        $sides = fn (array $teamA, array $teamB): array => collect([$teamA, $teamB])
            ->map(fn (array $team): array => collect($team)->map(fn ($id): int => (int) $id)->sort()->values()->all())
            ->all();

        if ($slot === null || $slot->state() !== 'planned'
            || $sides($slot->team_a, $slot->team_b) !== $sides($match->team_a, $match->team_b)) {
            return;
        }

        $match->update(['round_number' => $slot->round_number]);
        $slot->update(['open_play_match_id' => $match->id]);
    }

    /**
     * The planned matches that can go on court now, in order.
     *
     * Players in an earlier match wait for it. When that would leave a court empty,
     * a match from the next few rounds comes forward, so one slow court never stops
     * the others. A match with someone absent holds nobody up.
     *
     * @return Collection<int, OpenPlayScheduleMatch>
     */
    public function ready(OpenPlaySchedule $schedule, int $limit): Collection
    {
        $people = $this->people($schedule);
        $isSynchronized = (bool) ($schedule->settings['synchronized'] ?? false);
        $open = $schedule->slots->filter(fn (OpenPlayScheduleMatch $slot): bool => $slot->state() === 'live'
            || ($slot->state() === 'planned' && $this->isPresent($schedule, $slot, $people)));
        $lastRound = (int) $open->first()?->round_number + ($isSynchronized ? 0 : self::ROUNDS_AHEAD);
        $planned = $open->filter(fn (OpenPlayScheduleMatch $slot): bool => $slot->state() === 'planned' && $slot->round_number <= $lastRound);
        $ready = collect();
        $playing = [];

        foreach ([true, false] as $isInTurn) {
            $spokenFor = $playing;

            foreach ($planned as $slot) {
                $ids = array_flip($slot->playerIds());

                if ($ready->count() < $limit && ! $ready->contains($slot)
                    && array_intersect_key($spokenFor, $ids) === []
                    && collect($slot->playerIds())->every(fn (int $id): bool => $this->isFree($people[$id]))) {
                    $ready->push($slot);
                    $playing += $ids;
                    $spokenFor += $ids;
                } elseif ($isInTurn) {
                    $spokenFor += $ids;
                }
            }
        }

        return $ready;
    }

    /**
     * Who stands in the way of a planned match: gone for good, or not free now.
     *
     * @param  Collection<int, OpenPlayParticipant>  $people
     * @return array{gone: list<int>, away: list<int>}
     */
    public function missing(OpenPlaySchedule $schedule, OpenPlayScheduleMatch $slot, Collection $people): array
    {
        $gone = [];
        $away = [];

        foreach ($slot->playerIds() as $id) {
            $player = $people[$id] ?? null;

            if ($player === null
                || ! in_array($player->status, ['registered', 'checked_in', 'completed'], true)
                || $player->participant_state === ParticipantState::Withdrawn
                || (int) $player->open_play_group_id !== (int) $schedule->open_play_group_id) {
                $gone[] = $id;
            } elseif (! in_array($player->participant_state, self::PRESENT, true)) {
                $away[] = $id;
            }
        }

        return ['gone' => $gone, 'away' => $away];
    }

    /** @return Collection<int, OpenPlayParticipant> */
    public function people(OpenPlaySchedule $schedule): Collection
    {
        return OpenPlayParticipant::query()
            ->where('open_play_session_id', $schedule->open_play_session_id)
            ->with('user.playerProfile')
            ->get()
            ->keyBy('id')
            ->toBase();
    }

    /** @throws ValidationException When the session has no such line. */
    public function groupOf(OpenPlaySession $session, int|string|null $groupId): ?OpenPlayGroup
    {
        $groups = $this->skillGroups->of($session);
        $group = $groupId === null ? null : $groups->find((int) $groupId);

        if (($groupId !== null && $group === null) || ($groupId === null && $groups->isNotEmpty())) {
            throw ValidationException::withMessages(['group_id' => 'Choose one of this session\'s groups. Refresh if they just changed.']);
        }

        return $group;
    }

    /** @param  Collection<int, OpenPlayParticipant>  $people */
    private function isPresent(OpenPlaySchedule $schedule, OpenPlayScheduleMatch $slot, Collection $people): bool
    {
        return $this->missing($schedule, $slot, $people) === ['gone' => [], 'away' => []];
    }

    private function isFree(OpenPlayParticipant $player): bool
    {
        return $player->participant_state === ParticipantState::Waiting
            && ($player->rest_until === null || $player->rest_until->isPast());
    }

    private function ensureOpen(OpenPlaySession $session): void
    {
        if ($session->status->isTerminal()) {
            throw new RuntimeException('This session has already finished, so its schedule cannot be changed.');
        }
    }

    /**
     * Who and what a line's schedule can use.
     *
     * @return array<string, mixed>
     */
    private function line(OpenPlaySession $session, ?OpenPlayGroup $group): array
    {
        $isLive = $session->status->acceptsMatchmaking();
        $format = match (true) {
            ($session->play_mode ?? 'doubles') === 'singles' => 'singles',
            $session->team_mode === 'fixed_partners' => 'fixed',
            default => 'rotating',
        };
        $everyone = $session->participants()
            ->when($group !== null, fn ($query) => $query->where('open_play_group_id', $group->id))
            ->whereIn('status', ['registered', 'checked_in', 'completed'])
            ->orderBy('id')
            ->get();
        // Once play starts, only people who are here and not sitting out.
        $players = $everyone
            ->filter(fn (OpenPlayParticipant $p): bool => $p->participant_state !== ParticipantState::Withdrawn
                && (! $isLive || in_array($p->participant_state, self::PRESENT, true)))
            ->map(fn (OpenPlayParticipant $p): int => (int) $p->id)
            ->values();
        $sides = match ($format) {
            'rotating' => [],
            'singles' => $players->map(fn (int $id): array => [$id])->all(),
            'fixed' => $this->teams($session, $players),
        };
        $inTeams = $format === 'fixed' ? collect($sides)->flatten() : $players;
        $closed = OpenPlayCourtAllocation::query()
            ->where('open_play_session_id', $session->id)
            ->whereIn('status', CourtAllocationStatus::heldValues())
            ->pluck('court_id');
        $courts = collect($group?->courtIds() ?? $session->courts()->pluck('courts.id')->push($session->court_id)->filter()->all())
            ->map(fn ($id): int => (int) $id)
            ->unique()
            ->diff($closed->map(fn ($id): int => (int) $id))
            ->sort()
            ->values()
            ->all();
        $from = $session->starts_at !== null && $session->starts_at->isFuture() ? $session->starts_at : now();

        return [
            'format' => $format,
            'players' => $inTeams->values()->all(),
            'sides' => $sides,
            'courts' => $courts,
            'history' => $this->history($session, $players->all(), $format),
            'left_out' => $everyone->count() - $players->count(),
            'queue_matches' => $this->queueMatches($session, $group),
            'without_team' => $players->count() - $inTeams->count(),
            'limit' => $group?->games_per_player ?? $session->max_qualifying_games,
            'starts_at' => $from,
            'minutes_left' => $session->ends_at === null ? null : max(0, (int) $from->diffInMinutes($session->ends_at)),
        ];
    }

    /**
     * The host's registered teams with both partners in this line.
     *
     * @param  Collection<int, int>  $players
     * @return list<list<int>>
     */
    private function teams(OpenPlaySession $session, Collection $players): array
    {
        return $session->teams()
            ->where('is_playoff_team', false)
            ->with('members')
            ->orderBy('id')
            ->get()
            ->map(fn ($team): array => $team->members
                ->map(fn ($member): int => (int) $member->open_play_participant_id)
                ->filter(fn (int $id): bool => $players->contains($id))
                ->sort()
                ->values()
                ->all())
            ->filter(fn (array $team): bool => count($team) === 2)
            ->values()
            ->all();
    }

    /**
     * Games, partners and opponents so far, from every match that counts.
     *
     * @param  list<int>  $players
     * @return array{games?: array<int, int>, partners?: array<string, int>, opponents?: array<string, int>}
     */
    private function history(OpenPlaySession $session, array $players, string $format): array
    {
        $isIn = array_flip($players);
        $games = $partners = $opponents = [];

        OpenPlayMatch::query()
            ->where('open_play_session_id', $session->id)
            ->where(fn ($query) => $query->whereNull('stage')->orWhere('stage', '!=', 'playoff'))
            ->whereNotIn('status', self::NOT_PLAYED)
            ->orderBy('id')
            ->get(['id', 'team_a', 'team_b'])
            ->each(function (OpenPlayMatch $match) use ($isIn, $format, &$games, &$partners, &$opponents): void {
                $sides = [array_map('intval', $match->team_a ?? []), array_map('intval', $match->team_b ?? [])];

                foreach (array_merge(...$sides) as $id) {
                    if (isset($isIn[$id])) {
                        $games[$id] = ($games[$id] ?? 0) + 1;
                    }
                }

                foreach ($format === 'rotating' ? $sides : [] as $side) {
                    if (count($side) === 2 && isset($isIn[$side[0]], $isIn[$side[1]])) {
                        $key = RoundRobinScheduler::key($side[0], $side[1]);
                        $partners[$key] = ($partners[$key] ?? 0) + 1;
                    }
                }

                foreach (array_filter($sides[0], fn (int $id): bool => isset($isIn[$id])) as $a) {
                    foreach (array_filter($sides[1], fn (int $id): bool => isset($isIn[$id])) as $b) {
                        $key = RoundRobinScheduler::key($a, $b);
                        $opponents[$key] = ($opponents[$key] ?? 0) + 1;
                    }
                }
            });

        return $games === [] ? [] : ['games' => $games, 'partners' => $partners, 'opponents' => $opponents];
    }

    /** Matches made from the queue that still hold players or courts. */
    private function queueMatches(OpenPlaySession $session, ?OpenPlayGroup $group): int
    {
        return $session->matches()
            ->when($group !== null, fn ($query) => $query->where('open_play_group_id', $group->id))
            ->where(fn ($query) => $query->whereNull('stage')->orWhere('stage', '!=', 'playoff'))
            ->whereNotIn('status', [MatchLifecycleStatus::Completed->value, ...self::NOT_PLAYED])
            ->whereNotIn('id', OpenPlayScheduleMatch::query()->whereNotNull('open_play_match_id')->select('open_play_match_id'))
            ->count();
    }

    /** Places in one match for one player or team: 4 players, or 2 sides. */
    private function units(array $line): array
    {
        return $line['format'] === 'rotating'
            ? ['count' => count($line['players']), 'per_match' => 4]
            : ['count' => count($line['sides']), 'per_match' => 2];
    }

    private function perRound(array $line): int
    {
        $units = $this->units($line);

        return min(count($line['courts']), intdiv($units['count'], $units['per_match']));
    }

    /** The most rounds that fit before the session ends. Null when it has no end. */
    private function roundsThatFit(array $line, int $minutes, int $break): ?int
    {
        return $line['minutes_left'] === null ? null : intdiv($line['minutes_left'] + $break, $minutes + $break);
    }

    /**
     * What the host chose, or a sensible start that fits the time.
     *
     * @param  array<string, mixed>  $input
     * @return Settings
     */
    private function settings(array $line, array $input): array
    {
        $minutes = (int) ($input['minutes'] ?? 15);
        $break = (int) ($input['break'] ?? 3);
        $target = $input['target'] ?? null;
        $amount = isset($input['amount']) ? (int) $input['amount'] : null;

        if ($target === null) {
            $units = $this->units($line);
            $fit = max(1, $this->roundsThatFit($line, $minutes, $break) ?? 7);
            $perRound = max(1, $this->perRound($line));
            $everyone = (int) ceil($units['count'] * ($units['count'] - 1) / 2 / $perRound);

            [$target, $amount] = match (true) {
                $line['limit'] !== null && $line['limit'] > 0 => ['games', (int) $line['limit']],
                $line['format'] !== 'rotating' && $everyone <= $fit => ['everyone', null],
                default => ['rounds', min($fit, 7, max(1, $units['count'] - 1))],
            };
        }

        return [
            'target' => (string) $target,
            'amount' => $target === 'everyone' ? null : $amount,
            'minutes' => $minutes,
            'break' => $break,
            'synchronized' => (bool) ($input['synchronized'] ?? false),
        ];
    }

    /**
     * Settings no valid schedule can meet, with choices that would work.
     *
     * @param  Settings  $settings
     * @return list<array{message: string, options: list<array<string, mixed>>}>
     */
    private function problems(array $line, array $settings): array
    {
        $units = $this->units($line);
        $noun = $line['format'] === 'fixed' ? 'teams' : 'players';
        $problems = [];

        if ($units['count'] < $units['per_match']) {
            $problems[] = ['message' => match ($line['format']) {
                'fixed' => 'Needs at least 2 teams with both partners here. There '.($units['count'] === 1 ? 'is 1.' : 'are none.'),
                default => "Needs at least {$units['per_match']} players. There ".($units['count'] === 1 ? 'is 1.' : "are {$units['count']}."),
            }, 'options' => []];
        }

        if ($line['courts'] === []) {
            $problems[] = ['message' => 'Needs at least 1 open court.', 'options' => []];
        }

        if ($line['format'] === 'rotating' && $settings['target'] === 'everyone') {
            $problems[] = ['message' => 'Everyone meets once works for singles and fixed partners. Choose rounds or games per player here.', 'options' => []];
        }

        if ($problems !== []) {
            return $problems;
        }

        $games = $settings['target'] === 'games' ? (int) $settings['amount'] : null;

        // Players who already played can't all be brought level, so that is only a warning.
        if ($games !== null && $line['history'] === [] && $units['count'] * $games % $units['per_match'] !== 0) {
            $options = collect([$games - 1, $games + 1, $games - 2, $games + 2, $games - 3, $games + 3])
                ->filter(fn (int $n): bool => $n >= 1 && $units['count'] * $n % $units['per_match'] === 0)
                ->take(2)
                ->sort()
                ->map(fn (int $n): array => ['label' => "{$n} games each", 'target' => 'games', 'amount' => $n])
                ->values()
                ->all();

            return [['message' => "{$units['count']} {$noun} can't all play exactly {$games} ".($games === 1 ? 'game' : 'games').'. Someone would be left without a full match.', 'options' => $options]];
        }

        $rounds = $this->expectedRounds($line, $settings);

        if ($rounds > self::MAX_ROUNDS) {
            return [['message' => "That needs about {$rounds} rounds. A schedule can have up to ".self::MAX_ROUNDS.'.', 'options' => $this->shorter($line, $settings, self::MAX_ROUNDS)]];
        }

        $tooLong = $this->tooLong($line, $settings, $rounds);

        return $tooLong === null ? [] : [$tooLong];
    }

    /** The fewest rounds the settings can take. */
    private function expectedRounds(array $line, array $settings): int
    {
        $units = $this->units($line);
        $perRound = $this->perRound($line);
        $played = array_sum($line['history']['games'] ?? []) / ($line['format'] === 'fixed' ? 2 : 1);

        return match ($settings['target']) {
            'rounds' => (int) $settings['amount'],
            'games' => (int) ceil(max(0, $units['count'] * $settings['amount'] - $played) / $units['per_match'] / $perRound),
            default => (int) ceil($units['count'] * ($units['count'] - 1) / 2 / $perRound),
        };
    }

    /** @return array{message: string, options: list<array<string, mixed>>}|null */
    private function tooLong(array $line, array $settings, int $rounds): ?array
    {
        $fit = $this->roundsThatFit($line, $settings['minutes'], $settings['break']);

        if ($fit === null || $rounds <= $fit) {
            return null;
        }

        $need = $rounds * $settings['minutes'] + ($rounds - 1) * $settings['break'];

        return [
            'message' => "{$rounds} rounds need about {$need} minutes. The session has {$line['minutes_left']} left.",
            'options' => $fit < 1 ? [] : $this->shorter($line, $settings, $fit),
        ];
    }

    /** @return list<array<string, mixed>> */
    private function shorter(array $line, array $settings, int $rounds): array
    {
        $units = $this->units($line);
        $options = [['label' => $rounds.($rounds === 1 ? ' round' : ' rounds'), 'target' => 'rounds', 'amount' => $rounds]];

        if ($settings['target'] === 'games' && $line['history'] === []) {
            for ($games = (int) $settings['amount'] - 1; $games >= 1; $games--) {
                $isWhole = $units['count'] * $games % $units['per_match'] === 0;

                if ($isWhole && $this->expectedRounds($line, ['amount' => $games] + $settings) <= $rounds) {
                    $options[] = ['label' => $games.($games === 1 ? ' game each' : ' games each'), 'target' => 'games', 'amount' => $games];

                    break;
                }
            }
        }

        return $options;
    }

    /**
     * @param  Settings  $settings
     * @return list<list<array{team_a: list<int>, team_b: list<int>, court_id: int}>>
     */
    private function build(array $line, array $settings, int $seed): array
    {
        $rounds = $settings['target'] === 'rounds' ? $settings['amount'] : null;
        $limits = array_filter([$settings['target'] === 'games' ? $settings['amount'] : null, $settings['target'] === 'rounds' ? $line['limit'] : null]);
        $limit = $limits === [] ? null : min($limits);
        $courts = count($line['courts']);
        $scheduler = new RoundRobinScheduler;
        $built = $line['format'] === 'rotating'
            ? $scheduler->rotating($line['players'], $courts, $rounds, $limit, $seed, $line['history'])
            : $scheduler->fixedSides($line['sides'], $courts, $rounds, $limit, $seed, $line['history']);

        return array_map(fn (array $round): array => array_map(fn (array $match, int $index): array => [
            'team_a' => $match[0],
            'team_b' => $match[1],
            'court_id' => $line['courts'][$index],
        ], $round, array_keys($round)), $built);
    }

    /** @return array<string, mixed> */
    private function summary(array $line, array $settings, array $rounds): array
    {
        $games = array_fill_keys($line['players'], 0);
        $byes = $longest = $waiting = $games;
        $partners = $line['history']['partners'] ?? [];
        $opponents = $line['history']['opponents'] ?? [];
        $matches = 0;

        foreach ($rounds as $round) {
            $playing = [];

            foreach ($round as $match) {
                $matches++;
                $playing += array_flip([...$match['team_a'], ...$match['team_b']]);

                foreach ($line['format'] === 'rotating' ? [$match['team_a'], $match['team_b']] : [] as $side) {
                    $key = RoundRobinScheduler::key($side[0], $side[1]);
                    $partners[$key] = ($partners[$key] ?? 0) + 1;
                }

                foreach ($match['team_a'] as $a) {
                    foreach ($match['team_b'] as $b) {
                        $key = RoundRobinScheduler::key($a, $b);
                        $opponents[$key] = ($opponents[$key] ?? 0) + 1;
                    }
                }
            }

            foreach ($line['players'] as $id) {
                if (isset($playing[$id])) {
                    $games[$id]++;
                    $waiting[$id] = 0;
                } else {
                    $byes[$id]++;
                    $longest[$id] = max($longest[$id], ++$waiting[$id]);
                }
            }
        }

        $count = count($rounds);
        $minutes = $count === 0 ? 0 : $count * $settings['minutes'] + ($count - 1) * $settings['break'];

        return [
            'players' => count($line['players']),
            'courts' => count($line['courts']),
            'rounds' => $count,
            'matches' => $matches,
            'games_min' => $games === [] ? 0 : min($games),
            'games_max' => $games === [] ? 0 : max($games),
            'court_use' => $count === 0 || $line['courts'] === [] ? 0 : (int) round($matches / ($count * count($line['courts'])) * 100),
            'minutes' => $minutes,
            'ends_at' => $count === 0 ? null : $line['starts_at']->copy()->addMinutes($minutes)->toIso8601String(),
            'longest_rest' => $longest === [] ? 0 : max($longest),
            'partner_repeats' => count(array_filter($partners, fn (int $times): bool => $times > 1)),
            'most_meetings' => $opponents === [] ? 0 : max($opponents),
            'player_games' => $games,
            'player_byes' => $byes,
        ];
    }

    /** @return list<string> */
    private function warnings(array $line, array $settings, array $rounds, array $summary): array
    {
        $warnings = [];

        if ($line['left_out'] > 0) {
            $warnings[] = $line['left_out'].($line['left_out'] === 1 ? ' player is' : ' players are').' left out: not checked in, or sitting out.';
        }

        if ($line['without_team'] > 0) {
            $warnings[] = $line['without_team'].($line['without_team'] === 1 ? ' player has' : ' players have').' no team, so they have no matches. Add them in Teams.';
        }

        if ($rounds === []) {
            return $warnings;
        }

        if ($line['queue_matches'] > 0) {
            $warnings[] = $line['queue_matches'].($line['queue_matches'] === 1 ? ' match' : ' matches').' from the queue '.($line['queue_matches'] === 1 ? 'finishes' : 'finish').' first. The schedule starts as '.($line['queue_matches'] === 1 ? 'its court frees' : 'their courts free').' up.';
        }

        // Games already played count, so compare totals.
        $totals = [];

        foreach ($summary['player_games'] as $id => $games) {
            $totals[$id] = $games + ($line['history']['games'][$id] ?? 0);
        }

        if (max($totals) !== min($totals)) {
            $warnings[] = 'Games are not equal: '.min($totals).' to '.max($totals).' per player.'.$this->evenChoice($line, $settings);
        }

        if ($settings['target'] === 'rounds' && $summary['rounds'] < $settings['amount']) {
            $warnings[] = "Stops after {$summary['rounds']} rounds, because everyone reaches the limit of {$line['limit']} games.";
        }

        $idle = $summary['courts'] - $this->perRound($line);

        if ($idle > 0) {
            $warnings[] = $idle.($idle === 1 ? ' court stays' : ' courts stay').' empty: there aren\'t enough players to fill every court.';
        }

        if ($line['format'] === 'rotating' && $summary['partner_repeats'] > 0) {
            $warnings[] = $summary['partner_repeats'].($summary['partner_repeats'] === 1 ? ' pair partners' : ' pairs partner').' more than once.';
        }

        if ($summary['longest_rest'] > 2) {
            $warnings[] = "Someone sits out {$summary['longest_rest']} rounds in a row. More courts or fewer players would shorten that.";
        }

        return $warnings;
    }

    /** The nearest number of rounds that gives everyone the same games. */
    private function evenChoice(array $line, array $settings): string
    {
        if ($settings['target'] !== 'rounds' || $line['history'] !== []) {
            return '';
        }

        $units = $this->units($line);
        $places = $this->perRound($line) * $units['per_match'];
        $most = min(self::MAX_ROUNDS, $this->roundsThatFit($line, $settings['minutes'], $settings['break']) ?? self::MAX_ROUNDS);

        $even = collect(range(1, max(1, $most)))
            ->filter(fn (int $rounds): bool => $rounds * $places % $units['count'] === 0)
            ->sortBy(fn (int $rounds): int => abs($rounds - (int) $settings['amount']))
            ->first();

        return $even === null ? '' : " {$even} ".($even === 1 ? 'round' : 'rounds').' would even it out.';
    }

    /** Changes whenever the preview would. */
    private function token(OpenPlaySession $session, array $line, array $settings, int $seed): string
    {
        return hash('sha256', json_encode([
            $session->id,
            $line['format'],
            $line['players'],
            $line['sides'],
            $line['courts'],
            $line['history'],
            $line['limit'],
            $settings,
            $seed,
        ], JSON_THROW_ON_ERROR));
    }

    /** @param  array<string, mixed>  $draft */
    private function store(OpenPlaySession $session, array $draft, User $actor): void
    {
        $schedule = $this->active($session, $draft['group']);
        $before = $schedule === null ? [] : ['seed' => $schedule->seed, 'settings' => $schedule->settings, 'version' => $schedule->version];
        $values = ['format' => $draft['format'], 'seed' => $draft['seed'], 'settings' => $draft['settings']];

        if ($schedule === null) {
            $schedule = OpenPlaySchedule::query()->create($values + [
                'open_play_session_id' => $session->id,
                'open_play_group_id' => $draft['group']?->id,
                'created_by' => $actor->id,
            ]);
        } else {
            $this->dropUnstarted($schedule);
            $schedule->update($values + ['version' => $schedule->version + 1]);
        }

        $lastRound = (int) $schedule->slots()->max('round_number');
        $rows = [];

        foreach ($draft['rounds'] as $round => $matches) {
            foreach ($matches as $position => $match) {
                $rows[] = [
                    'open_play_schedule_id' => $schedule->id,
                    'round_number' => $lastRound + $round + 1,
                    'position' => $position + 1,
                    'court_id' => $match['court_id'],
                    'team_a' => json_encode($match['team_a']),
                    'team_b' => json_encode($match['team_b']),
                    'created_at' => now(),
                    'updated_at' => now(),
                ];
            }
        }

        foreach (array_chunk($rows, 100) as $chunk) {
            OpenPlayScheduleMatch::query()->insert($chunk);
        }

        $this->auditLog->log(
            $before === [] ? 'open_play.schedule.created' : 'open_play.schedule.rebuilt',
            $session,
            (int) $session->tenant_id,
            $actor,
            $before,
            $values + ['schedule' => $schedule->id, 'group' => $draft['group']?->name, 'version' => $schedule->version, 'matches' => count($rows)],
        );
    }

    /** Planned and skipped matches only. Anything with a match in play or a result stays. */
    private function dropUnstarted(OpenPlaySchedule $schedule): void
    {
        $drop = $schedule->slots()->with('match')->get()
            ->filter(fn (OpenPlayScheduleMatch $slot): bool => in_array($slot->state(), ['planned', 'skipped'], true));

        OpenPlayScheduleMatch::query()->whereKey($drop->modelKeys())->delete();
    }

    private function end(OpenPlaySchedule $schedule): void
    {
        $this->dropUnstarted($schedule);

        // Nothing was played from it, so there is nothing to keep.
        $schedule->slots()->exists() ? $schedule->update(['ended_at' => now()]) : $schedule->delete();
    }
}
