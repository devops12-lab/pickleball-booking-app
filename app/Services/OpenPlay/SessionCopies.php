<?php

namespace App\Services\OpenPlay;

use App\Models\Court;
use App\Models\OpenPlayGroup;
use App\Models\OpenPlaySession;
use App\Services\BookingAvailabilityService;
use App\Support\EventVisibility;
use App\Support\OpenPlay\JoinRules;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;

/**
 * Repeats a session's setup on another date. A copy is a session of its own: it
 * starts with no players, payments, matches or results.
 */
class SessionCopies
{
    public function __construct(private readonly BookingAvailabilityService $availability) {}

    /** Why the session can't be held then, or null when it can. */
    public function conflict(OpenPlaySession $session, CarbonInterface $startsAt): ?string
    {
        if ($startsAt->isPast()) {
            return 'That time has already passed.';
        }

        if ($session->isExternal()) {
            return null;
        }

        $timezone = (string) ($session->tenant?->venueProfile?->timezone ?: 'Asia/Manila');
        $start = Carbon::parse($startsAt)->setTimezone($timezone);
        $end = $start->copy()->addSeconds($this->seconds($session));

        $taken = $this->courts($session)->first(fn (Court $court): bool => ! $this->availability->isAvailable(
            $court,
            $start,
            $end,
            null,
            $timezone,
            null,
            (int) $session->host_id,
        ));

        return $taken === null ? null : "{$taken->name} isn't available then.";
    }

    /**
     * The session's setup as the create form would send it.
     *
     * @return array<string, mixed>
     */
    public function input(OpenPlaySession $session, CarbonInterface $startsAt, string $status): array
    {
        $start = Carbon::parse($startsAt)->utc();
        $courts = $this->courts($session);
        $lead = $session->registration_deadline === null
            ? 0
            : max(0, $session->starts_at->getTimestamp() - $session->registration_deadline->getTimestamp());

        return [
            'organizer_type' => $session->organizer_type ?: 'venue',
            'organizer_id' => (int) ($session->organizer_id ?? $session->tenant_id),
            ...$this->place($session, $courts),
            'title' => $session->title,
            'description' => $session->description,
            'rules' => $session->rules,
            'cancellation_policy' => $session->cancellation_policy,
            'session_type' => $session->session_type ?: 'open_play',
            'skill_level' => $session->skill_level ?: 'all',
            'starts_at' => $start->toIso8601String(),
            'ends_at' => $start->copy()->addSeconds($this->seconds($session))->toIso8601String(),
            'registration_deadline' => $start->copy()->subSeconds($lead)->toIso8601String(),
            'capacity' => (int) $session->max_participants,
            'min_participants' => $session->min_participants,
            'fee' => (string) $session->fee,
            'member_fee' => (string) $session->member_fee,
            'members_only' => (bool) $session->members_only,
            'visibility' => EventVisibility::access($session),
            'team_mode' => $session->team_mode ?: 'ad_hoc',
            'play_mode' => $session->play_mode ?: 'doubles',
            'is_ranked' => (bool) $session->is_ranked,
            'rounds_planned' => $session->rounds_planned,
            'automation_mode' => $session->automation_mode ?: 'full_auto',
            'match_format' => $session->match_format ?: 'fair_queue',
            'min_qualifying_games' => $session->min_qualifying_games,
            'max_qualifying_games' => $session->max_qualifying_games,
            'max_consecutive_games' => $session->max_consecutive_games,
            'min_rest_minutes' => (int) $session->min_rest_minutes,
            'playoff_config' => $session->playoff_config,
            'co_host_ids' => $session->cohosts()->where('users.account_status', 'active')->pluck('users.id')->all(),
            'join_rules' => JoinRules::of($session)->toArray(),
            'group_setup' => $this->groups($session, $courts),
            'status' => $status,
        ];
    }

    /** What the create form doesn't ask for, but a copy should keep. */
    public function finish(OpenPlaySession $copy, OpenPlaySession $source, ?string $seriesId): void
    {
        $copy->update([
            'cover_path' => $source->cover_path,
            'queue_config' => $source->queue_config,
            'require_score_verification' => $source->require_score_verification,
            'skill_level_min' => $source->skill_level_min,
            'skill_level_max' => $source->skill_level_max,
            'dupr_enabled' => $source->dupr_enabled,
            'series_id' => $seriesId,
        ]);
    }

    private function seconds(OpenPlaySession $session): int
    {
        return $session->ends_at->getTimestamp() - $session->starts_at->getTimestamp();
    }

    /** @return Collection<int, Court> */
    private function courts(OpenPlaySession $session): Collection
    {
        $courts = $session->courts()->orderBy('courts.id')->get();

        // Older sessions keep their only court on the session itself.
        return $courts->isEmpty() ? Court::query()->whereKey($session->court_id)->get() : $courts;
    }

    /**
     * @param  Collection<int, Court>  $courts
     * @return array<string, mixed>
     */
    private function place(OpenPlaySession $session, Collection $courts): array
    {
        if (! $session->isExternal()) {
            return [
                'venue_mode' => 'registered',
                'venue_id' => (int) $session->tenant_id,
                'court_ids' => $courts->modelKeys(),
            ];
        }

        return [
            'venue_mode' => 'external',
            'external_venue' => $session->externalVenue?->only([
                'name', 'address', 'barangay', 'city', 'province', 'country', 'latitude', 'longitude', 'map_url', 'instructions',
            ]) ?? [],
            // The copy gets courts of its own, with the same names.
            'external_courts' => $courts->map(fn (Court $court): array => ['name' => (string) $court->name])->values()->all(),
        ];
    }

    /**
     * @param  Collection<int, Court>  $courts
     * @return array<string, mixed>|null
     */
    private function groups(OpenPlaySession $session, Collection $courts): ?array
    {
        $groups = $session->groups()->orderBy('sort_order')->get();

        if ($groups->isEmpty()) {
            return null;
        }

        $positions = [];

        foreach ($courts->values() as $index => $court) {
            $positions[(int) $court->pivot?->open_play_group_id][] = $index;
        }

        return [
            'assignment' => SkillGroups::assignment($session),
            'allow_mixed' => SkillGroups::allowsMixing($session),
            'groups' => $groups->map(fn (OpenPlayGroup $group): array => [
                ...$group->only([
                    'name', 'min_rating', 'max_rating', 'max_players', 'match_format',
                    'games_per_player', 'target_score', 'win_by', 'score_cap', 'time_limit_minutes',
                    'playoff_config', 'auto_match', 'rules',
                ]),
                'levels' => $group->levels ?? [],
                'courts' => $positions[(int) $group->id] ?? [],
            ])->all(),
        ];
    }
}
