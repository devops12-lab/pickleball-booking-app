<?php

namespace App\Support\OpenPlay;

use App\Models\Court;
use App\Models\OpenPlayGroup;
use App\Models\OpenPlayParticipant;
use App\Models\OpenPlaySchedule;
use App\Models\OpenPlayScheduleMatch;
use App\Models\OpenPlaySession;
use App\Services\OpenPlay\RoundSchedules;
use App\Support\Compat\Contract;
use App\Support\PublicPlayer;
use Illuminate\Support\Collection;

/** How schedules look: a preview before saving, and the rounds being played. */
class ScheduleView
{
    /**
     * @param  array<string, mixed>  $draft  From RoundSchedules::draft.
     * @param  Collection<int, OpenPlayParticipant>  $people
     * @param  Collection<int, string>  $courtNames
     * @return array<string, mixed>
     */
    public static function draft(array $draft, Collection $people, Collection $courtNames): array
    {
        $people = self::cards($people, true);
        $summary = $draft['summary'];
        $players = array_map(fn (int $id): array => self::person($people, $id) + [
            'participant_id' => (string) $id,
            'games' => $summary['player_games'][$id] ?? 0,
            'rests' => $summary['player_byes'][$id] ?? 0,
        ], $draft['line']['players']);
        unset($summary['player_games'], $summary['player_byes']);

        return [
            'group_id' => $draft['group'] === null ? null : (string) $draft['group']->id,
            'group_name' => $draft['group']?->name,
            'format' => $draft['format'],
            'settings' => $draft['settings'],
            'seed' => $draft['seed'],
            'token' => $draft['token'],
            'problems' => $draft['problems'],
            'warnings' => $draft['warnings'],
            'summary' => $summary,
            'players' => $players,
            'rounds' => array_map(fn (array $round, int $index): array => [
                'number' => $index + 1,
                'matches' => array_map(fn (array $match): array => [
                    'court_name' => $courtNames[$match['court_id']] ?? null,
                    'team_a' => self::people($people, $match['team_a']),
                    'team_b' => self::people($people, $match['team_b']),
                ], $round),
                'resting' => self::resting($people, $draft['line']['players'], array_map(fn (array $m): array => [...$m['team_a'], ...$m['team_b']], $round)),
            ], $draft['rounds'], array_keys($draft['rounds'])),
        ];
    }

    /**
     * Every schedule the session follows, round by round.
     *
     * @return list<array<string, mixed>>
     */
    public static function saved(OpenPlaySession $session, ?int $viewerId): array
    {
        $service = app(RoundSchedules::class);
        $courtNames = self::courtNames($session);
        $canManage = $viewerId !== null && Contract::canManageOpenPlay($session, $viewerId);

        return self::active($session)->map(function (OpenPlaySchedule $schedule) use ($service, $courtNames, $canManage, $viewerId): array {
            $participants = $service->people($schedule);
            $people = self::cards($participants, $canManage, $viewerId);
            $everyone = $schedule->slots->flatMap(fn (OpenPlayScheduleMatch $slot): array => $slot->playerIds())->unique()->sort()->values()->all();

            return [
                'group_id' => $schedule->open_play_group_id === null ? null : (string) $schedule->open_play_group_id,
                'group_name' => $schedule->group?->name,
                'format' => $schedule->format,
                'settings' => $schedule->settings,
                'seed' => $schedule->seed,
                'version' => $schedule->version,
                'rounds' => $schedule->slots->groupBy('round_number')->map(fn (Collection $slots, int $round): array => [
                    'number' => $round,
                    'matches' => $slots->map(function (OpenPlayScheduleMatch $slot) use ($schedule, $service, $participants, $people, $courtNames): array {
                        $state = $slot->state();
                        $missing = $state === 'planned' ? $service->missing($schedule, $slot, $participants) : ['gone' => [], 'away' => []];

                        return [
                            'id' => (string) $slot->id,
                            'state' => $missing['gone'] !== [] ? 'blocked' : $state,
                            'match_id' => $slot->open_play_match_id === null ? null : (string) $slot->open_play_match_id,
                            'court_name' => $courtNames[(int) ($slot->match?->court_id ?? $slot->court_id)] ?? null,
                            'team_a' => self::people($people, $slot->team_a),
                            'team_b' => self::people($people, $slot->team_b),
                            'score' => $state === 'done' ? $slot->match?->score : null,
                            'winner_side' => $state === 'done' ? $slot->match?->winner_side : null,
                            'waiting_for' => array_map(fn (int $id): string => self::person($people, $id)['name'], [...$missing['gone'], ...$missing['away']]),
                        ];
                    })->values()->all(),
                    'resting' => self::resting($people, $everyone, $slots->map(fn (OpenPlayScheduleMatch $slot): array => $slot->playerIds())->all()),
                ])->values()->all(),
            ];
        })->values()->all();
    }

    /**
     * Where each schedule stands, for the live board.
     *
     * @return list<array<string, mixed>>
     */
    public static function live(OpenPlaySession $session): array
    {
        $service = app(RoundSchedules::class);

        return self::active($session)->map(function (OpenPlaySchedule $schedule) use ($service): array {
            $people = $service->people($schedule);
            $states = $schedule->slots->countBy(fn (OpenPlayScheduleMatch $slot): string => $slot->state());
            $planned = $schedule->slots->filter(fn (OpenPlayScheduleMatch $slot): bool => $slot->state() === 'planned');
            $scheduled = $schedule->slots->flatMap(fn (OpenPlayScheduleMatch $slot): array => $slot->playerIds())->unique();

            return [
                'group_id' => $schedule->open_play_group_id === null ? null : (string) $schedule->open_play_group_id,
                'group_name' => $schedule->group?->name,
                'total' => $schedule->slots->count() - ($states['skipped'] ?? 0),
                'done' => $states['done'] ?? 0,
                'open' => $planned->count(),
                'round' => $schedule->slots->first(fn (OpenPlayScheduleMatch $slot): bool => in_array($slot->state(), ['planned', 'live'], true))?->round_number,
                'last_round' => (int) $schedule->slots->max('round_number'),
                // Matches with someone who left the line can't be played as planned.
                'blocked' => $planned->filter(fn (OpenPlayScheduleMatch $slot): bool => $service->missing($schedule, $slot, $people)['gone'] !== [])->count(),
                // Here, but on no match: they came after the schedule was made.
                'unscheduled' => $people->filter(fn (OpenPlayParticipant $p): bool => $p->status === 'checked_in'
                    && (int) $p->open_play_group_id === (int) $schedule->open_play_group_id
                    && ! $scheduled->contains((int) $p->id))->count(),
                'synchronized' => (bool) ($schedule->settings['synchronized'] ?? false),
                // What is left to play, so the device running the session can follow it offline.
                'plan' => $schedule->slots
                    ->filter(fn (OpenPlayScheduleMatch $slot): bool => in_array($slot->state(), ['planned', 'live'], true))
                    ->map(fn (OpenPlayScheduleMatch $slot): array => [
                        'id' => (string) $slot->id,
                        'round' => $slot->round_number,
                        'court_id' => $slot->court_id === null ? null : (string) $slot->court_id,
                        'team_a' => array_map('strval', $slot->team_a),
                        'team_b' => array_map('strval', $slot->team_b),
                        'match_id' => $slot->open_play_match_id === null ? null : (string) $slot->open_play_match_id,
                    ])
                    ->values()
                    ->all(),
            ];
        })->values()->all();
    }

    /** @return Collection<int, string> */
    public static function courtNames(OpenPlaySession $session): Collection
    {
        return $session->courts()->get()
            ->when($session->court_id !== null, fn (Collection $courts): Collection => $courts->concat(Court::query()->whereKey($session->court_id)->get()))
            ->toBase()
            ->mapWithKeys(fn (Court $court): array => [(int) $court->id => (string) $court->name]);
    }

    /** @return Collection<int, OpenPlaySchedule> */
    private static function active(OpenPlaySession $session): Collection
    {
        return $session->schedules()
            ->whereNull('ended_at')
            ->with(['slots.match', 'group'])
            ->orderBy('id')
            ->get()
            ->sortBy(fn (OpenPlaySchedule $schedule): int => $schedule->group instanceof OpenPlayGroup ? $schedule->group->sort_order : 0)
            ->toBase()
            ->values();
    }

    /**
     * Each player as this viewer may see them. The host sees everyone in full.
     *
     * @param  Collection<int, OpenPlayParticipant>  $participants
     * @return Collection<int, array<string, mixed>>
     */
    private static function cards(Collection $participants, bool $canManage, ?int $viewerId = null): Collection
    {
        return $participants->map(fn (OpenPlayParticipant $p): array => PublicPlayer::card($p->user, $canManage || (int) $p->user_id === $viewerId));
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $people
     * @return array<string, mixed>
     */
    private static function person(Collection $people, int|string $id): array
    {
        return $people[(int) $id] ?? ['id' => '', 'name' => 'Former player'];
    }

    /**
     * @param  array<int, int|string>  $ids
     * @return list<array<string, mixed>>
     */
    private static function people(Collection $people, array $ids): array
    {
        return array_values(array_map(fn (int|string $id): array => self::person($people, $id), $ids));
    }

    /**
     * @param  list<int>  $everyone
     * @param  array<int, list<int>>  $matches
     * @return list<string>
     */
    private static function resting(Collection $people, array $everyone, array $matches): array
    {
        return array_values(array_map(
            fn (int $id): string => self::person($people, $id)['name'],
            array_diff($everyone, array_merge(...array_values($matches))),
        ));
    }
}
