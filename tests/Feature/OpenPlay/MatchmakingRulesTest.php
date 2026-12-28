<?php

use App\Enums\ParticipantState;
use App\Models\AppNotification;
use App\Models\OpenPlayMatch;
use App\Models\OpenPlayParticipant;
use App\Models\OpenPlayRotationHistory;
use App\Models\OpenPlaySession;
use App\Models\OpenPlayTeam;
use App\Models\PlayerProfile;
use App\Models\User;
use App\Services\OpenPlay\MatchmakingEngine;
use App\Services\OpenPlay\ParticipantManager;
use App\Services\OpenPlay\QualificationService;
use App\Support\OpenPlay\Matchup;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;

uses(RefreshDatabase::class);

function rulesSession(string $format, array $attributes = []): OpenPlaySession
{
    return OpenPlaySession::factory()->inProgress()->create(['match_format' => $format, 'play_mode' => 'doubles', 'max_participants' => 40, ...$attributes]);
}

/** @return Collection<int, OpenPlayParticipant> */
function playersWaiting(OpenPlaySession $session, int $count, string $level = 'intermediate'): Collection
{
    return collect(range(1, $count))->map(function () use ($session, $level): OpenPlayParticipant {
        $user = User::factory()->create();
        PlayerProfile::query()->updateOrCreate(['user_id' => $user->id], ['display_name' => $user->name, 'skill_level' => $level]);

        return OpenPlayParticipant::factory()->waiting()->create(['open_play_session_id' => $session->id, 'user_id' => $user->id]);
    });
}

/**
 * Plays rounds until a round makes no match. Players go to the back of the line.
 *
 * @return list<list<Matchup>>
 */
function playRounds(OpenPlaySession $session, int $courts, int $limit): array
{
    $line = $session->participants()->orderBy('id')->get();
    $strategy = app(MatchmakingEngine::class)->resolveStrategy($session);
    $history = [];
    $rounds = [];

    while (count($rounds) < $limit) {
        $matchups = $strategy->generateMatchups($session, $line, $courts);

        if ($matchups->isEmpty()) {
            break;
        }

        $rounds[] = $matchups->all();

        foreach ($matchups as $matchup) {
            OpenPlayMatch::query()->create(['open_play_session_id' => $session->id, 'team_a' => $matchup->teamA, 'team_b' => $matchup->teamB, 'status' => 'completed']);

            foreach ([$matchup->teamA, $matchup->teamB] as $team) {
                if (count($team) === 2) {
                    $history[min($team).'-'.max($team).'-partner'] = ($history[min($team).'-'.max($team).'-partner'] ?? 0) + 1;
                }
            }

            foreach ($matchup->teamA as $a) {
                foreach ($matchup->teamB as $b) {
                    $history[min($a, $b).'-'.max($a, $b).'-opponent'] = ($history[min($a, $b).'-'.max($a, $b).'-opponent'] ?? 0) + 1;
                }
            }
        }

        OpenPlayRotationHistory::query()->where('open_play_session_id', $session->id)->delete();
        OpenPlayRotationHistory::query()->insert(collect($history)->map(function (int $times, string $key) use ($session): array {
            [$a, $b, $type] = explode('-', $key);

            return ['open_play_session_id' => $session->id, 'participant_a_id' => $a, 'participant_b_id' => $b, 'relation_type' => $type, 'times_played' => $times];
        })->values()->all());

        $played = $matchups->flatMap(fn ($m): array => $m->allPlayerIds())->all();
        [$back, $front] = $line->partition(fn (OpenPlayParticipant $p): bool => in_array((int) $p->id, $played, true));
        $back->each(fn (OpenPlayParticipant $p) => $p->games_played++);
        $line = $front->concat($back)->values();
    }

    return $rounds;
}

/** @param  list<list<Matchup>>  $rounds */
function gamesEach(array $rounds): Collection
{
    return collect($rounds)->flatten(1)->flatMap(fn ($m): array => $m->allPlayerIds())->countBy();
}

test('a long fair queue session never leaves a court empty and shares the games', function (int $players, int $courts): void {
    $session = rulesSession('fair_queue');
    playersWaiting($session, $players);

    $rounds = playRounds($session, $courts, 30);
    $games = gamesEach($rounds);

    expect($rounds)->toHaveCount(30)
        ->and(collect($rounds)->map(fn (array $round): int => count($round))->unique()->all())->toBe([$courts])
        ->and($games)->toHaveCount($players)
        ->and($games->max() - $games->min())->toBeLessThanOrEqual(2);
})->with([[4, 1], [6, 1], [8, 1], [8, 2], [16, 4]]);

test('skill based matches keep levels apart unless the host allows mixing', function (): void {
    $session = rulesSession('skill_based');
    $level = [];

    foreach (['beginner', 'advanced', 'beginner', 'advanced', 'beginner', 'advanced', 'beginner', 'advanced', 'beginner', 'beginner', 'advanced', 'advanced'] as $skill) {
        $level[(int) playersWaiting($session, 1, $skill)->first()->id] = $skill;
    }

    $levels = fn (OpenPlaySession $s, int $courts): array => app(MatchmakingEngine::class)->generateMatchups($s, $courts)
        ->map(fn ($m): array => collect($m->allPlayerIds())->map(fn (int $id): string => $level[$id])->unique()->sort()->values()->all())
        ->all();

    // Two of each level are left over: not enough of either for the third court.
    expect($levels($session, 3))->toHaveCount(2)->each->toHaveCount(1);

    $session->update(['settings' => ['allow_mixed_skill' => true]]);
    expect($levels($session->fresh(), 3))->toHaveCount(3)->and($levels($session->fresh(), 3)[2])->toBe(['advanced', 'beginner']);
});

test('round robin gives every player every partner', function (int $players, int $courts): void {
    $session = rulesSession('round_robin', ['team_mode' => 'ad_hoc']);
    playersWaiting($session, $players);

    $rounds = playRounds($session, $courts, 200);
    $partners = [];

    foreach (collect($rounds)->flatten(1) as $match) {
        expect(array_unique($match->allPlayerIds()))->toHaveCount(4);

        foreach ([$match->teamA, $match->teamB] as [$a, $b]) {
            $partners[$a][$b] = $partners[$b][$a] = true;
        }
    }

    $games = gamesEach($rounds);
    expect(array_map('count', array_values($partners)))->toBe(array_fill(0, $players, $players - 1))
        ->and($games->max() - $games->min())->toBeLessThanOrEqual(3);
})->with([[4, 1], [5, 1], [8, 2], [12, 3]]);

test('round robin with fixed partners plays registered teams once each and never splits them', function (): void {
    $session = rulesSession('round_robin', ['team_mode' => 'fixed_partners']);
    $players = playersWaiting($session, 8);
    // Paired out of order on purpose: first with last.
    $teams = collect(range(0, 3))->map(function (int $i) use ($session, $players): string {
        $team = OpenPlayTeam::query()->create(['open_play_session_id' => $session->id, 'name' => "Team {$i}"]);
        $ids = [(int) $players[$i]->id, (int) $players[7 - $i]->id];
        collect($ids)->each(fn (int $id) => $team->members()->create(['open_play_participant_id' => $id]));

        return implode('-', $ids);
    });

    $matches = collect(playRounds($session, 2, 50))->flatten(1);

    expect($matches)->toHaveCount(6)
        ->and($matches->flatMap(fn ($m): array => [implode('-', $m->teamA), implode('-', $m->teamB)])->unique()->sort()->values()->all())
        ->toBe($teams->sort()->values()->all());
});

test('a player promoted from the waitlist is told', function (): void {
    $session = OpenPlaySession::factory()->create(['status' => 'published', 'max_participants' => 4]);
    $leaving = OpenPlayParticipant::factory()->create(['open_play_session_id' => $session->id, 'status' => 'registered', 'participant_state' => ParticipantState::Registered->value]);
    OpenPlayParticipant::factory()->count(3)->create(['open_play_session_id' => $session->id, 'status' => 'registered', 'participant_state' => ParticipantState::Registered->value]);
    $next = User::factory()->create();
    PlayerProfile::query()->updateOrCreate(['user_id' => $next->id], ['display_name' => 'Next']);
    $waiting = OpenPlayParticipant::factory()->create(['open_play_session_id' => $session->id, 'user_id' => $next->id, 'status' => 'waitlisted', 'participant_state' => ParticipantState::Waitlisted->value, 'waitlist_position' => 1]);

    app(ParticipantManager::class)->markNoShow($leaving, (int) $session->host_id);

    expect($waiting->fresh()->status)->toBe('registered')
        ->and(AppNotification::query()->where('user_id', $next->id)->where('type', 'waitlist_promoted')->count())->toBe(1);
});

test('players who have not arrived stay out of the playoffs', function (): void {
    $session = rulesSession('fair_queue', ['playoff_config' => ['enabled' => true, 'qualify_mode' => 'all_checked_in']]);
    $here = playersWaiting($session, 4);
    OpenPlayParticipant::factory()->count(2)->create(['open_play_session_id' => $session->id, 'status' => 'registered', 'participant_state' => ParticipantState::Registered->value]);
    OpenPlayParticipant::factory()->create(['open_play_session_id' => $session->id, 'status' => 'waitlisted', 'participant_state' => ParticipantState::Waitlisted->value]);

    expect(app(QualificationService::class)->standings($session->fresh())->pluck('participant_id')->sort()->values()->all())
        ->toBe($here->pluck('id')->map(fn ($id): int => (int) $id)->sort()->values()->all());
});
