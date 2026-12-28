<?php

namespace App\Support\OpenPlay;

use App\Enums\CourtAllocationStatus;
use App\Enums\ParticipantState;
use App\Models\OpenPlayGroup;
use App\Models\OpenPlayParticipant;
use App\Models\OpenPlaySession;
use App\Models\User;
use App\Services\OpenPlay\Registrations;
use App\Services\OpenPlay\SkillGroups;

/** How a session's skill groups look to its players and its host. */
class GroupView
{
    /** Here and able to play, now or after their match. */
    private const array PRESENT = [
        ParticipantState::Waiting,
        ParticipantState::Reserved,
        ParticipantState::Called,
        ParticipantState::OnCourt,
        ParticipantState::Playing,
    ];

    /**
     * The groups anyone may see, and the ones the viewer may pick when registering.
     *
     * @return array<string, mixed>
     */
    public static function setup(OpenPlaySession $session, ?int $viewerId): array
    {
        $service = app(SkillGroups::class);
        $groups = $service->of($session);
        $viewer = $viewerId === null || $groups->isEmpty() ? null : User::query()->find($viewerId);
        $mine = $viewer === null ? null : $session->participants->firstWhere('user_id', $viewerId);
        $headcount = $groups->isEmpty() ? [] : $service->headcount($session);
        $registrations = app(Registrations::class);
        $choices = $viewer === null
            ? ['open' => [], 'full' => []]
            : $registrations->groupChoices($session, $registrations->candidate($viewer));

        return [
            'assignment' => SkillGroups::assignment($session),
            'allow_mixed' => SkillGroups::allowsMixing($session),
            'groups' => $groups->map(fn (OpenPlayGroup $group): array => [
                'id' => (string) $group->id,
                'name' => $group->name,
                'levels' => $group->levels ?? [],
                'min_rating' => $group->min_rating,
                'max_rating' => $group->max_rating,
                'max_players' => $group->max_players,
                'match_format' => $group->match_format,
                'games_per_player' => $group->games_per_player,
                'target_score' => $group->target_score,
                'win_by' => $group->win_by,
                'score_cap' => $group->score_cap,
                'time_limit_minutes' => $group->time_limit_minutes,
                'playoff_config' => $group->playoff_config,
                'competition_stage' => $group->competitionStage()->value,
                'auto_match' => $group->auto_match,
                'rules' => $group->rules,
                'courts' => $group->courts->map(fn ($court): array => ['id' => (string) $court->id, 'name' => (string) $court->name])->values()->all(),
                'player_count' => $headcount[(int) $group->id] ?? 0,
            ])->values()->all(),
            'my_group_id' => $mine === null || $mine->status === 'cancelled' || $mine->open_play_group_id === null
                ? null
                : (string) $mine->open_play_group_id,
            'my_options' => array_map('strval', $choices['open']),
            // These fit too, but joining means waiting for a spot in them.
            'my_full_options' => array_map('strval', $choices['full']),
        ];
    }

    /**
     * Where each player is placed, and where they would fit, for the host.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function placing(OpenPlaySession $session): array
    {
        $service = app(SkillGroups::class);
        $groups = $service->of($session);

        if ($groups->isEmpty()) {
            return [];
        }

        $headcount = $service->headcount($session);
        $placing = [];

        foreach ($session->participants as $participant) {
            $isOpen = $participant->open_play_group_id === null
                && $participant->group_source !== 'host'
                && in_array($participant->status, ['registered', 'checked_in'], true);
            $suggested = $isOpen ? $service->suggest($session, $groups, $participant, $headcount) : null;

            // Each suggestion takes a seat, so the list never promises more than fits.
            if ($suggested !== null) {
                $headcount[(int) $suggested->id] = ($headcount[(int) $suggested->id] ?? 0) + 1;
            }

            $placing[(int) $participant->id] = [
                'level' => SkillGroups::level($participant),
                'event_level' => $participant->event_level,
                'group_id' => $participant->open_play_group_id === null ? null : (string) $participant->open_play_group_id,
                'preferred_group_id' => $participant->preferred_group_id === null ? null : (string) $participant->preferred_group_id,
                'suggested_group_id' => $suggested === null ? null : (string) $suggested->id,
            ];
        }

        return $placing;
    }

    /**
     * Each group's line right now, and whether it has enough players to go on.
     *
     * @return list<array<string, mixed>>
     */
    public static function live(OpenPlaySession $session): array
    {
        $service = app(SkillGroups::class);
        $groups = $service->of($session);
        $needed = ($session->play_mode ?? 'doubles') === 'singles' ? 2 : 4;
        $players = $groups->isEmpty()
            ? collect()
            : $session->participants()->whereNotNull('open_play_group_id')->get()->groupBy('open_play_group_id');

        $wait = $groups->isEmpty() ? null : WaitEstimate::for($session);
        $closed = $session->courtAllocations()
            ->where(fn ($query) => $query->whereNotNull('hold_status')->orWhereIn('status', CourtAllocationStatus::heldValues()))
            ->pluck('court_id')
            ->map(fn ($id): int => (int) $id)
            ->all();

        return $groups->map(function (OpenPlayGroup $group) use ($session, $service, $groups, $needed, $players, $wait, $closed): array {
            $states = ($players[$group->id] ?? collect())->map(fn (OpenPlayParticipant $p): ?ParticipantState => $p->participant_state);
            $shortBy = max(0, $needed - $states->filter(fn (?ParticipantState $state): bool => in_array($state, self::PRESENT, true))->count());

            return [
                'id' => (string) $group->id,
                'name' => $group->name,
                'levels' => $group->levels ?? [],
                'format_label' => $group->rotationStrategy($session)->label(),
                'auto_match' => $group->auto_match,
                'court_ids' => array_map('strval', $group->courtIds()),
                'waiting' => $states->filter(fn (?ParticipantState $state): bool => $state === ParticipantState::Waiting)->count(),
                'estimated_wait_minutes' => $wait?->minutes(
                    $states->filter(fn (?ParticipantState $state): bool => $state === ParticipantState::Waiting)->count(),
                    array_values(array_diff($group->courtIds(), $closed)),
                ),
                'stage' => $group->competitionStage()->value,
                'playoffs' => empty($group->playoff_config['enabled']) ? null : [
                    'name' => $group->playoff_config['name'] ?? "{$group->name} playoffs",
                    'format' => $group->playoff_config['format'] ?? 'single_elimination',
                    'qualify_count' => (int) ($group->playoff_config['qualify_count'] ?? 0),
                ],
                'short_by' => $shortBy,
                'alternatives' => $shortBy === 0
                    ? []
                    : $service->alternatives($group, $groups)
                        ->map(fn (OpenPlayGroup $other): array => ['id' => (string) $other->id, 'name' => $other->name])
                        ->all(),
            ];
        })->values()->all();
    }
}
