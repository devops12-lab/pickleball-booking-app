<?php

use App\Models\Court;
use App\Models\GameMatch;
use App\Models\MatchPlayer;
use App\Models\OpenPlayCourtAllocation;
use App\Models\OpenPlayParticipant;
use App\Models\OpenPlaySession;
use App\Models\PlayerProfile;
use App\Models\Tournament;
use App\Models\TournamentMatch;
use App\Models\TournamentParticipant;
use App\Models\User;
use App\Services\OpenPlay\LeaderboardService;
use App\Services\OpenPlay\PlayoffBracketEngine;
use App\Services\OpenPlay\PlayoffTeamGenerator;
use App\Services\OpenPlay\QualificationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

function livePlayer(string $name, string $visibility = 'public'): User
{
    $user = User::factory()->create(['name' => $name, 'account_status' => 'active', 'avatar' => 'https://cdn.test/'.md5($name).'.jpg']);
    PlayerProfile::query()->create([
        'user_id' => $user->id,
        'display_name' => $name,
        'skill_level' => 'intermediate',
        'visibility' => $visibility,
    ]);

    return $user;
}

function liveSession(array $attributes = []): OpenPlaySession
{
    return OpenPlaySession::factory()->inProgress()->create([
        'host_id' => livePlayer('Hana Host')->id,
        'slug' => 'live-night',
        'visibility' => 'public',
        ...$attributes,
    ]);
}

function liveEntrant(OpenPlaySession $session, string $name, string $visibility = 'public'): OpenPlayParticipant
{
    return OpenPlayParticipant::factory()->waiting()->create([
        'open_play_session_id' => $session->id,
        'user_id' => livePlayer($name, $visibility)->id,
    ]);
}

function liveResult(OpenPlaySession $session, OpenPlayParticipant $winner, OpenPlayParticipant $loser, string $score, string $stage = 'qualifying'): void
{
    $session->matches()->create([
        'team_a' => [$winner->id],
        'team_b' => [$loser->id],
        'status' => 'completed',
        'stage' => $stage,
        'winner_side' => 0,
        'score' => $score,
        'ended_at' => now(),
    ]);
}

function liveGame(int $scorerId, array $attributes = []): GameMatch
{
    return GameMatch::query()->create([
        'match_type' => 'singles',
        'category' => 'casual',
        'format' => ['target' => 11, 'win_by' => 2, 'best_of' => 1, 'scoring' => 'rally'],
        'status' => 'in_progress',
        'first_serving' => 0,
        'scorer_id' => $scorerId,
        'created_by' => $scorerId,
        ...$attributes,
    ]);
}

function liveTournament(array $attributes = []): Tournament
{
    $court = Court::factory()->create();

    return Tournament::factory()->create([
        'tenant_id' => $court->tenant_id,
        'organizer_id' => livePlayer('Ona Organizer')->id,
        'host_type' => 'personal',
        'name' => 'Dink Cup',
        'slug' => 'dink-cup',
        'format' => 'single_elimination',
        'match_type' => 'singles',
        'court_ids' => [$court->id],
        'entry_fee' => 100,
        'max_teams' => 8,
        'status' => 'registration',
        'visibility' => 'public',
        ...$attributes,
    ]);
}

function liveEntry(Tournament $tournament, string $name, array $attributes = [], string $visibility = 'public'): TournamentParticipant
{
    return TournamentParticipant::query()->create([
        'tournament_id' => $tournament->id,
        'user_id' => livePlayer($name, $visibility)->id,
        'status' => 'registered',
        ...$attributes,
    ]);
}

// ─── Who can watch ───────────────────────────────────────────────────────────

test('an unlisted session opens only with its link', function (): void {
    liveSession(['visibility' => 'unlisted', 'share_token' => 'the-link']);

    $this->getJson('/api/v1/public/open-play/live-night/live')->assertNotFound();
    $this->getJson('/api/v1/public/open-play/live-night/live?token=wrong')->assertNotFound();
    $this->getJson('/api/v1/public/open-play/live-night/live?token=the-link')->assertOk();
});

test('a private session is open to its host and players, and hidden from everyone else', function (): void {
    $session = liveSession(['visibility' => 'private']);
    $player = liveEntrant($session, 'Pia Player');

    $this->actingAs(livePlayer('Sam Stranger'), 'sanctum')->getJson('/api/v1/public/open-play/live-night/live')->assertNotFound();
    $this->actingAs($player->user, 'sanctum')->getJson('/api/v1/public/open-play/live-night/live')->assertOk();
    $this->actingAs($session->host, 'sanctum')->getJson('/api/v1/public/open-play/live-night/live')->assertOk();
});

test('a draft session is never shown to the public', function (): void {
    liveSession(['status' => 'draft']);

    $this->getJson('/api/v1/public/open-play/live-night/live')->assertNotFound();
});

test('the host chooses who watches, and going private stops the old link', function (): void {
    $session = liveSession();
    $url = "/api/v1/open-play/{$session->id}/share";

    $this->actingAs(livePlayer('Sam Stranger'), 'sanctum')->patchJson($url, ['visibility' => 'private'])->assertForbidden();

    $this->actingAs($session->host, 'sanctum');
    $this->patchJson($url, ['visibility' => 'everybody'])->assertUnprocessable()->assertJsonValidationErrors('visibility');
    $link = $this->patchJson($url, ['visibility' => 'unlisted'])->assertOk()->json('data.url');
    $token = str($link)->after('token=')->toString();

    expect($token)->toBe($session->fresh()->share_token);

    $this->patchJson($url, ['visibility' => 'private'])->assertOk()->assertJsonPath('data.url', null);
    $this->app['auth']->forgetGuards();
    $this->getJson("/api/v1/public/open-play/live-night/live?token={$token}")->assertNotFound();
});

test('a private tournament is hidden from the list, its page, its matches and the older public pages', function (): void {
    $tournament = liveTournament(['visibility' => 'private', 'status' => 'in_progress']);
    $entry = liveEntry($tournament, 'Pia Player');
    $match = liveGame($tournament->organizer_id, ['tournament_id' => $tournament->id, 'status' => 'scheduled']);

    $this->getJson('/api/v1/tournaments')->assertOk()->assertJsonCount(0, 'data');
    $this->getJson('/api/v1/tournaments/dink-cup')->assertNotFound();
    $this->getJson("/api/v1/public/tournaments/{$tournament->id}")->assertNotFound();
    $this->getJson("/api/v1/matches/{$match->id}")->assertNotFound();
    $this->getJson("/api/v1/matches/{$match->id}/events")->assertNotFound();

    $this->actingAs($entry->user, 'sanctum')->getJson('/api/v1/tournaments/dink-cup')->assertOk();
    $this->getJson("/api/v1/matches/{$match->id}")->assertOk();
});

test('an unlisted tournament opens with its link but is not listed', function (): void {
    liveTournament(['visibility' => 'unlisted', 'share_token' => 'the-link']);

    $this->getJson('/api/v1/tournaments')->assertOk()->assertJsonCount(0, 'data');
    $this->getJson('/api/v1/tournaments/dink-cup')->assertNotFound();
    $this->getJson('/api/v1/tournaments/dink-cup?token=the-link')->assertOk()->assertJsonPath('data.visibility', 'unlisted');
});

test('only the organizer changes who can watch a tournament', function (): void {
    $tournament = liveTournament();
    $url = "/api/v1/tournaments/{$tournament->id}/share";

    $this->patchJson($url, ['visibility' => 'private'])->assertUnauthorized();
    $this->actingAs(livePlayer('Sam Stranger'), 'sanctum');
    $this->getJson($url)->assertForbidden();
    $this->patchJson($url, ['visibility' => 'private'])->assertForbidden();

    $this->actingAs(User::query()->findOrFail($tournament->organizer_id), 'sanctum')
        ->patchJson($url, ['visibility' => 'private'])
        ->assertOk()
        ->assertJsonPath('data.visibility', 'private');

    expect($tournament->fresh()->visibility)->toBe('private');
});

// ─── What the public sees ────────────────────────────────────────────────────

test('the live board carries the host, the venue, the live score and every player\'s photo', function (): void {
    $session = liveSession();
    $ana = liveEntrant($session, 'Ana Reyes');
    $ben = liveEntrant($session, 'Ben Cruz');
    $game = liveGame($session->host_id, ['score' => '7-4']);
    $match = $session->matches()->create(['team_a' => [$ana->id], 'team_b' => [$ben->id], 'status' => 'in_progress', 'match_id' => $game->id]);
    OpenPlayCourtAllocation::factory()->inPlay()->create(['open_play_session_id' => $session->id, 'current_match_id' => $match->id]);

    $board = $this->getJson('/api/v1/public/open-play/live-night/live')
        ->assertOk()
        ->assertJsonPath('data.session.venue.name', $session->tenant->name)
        ->assertJsonPath('data.courts.0.current_match.score', '7-4')
        ->assertJsonPath('data.courts.0.current_match.players_a.0.name', 'Ana Reyes')
        ->json('data');

    expect($board['updated_at'])->not->toBeEmpty()
        ->and($board['session']['host']['name'])->not->toBeEmpty()
        ->and($board['courts'][0]['current_match']['players_a'][0]['avatar_url'])->toContain(md5('Ana Reyes'));
});

test('a limited profile shows a first name and no photo to the public', function (string $visibility): void {
    $session = liveSession();
    $winner = liveEntrant($session, 'Lia Santos', $visibility);
    liveResult($session, $winner, liveEntrant($session, 'Ben Cruz'), '11-5');
    $tournament = liveTournament();
    liveEntry($tournament, 'Mia Lopez', visibility: $visibility);

    $board = $this->getJson('/api/v1/public/open-play/live-night/live')
        ->assertOk()
        ->assertJsonPath('data.standings.0.player.name', 'Lia')
        ->assertJsonPath('data.standings.0.player.avatar_url', null);
    $page = $this->getJson('/api/v1/tournaments/dink-cup')
        ->assertOk()
        ->assertJsonPath('data.entries.0.players.0.name', 'Mia')
        ->assertJsonPath('data.entries.0.players.0.avatar_url', null);

    expect($board->getContent())->not->toContain('Santos')
        ->and($page->getContent())->not->toContain('Lopez');
})->with(['members', 'private']);

test('a match page hides limited profiles from outsiders but not from the players', function (): void {
    $lia = livePlayer('Lia Santos', 'private');
    $ben = livePlayer('Ben Cruz');
    $match = liveGame(livePlayer('Uma Umpire')->id);
    MatchPlayer::query()->create(['match_id' => $match->id, 'user_id' => $lia->id, 'side' => 0, 'position' => 0]);
    MatchPlayer::query()->create(['match_id' => $match->id, 'user_id' => $ben->id, 'side' => 1, 'position' => 0]);

    $this->getJson("/api/v1/matches/{$match->id}")
        ->assertOk()
        ->assertJsonPath('data.teams.0.0.name', 'Lia')
        ->assertJsonPath('data.teams.0.0.avatar_url', null)
        ->assertJsonPath('data.teams.1.0.name', 'Ben Cruz')
        ->assertJsonPath('data.teams.1.0.avatar_url', $ben->avatar);
    $this->actingAs($ben, 'sanctum')
        ->getJson("/api/v1/matches/{$match->id}")
        ->assertJsonPath('data.teams.0.0.name', 'Lia Santos');
});

test('entry payments stay between the player and the organizers', function (): void {
    $tournament = liveTournament();
    $entry = liveEntry($tournament, 'Pia Player', ['status' => 'pending_payment', 'payment_method' => 'gcash', 'payment_status' => 'pending']);

    $this->getJson('/api/v1/tournaments/dink-cup')
        ->assertOk()
        ->assertJsonPath('data.entries.0.payment_method', null)
        ->assertJsonPath('data.entries.0.payment_status', 'none');
    $this->actingAs($entry->user, 'sanctum')
        ->getJson('/api/v1/tournaments/dink-cup')
        ->assertJsonPath('data.entries.0.payment_status', 'pending');
});

test('the board costs the same number of queries however many matches it shows', function (): void {
    $session = liveSession();
    $players = collect(range(1, 6))->map(fn (int $n): OpenPlayParticipant => liveEntrant($session, "Player {$n}"));
    $count = function (): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->getJson('/api/v1/public/open-play/live-night/live')->assertOk();

        return count(DB::getQueryLog());
    };

    liveResult($session, $players[0], $players[1], '11-5');
    $one = $count();
    foreach (range(1, 8) as $round) {
        liveResult($session, $players[$round % 6], $players[($round + 1) % 6], '11-7');
    }

    expect($count())->toBe($one);
});

// ─── Standings ───────────────────────────────────────────────────────────────

test('the public board, the host board and playoff qualification rank players the same way', function (): void {
    $session = liveSession(['match_format' => 'round_robin', 'playoff_config' => ['enabled' => true, 'qualify_count' => 2, 'tiebreakers' => ['point_diff', 'wins']]]);
    $steady = liveEntrant($session, 'Steady Two');
    $big = liveEntrant($session, 'Big Margin');
    $other = liveEntrant($session, 'Other One');
    liveResult($session, $steady, $other, '11-10');
    liveResult($session, $steady, $other, '11-10');
    liveResult($session, $big, $other, '11-0');

    $public = collect($this->getJson('/api/v1/public/open-play/live-night/live')->assertOk()->json('data.standings'));
    $host = app(LeaderboardService::class)->entries($session->fresh());
    $qualifying = collect(app(QualificationService::class)->standings($session->fresh()))->pluck('participant_id')->map(fn ($id): string => (string) $id);

    expect($public->pluck('name')->all())->toBe(['Big Margin', 'Steady Two', 'Other One'])
        ->and($host->pluck('participant_id')->all())->toBe($qualifying->all())
        ->and($public[0])->toMatchArray(['wins' => 1, 'losses' => 0, 'points_for' => 11, 'points_against' => 0, 'point_diff' => 11]);
});

test('playoff matches do not change the qualifying standings', function (): void {
    $session = liveSession();
    $first = liveEntrant($session, 'First Seed');
    $second = liveEntrant($session, 'Second Seed');
    liveResult($session, $first, $second, '11-5');
    liveResult($session, $second, $first, '11-0', 'playoff');

    $this->getJson('/api/v1/public/open-play/live-night/live')
        ->assertOk()
        ->assertJsonPath('data.standings.0.name', 'First Seed')
        ->assertJsonPath('data.standings.0.wins', 1)
        ->assertJsonPath('data.standings.0.losses', 0);
});

test('the public playoff bracket shows teams and photos without account ids or limited names', function (): void {
    $session = liveSession([
        'play_mode' => 'doubles',
        'playoff_config' => ['enabled' => true, 'format' => 'single_elimination', 'pairing_strategy' => 'ranked', 'qualify_count' => 8],
    ]);
    liveEntrant($session, 'Lia Santos', 'private');
    foreach (range(1, 7) as $number) {
        liveEntrant($session, "Open Player{$number}");
    }
    app(PlayoffTeamGenerator::class)->generateTeams($session->fresh(), 'ranked', $session->host_id);
    app(PlayoffBracketEngine::class)->generateBracket($session->fresh(), $session->host_id);

    $response = $this->getJson('/api/v1/public/open-play/live-night/live')->assertOk();
    $playoffs = $response->json('data.playoffs');
    // Three pairs share the names "Open / Open".
    expect(collect($playoffs['teams'])->pluck('name')->unique())->toHaveCount(4);
    $members = collect($playoffs['teams'])->flatMap(fn (array $team): array => $team['members']);

    expect($members)->toHaveCount(8)
        ->and($members->firstWhere('name', 'Lia')['avatar_url'])->toBeNull()
        ->and($members->firstWhere('name', 'Open Player1')['avatar_url'])->not->toBeNull()
        ->and($playoffs['winners_rounds'][0]['matches'][0]['team_a_info']['members'])->toHaveCount(2)
        ->and(json_encode($playoffs))->not->toContain('user_id')
        ->and($response->getContent())->not->toContain('Santos');
});

test('the tournament leaderboard follows the knockout and says who is still in', function (): void {
    $tournament = liveTournament(['status' => 'in_progress']);
    [$a, $b, $c, $d] = collect(['Al One', 'Bo Two', 'Cy Three', 'Di Four'])->map(fn (string $name): TournamentParticipant => liveEntry($tournament, $name))->all();
    $slot = fn (int $round, int $number, TournamentParticipant $one, TournamentParticipant $two, ?TournamentParticipant $winner, ?string $score) => TournamentMatch::query()->forceCreate([
        'tournament_id' => $tournament->id, 'stage' => 'knockout', 'round_number' => $round, 'match_number' => $number,
        'participant1_id' => $one->id, 'participant2_id' => $two->id, 'winner_id' => $winner?->id, 'score' => $score,
        'status' => $winner === null ? 'scheduled' : 'completed',
    ]);
    $slot(1, 1, $a, $b, $a, '11-9');
    $slot(1, 2, $c, $d, $c, '11-0');
    $slot(2, 1, $a, $c, null, null);

    $rows = collect($this->getJson('/api/v1/tournaments/dink-cup')->assertOk()->json('data.leaderboard'));

    expect($rows->pluck('name')->all())->toBe(['Cy', 'Al', 'Bo', 'Di'])
        ->and($rows->pluck('qualification')->all())->toBe(['in', 'in', 'out', 'out']);
});
