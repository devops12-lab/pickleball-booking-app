<?php

use App\Models\Court;
use App\Models\GameMatch;
use App\Models\MatchEvent;
use App\Models\OpenPlayMatch;
use App\Models\OpenPlayParticipant;
use App\Models\OpenPlaySchedule;
use App\Models\OpenPlaySession;
use App\Models\OpenPlayTeam;
use App\Models\PlayerProfile;
use App\Models\Tournament;
use App\Models\TournamentCategory;
use App\Models\TournamentMatch;
use App\Models\TournamentParticipant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;

uses(RefreshDatabase::class);

/** A running session with a private-profile player in every record that names people. */
function sweepSession(): array
{
    $session = OpenPlaySession::factory()->inProgress()->create(['organizer_type' => 'personal', 'slug' => 'sweep-'.uniqid(), 'published_at' => now(), 'play_mode' => 'doubles', 'access' => 'public', 'visibility' => 'public']);
    $court = Court::factory()->create(['tenant_id' => $session->tenant_id]);
    $session->update(['court_id' => $court->id]);
    $session->courts()->sync([$court->id]);
    $people = collect(range(1, 4))->map(function (int $n) use ($session): OpenPlayParticipant {
        $user = User::factory()->create(['name' => "Player{$n} Secretsurname"]);
        PlayerProfile::query()->updateOrCreate(['user_id' => $user->id], ['display_name' => $user->name, 'visibility' => 'private']);

        return OpenPlayParticipant::factory()->waiting()->create(['open_play_session_id' => $session->id, 'user_id' => $user->id]);
    });
    $ids = $people->pluck('id')->all();
    $match = OpenPlayMatch::query()->create([
        'open_play_session_id' => $session->id, 'court_id' => $court->id, 'round_number' => 1, 'match_number' => 1,
        'team_a' => [$ids[0], $ids[1]], 'team_b' => [$ids[2], $ids[3]], 'status' => 'completed', 'winner_side' => 0,
        'score' => '11-4', 'version' => 1, 'ended_at' => now(),
    ]);
    $schedule = OpenPlaySchedule::query()->create(['open_play_session_id' => $session->id, 'format' => 'rotating', 'seed' => 1, 'created_by' => $session->host_id, 'settings' => ['target' => 'rounds', 'amount' => 1, 'minutes' => 15, 'break' => 3, 'synchronized' => false]]);
    $slot = $schedule->slots()->create(['round_number' => 1, 'position' => 1, 'team_a' => [$ids[0], $ids[1]], 'team_b' => [$ids[2], $ids[3]]]);

    return [
        'session' => $session, 'event' => $session, 'court' => $court, 'match' => $match, 'participant' => $people[0], 'slot' => $slot,
        'user' => $people[0]->user, 'team' => OpenPlayTeam::factory()->create(['open_play_session_id' => $session->id]),
        'host' => sweepOrganizer(User::query()->findOrFail($session->host_id)),
    ];
}

/** Someone who runs events, only not this one. */
function sweepOrganizer(?User $user = null): User
{
    $user ??= User::factory()->create();
    $user->forceFill(['organizer_status' => 'approved'])->save();

    return $user->fresh();
}

/** A running tournament with private-profile players, a draw and a finished match. */
function sweepTournament(): array
{
    $tournament = Tournament::factory()->create([
        'host_type' => 'personal', 'entry_fee' => 0,
        'status' => 'in_progress', 'match_type' => 'singles', 'format' => 'single_elimination', 'visibility' => 'public',
        'published_at' => now(), 'starts_at' => now()->subHour(), 'ends_at' => now()->addHours(5), 'registration_deadline' => now()->subDay(),
    ]);
    $court = Court::factory()->create(['tenant_id' => $tournament->tenant_id]);
    $division = TournamentCategory::query()->create(['tournament_id' => $tournament->id, 'name' => 'Open']);
    $people = collect(range(1, 2))->map(function (int $n) use ($tournament, $division): TournamentParticipant {
        $user = User::factory()->create(['name' => "Entrant{$n} Secretsurname"]);
        PlayerProfile::query()->updateOrCreate(['user_id' => $user->id], ['display_name' => $user->name, 'visibility' => 'private']);

        return TournamentParticipant::query()->create(['tournament_id' => $tournament->id, 'tournament_category_id' => $division->id, 'user_id' => $user->id, 'status' => 'registered', 'seed' => $n]);
    });
    $match = TournamentMatch::query()->create([
        'tournament_id' => $tournament->id, 'tournament_category_id' => $division->id, 'court_id' => $court->id, 'round_number' => 1, 'match_number' => 1,
        'participant1_id' => $people[0]->id, 'participant2_id' => $people[1]->id, 'status' => 'scheduled', 'version' => 1,
    ]);

    return [
        'tournament' => $tournament, 'event' => $tournament, 'court' => $court, 'match' => $match, 'participant' => $people[0],
        'division' => $division, 'user' => $people[0]->user, 'host' => sweepOrganizer(User::query()->findOrFail($tournament->organizer_id)),
    ];
}

/**
 * Every address under an event, called with the given records. Nothing it does is kept.
 *
 * @param  array<string, mixed>  $records
 * @return list<array{status: int, call: string, leaks: bool, message: string}>
 */
function sweepRoutes(string $parameter, array $records, ?User $as): array
{
    $answers = [];

    foreach (Route::getRoutes() as $route) {
        $isEvent = str_contains($route->uri(), '{'.$parameter.'}')
            || str_contains($route->uri(), "public/{$parameter}s/{slug}") || ($parameter === 'session' && str_contains($route->uri(), 'public/open-play/{slug}'))
            || str_contains($route->uri(), 'events/{type}/{event}');

        if (! $isEvent || ! str_starts_with($route->uri(), 'api/v1/') || str_starts_with($route->uri(), 'api/v1/admin')
            // A download, covered by the payment tests.
            || str_ends_with($route->uri(), '/export')) {
            continue;
        }

        $uri = preg_replace_callback('/\{(\w+)\}/', function (array $m) use ($records, $route, $parameter): string {
            $allowed = $route->wheres[$m[1]] ?? '';

            return match (true) {
                $m[1] === 'type' => $parameter === 'session' ? 'open_play' : 'tournament',
                $m[1] === 'slug' => (string) $records['event']->slug,
                isset($records[$m[1]]) => (string) $records[$m[1]]->id,
                $allowed !== '' && ! str_contains($allowed, '[') => explode('|', trim($allowed, '()'))[0],
                default => '1',
            };
        }, $route->uri());

        foreach (array_diff($route->methods(), ['HEAD']) as $method) {
            DB::beginTransaction();
            app('auth')->forgetGuards();
            $test = $as === null ? test() : test()->actingAs($as, 'sanctum');
            $response = $test->json($method, "/{$uri}", ['court_id' => 1, 'winner_side' => 0, 'winner_id' => 1, 'score' => '11-3', 'user_id' => 1, 'visibility' => 'public', 'reason' => 'Checking', 'body' => 'Hello']);
            $answers[] = [
                'status' => $response->getStatusCode(),
                'call' => "{$method} {$route->uri()}",
                'leaks' => str_contains((string) $response->getContent(), 'Secretsurname'),
                'message' => (string) $response->json('message'),
            ];
            DB::rollBack();
        }
    }

    return $answers;
}

/** @param  list<array{status: int, call: string, leaks: bool, message: string}>  $answers */
function sweepCalls(array $answers, Closure $filter): array
{
    return array_values(array_map(fn (array $answer): string => "{$answer['status']} {$answer['call']}", array_filter($answers, $filter)));
}

/** Answers that change something, apart from the ones anyone may make about themselves. */
function sweepWrites(array $answers): array
{
    return sweepCalls($answers, fn (array $answer): bool => $answer['status'] < 400 && ! str_starts_with($answer['call'], 'GET '));
}

dataset('events', ['session' => ['session', fn (): array => sweepSession()], 'tournament' => ['tournament', fn (): array => sweepTournament()]]);

test('people outside an event change nothing in it and never see a private player in full', function (string $kind, array $records): void {
    foreach ([null, User::factory()->create(), sweepOrganizer()] as $viewer) {
        $answers = sweepRoutes($kind, $records, $viewer);

        expect(count($answers))->toBeGreaterThan(40)
            ->and(sweepWrites($answers))->toBe([])
            ->and(sweepCalls($answers, fn (array $answer): bool => $answer['leaks']))->toBe([])
            ->and(sweepCalls($answers, fn (array $answer): bool => $answer['status'] >= 500))->toBe([]);
    }
})->with('events');

test('a player in an event cannot run it', function (string $kind, array $records): void {
    $allowed = [
        // Leaving as co-host, talking, and saying a result of their own match is wrong.
        'DELETE api/v1/open-play/{session}/co-hosts/{user}', 'POST api/v1/events/{type}/{event}/messages',
        'POST api/v1/open-play/{session}/matches/{match}/correction-requests', 'POST api/v1/tournaments/{tournament}/matches/{match}/dispute',
    ];
    $writes = sweepWrites(sweepRoutes($kind, $records, $records['user']));

    expect(array_values(array_filter($writes, fn (string $call): bool => ! in_array(substr($call, 4), $allowed, true))))->toBe([]);
})->with('events');

test("a host cannot reach another event's matches, players, teams or schedule through their own", function (string $kind, array $records): void {
    $theirs = $kind === 'session' ? sweepSession() : sweepTournament();
    $answers = sweepRoutes($kind, [...$theirs, $kind => $records['event'], 'event' => $records['event']], $records['host']);
    $isBorrowed = fn (array $answer): bool => preg_match('/\{(match|participant|slot|team|division|payment)\}/', $answer['call']) === 1;

    expect(count(array_filter($answers, $isBorrowed)))->toBeGreaterThan(6)
        ->and(sweepCalls($answers, fn (array $answer): bool => $isBorrowed($answer) && $answer['status'] < 400))->toBe([])
        // Refused for being someone else's record, not because this host may do nothing.
        ->and(sweepWrites($answers))->not->toBe([])
        ->and(sweepCalls($answers, fn (array $answer): bool => $isBorrowed($answer) && $answer['status'] === 403))->toBe([]);
})->with('events');

test('the player search never confirms part of an email address', function (): void {
    $found = User::factory()->create(['name' => 'Rosa Reyes', 'email' => 'hidden.address@example.test']);
    PlayerProfile::query()->updateOrCreate(['user_id' => $found->id], ['display_name' => $found->name]);
    $this->actingAs(User::factory()->create(), 'sanctum');
    $search = fn (string $text): array => $this->getJson('/api/v1/players?search='.urlencode($text))->assertOk()->json('data.*.name');

    expect($search('rosa'))->toBe(['Rosa Reyes'])
        ->and($search('Hidden.Address@example.test'))->toBe(['Rosa Reyes'])
        ->and($search('hidden.add'))->toBe([])
        ->and($search('%%'))->toBe([]);
});

test('the older join addresses follow the same rules as the event pages', function (): void {
    $player = User::factory()->create();
    PlayerProfile::query()->updateOrCreate(['user_id' => $player->id], ['display_name' => $player->name]);
    $this->actingAs($player, 'sanctum');
    $running = sweepSession()['session'];
    $running->update(['fee' => 0, 'members_only' => false, 'status' => 'completed']);

    $this->postJson("/api/v1/players/open-play/{$running->id}/join")->assertConflict();
    $this->postJson('/api/v1/players/tournaments/'.sweepTournament()['tournament']->id.'/register')->assertConflict()->assertJsonPath('message', 'Registration is closed.');
});

test('someone outside a live match cannot start, score, correct or confirm it', function (): void {
    $records = sweepSession();
    $match = GameMatch::query()->create([
        'match_type' => 'doubles', 'category' => 'casual', 'format' => ['target' => 11, 'win_by' => 2, 'best_of' => 1, 'scoring' => 'rally'], 'status' => 'in_progress', 'first_serving' => 0, 'scorer_id' => $records['host']->id, 'created_by' => $records['host']->id,
        'session_id' => $records['session']->id, 'court_id' => $records['court']->id,
    ]);

    $answers = [];
    foreach ([null, User::factory()->create(), sweepOrganizer()] as $viewer) {
        foreach (Route::getRoutes() as $route) {
            if (! preg_match('#^api/v1/matches/\{match\}/#', $route->uri()) || ! in_array('POST', $route->methods(), true)) {
                continue;
            }
            app('auth')->forgetGuards();
            $test = $viewer === null ? $this : $this->actingAs($viewer, 'sanctum');
            $uri = str_replace('{match}', (string) $match->id, $route->uri());
            $body = ['type' => 'point', 'side' => 'a', 'winner_side' => 0, 'reason' => 'Checking this', 'scorer_id' => $viewer?->id, 'event_uuid' => 'outsider-tap', 'winner' => 0];
            $status = $test->postJson("/{$uri}", $body)->getStatusCode();
            // No result waits for confirmation yet, so that address may answer 409 instead.
            $answers["{$route->uri()} ".($viewer?->id ?? 'guest')] = $status === 409 && str_ends_with($uri, 'confirm-result') ? 403 : $status;
        }
    }

    expect(count($answers))->toBeGreaterThan(20)
        ->and(array_filter($answers, fn (int $status): bool => ! in_array($status, [401, 403, 404], true)))->toBe([])
        ->and($match->fresh()->status)->toBe('in_progress')
        ->and(MatchEvent::query()->where('match_id', $match->id)->exists())->toBeFalse();
});
