<?php

use App\Models\OpenPlayParticipant;
use App\Models\OpenPlaySession;
use App\Models\PlayerProfile;
use App\Models\Tournament;
use App\Models\TournamentParticipant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

function listedPerson(): User
{
    $user = User::factory()->create(['account_status' => 'active']);
    PlayerProfile::query()->updateOrCreate(['user_id' => $user->id], ['display_name' => $user->name]);

    return $user;
}

function queriesFor(string $url): int
{
    DB::flushQueryLog();
    DB::enableQueryLog();
    test()->getJson($url)->assertOk();
    DB::disableQueryLog();

    return count(DB::getQueryLog());
}

test('a session asks the database no more for twenty players than for five', function (string $page): void {
    $session = OpenPlaySession::factory()->inProgress()->create(['automation_mode' => 'manual', 'max_participants' => 40]);
    $join = fn (int $count) => collect(range(1, $count))->each(fn () => OpenPlayParticipant::factory()->waiting()->create(['open_play_session_id' => $session->id, 'user_id' => listedPerson()->id]));
    $this->actingAs($session->host, 'sanctum');
    $url = "/api/v1/open-play/{$session->id}{$page}";

    $join(5);
    queriesFor($url);
    $few = queriesFor($url);
    $join(15);
    queriesFor($url);

    expect(queriesFor($url))->toBeLessThanOrEqual($few + 2);
})->with(['session page' => '', 'dashboard' => '/dashboard', 'leaderboard' => '/leaderboard?per_page=50', 'queue' => '/queue']);

test('a tournament page asks the database no more for twenty entries than for four', function (): void {
    $pages = collect([4, 20])->map(function (int $count): int {
        $tournament = Tournament::factory()->create(['match_type' => 'singles', 'visibility' => 'public', 'published_at' => now(), 'status' => 'upcoming']);
        collect(range(1, $count))->each(fn () => TournamentParticipant::query()->create(['tournament_id' => $tournament->id, 'user_id' => listedPerson()->id, 'status' => 'registered']));
        $this->actingAs(listedPerson(), 'sanctum');

        return queriesFor("/api/v1/tournaments/{$tournament->id}");
    });

    expect($pages[1])->toBeLessThanOrEqual($pages[0] + 2);
});
