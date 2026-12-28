<?php

use App\Models\OpenPlayParticipant;
use App\Models\OpenPlaySession;
use App\Models\Tournament;
use App\Models\TournamentParticipant;
use App\Models\UmpireAssignment;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(RolesAndPermissionsSeeder::class);
});

function prepareUrl(string $type, int|string $id): string
{
    return "/api/v1/sync/bootstrap?device_id=host-tablet-1&platform=web&prepare_type={$type}&prepare_id={$id}";
}

test('the host downloads every match and player of a session, beyond the usual list limits', function (): void {
    $session = OpenPlaySession::factory()->inProgress()->create(['starts_at' => now()->addMonths(6)]);
    $players = OpenPlayParticipant::factory()->count(4)->waiting()->create(['open_play_session_id' => $session->id]);
    foreach (range(1, 125) as $n) {
        $session->matches()->create(['team_a' => [$players[0]->id], 'team_b' => [$players[1]->id], 'status' => 'completed', 'match_number' => $n]);
    }

    $data = $this->actingAs($session->host)->getJson(prepareUrl('open_play', $session->id))
        ->assertOk()
        ->assertJsonPath('data.prepared.type', 'open_play')
        ->assertJsonPath('data.prepared.id', (string) $session->id)
        ->assertJsonPath('data.prepared.matches', 125)
        ->assertJsonPath('data.prepared.participants', 4)
        ->json('data.datasets');

    expect(collect($data['open_play'])->pluck('id'))->toContain((string) $session->id)
        ->and(collect($data['open_play_matches'])->where('session_id', (string) $session->id)->count())->toBe(125);
});

test('only people involved in a session may download it in full', function (): void {
    $session = OpenPlaySession::factory()->inProgress()->create();
    $umpire = User::factory()->create(['account_status' => 'active']);
    UmpireAssignment::factory()->create(['event_type' => UmpireAssignment::EVENT_OPEN_PLAY, 'event_id' => $session->id, 'user_id' => $umpire->id]);

    $this->actingAs(User::factory()->create(['account_status' => 'active']))->getJson(prepareUrl('open_play', $session->id))
        ->assertForbidden()
        ->assertJsonPath('message', 'You can prepare an event for offline use when you run it, work at its venue, play in it or umpire it.');
    $this->actingAs($umpire)->getJson(prepareUrl('open_play', $session->id))->assertOk()->assertJsonPath('data.prepared.id', (string) $session->id);
});

test('a tournament is prepared by its players and organizer, not by anyone who can see it', function (): void {
    $tournament = Tournament::factory()->inProgress()->create();
    $player = User::factory()->create(['account_status' => 'active']);
    TournamentParticipant::query()->create(['tournament_id' => $tournament->id, 'user_id' => $player->id, 'status' => 'registered']);

    $this->actingAs(User::factory()->create(['account_status' => 'active']))->getJson(prepareUrl('tournament', $tournament->id))->assertForbidden();
    $this->actingAs($player)->getJson(prepareUrl('tournament', $tournament->id))
        ->assertOk()->assertJsonPath('data.prepared.type', 'tournament')->assertJsonPath('data.prepared.participants', 1);
    $this->actingAs($tournament->organizer)->getJson(prepareUrl('tournament', $tournament->id))->assertOk();
});

test('an unknown event type or a missing event is refused plainly', function (): void {
    $user = User::factory()->create(['account_status' => 'active']);

    $this->actingAs($user)->getJson(prepareUrl('booking', 1))->assertUnprocessable();
    $this->actingAs($user)->getJson(prepareUrl('open_play', 999999))->assertNotFound();
    $this->actingAs($user)->getJson('/api/v1/sync/bootstrap?device_id=phone-1')->assertOk()->assertJsonPath('data.prepared', null);
});
