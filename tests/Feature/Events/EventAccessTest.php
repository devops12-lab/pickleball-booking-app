<?php

use App\Models\AppNotification;
use App\Models\Club;
use App\Models\ClubMember;
use App\Models\EventInvite;
use App\Models\OpenPlayParticipant;
use App\Models\OpenPlaySession;
use App\Models\PlayerProfile;
use App\Models\TenantPaymentMethod;
use App\Models\Tournament;
use App\Models\User;
use App\Support\EventVisibility;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

function eventPlayer(string $name = 'Player One'): User
{
    $user = User::factory()->create(['name' => $name, 'account_status' => 'active', 'email_verified_at' => now()]);
    PlayerProfile::query()->updateOrCreate(['user_id' => $user->id], ['display_name' => $name, 'skill_level' => 'beginner', 'visibility' => 'public']);

    return $user;
}

/** @param  array<string, mixed>  $changes */
function accessSession(?User $host = null, array $changes = []): OpenPlaySession
{
    $host ??= eventPlayer('Host One');

    return OpenPlaySession::factory()->create([
        'organizer_type' => 'personal',
        'organizer_id' => $host->id,
        'host_id' => $host->id,
        'title' => 'Garage night',
        'status' => 'published',
        'fee' => 0,
        'skill_level' => 'all',
        'max_participants' => 8,
        ...$changes,
    ]);
}

/** @return list<string> */
function listedIds(object $test, string $list = 'open-play'): array
{
    return array_column($test->getJson("/api/v1/{$list}?page=1")->assertOk()->json('data'), 'id');
}

it('keeps sessions made before this listed, whatever their live board says', function (): void {
    $session = accessSession(changes: ['visibility' => 'private']);

    expect(listedIds($this))->toBe([(string) $session->id]);
    $this->getJson("/api/v1/open-play/{$session->id}")->assertOk()->assertJsonPath('data.access', 'public');
});

it('hides a private session everywhere from people outside it', function (): void {
    $session = accessSession();
    EventVisibility::change($session, 'private');
    $stranger = eventPlayer('Stranger');

    expect(listedIds($this))->toBe([]);
    $this->getJson("/api/v1/open-play/{$session->id}")->assertNotFound();
    $this->getJson("/api/v1/open-play/{$session->id}/teams")->assertNotFound();
    $this->getJson("/api/v1/open-play/{$session->id}/schedule")->assertNotFound();
    $this->getJson('/api/v1/public/open-play')->assertOk()->assertJsonPath('data', []);
    $this->getJson("/api/v1/public/open-play/{$session->id}")->assertNotFound();

    $this->actingAs($stranger, 'sanctum');
    expect(listedIds($this))->toBe([]);
    $this->getJson("/api/v1/open-play/{$session->id}")->assertNotFound();
    $this->getJson("/api/v1/open-play/{$session->id}/leaderboard")->assertForbidden();
    $this->getJson("/api/v1/events/open_play/{$session->id}/messages")->assertNotFound();
    $this->postJson("/api/v1/open-play/{$session->id}/join")->assertNotFound();
    $this->postJson("/api/v1/open-play/{$session->id}/register")->assertNotFound();
    $this->postJson("/api/v1/open-play/{$session->id}/guests", ['name' => 'Guest'])->assertNotFound();
    expect($session->participants()->count())->toBe(0);
});

it('lets an invited player find, open and join a private session', function (): void {
    $host = eventPlayer('Host One');
    $friend = eventPlayer('Friend');
    $session = accessSession($host);
    EventVisibility::change($session, 'private');

    $this->actingAs($host, 'sanctum')
        ->postJson("/api/v1/events/open_play/{$session->id}/invites", ['user_ids' => [$friend->id]])
        ->assertCreated()
        ->assertJsonPath('data.0.player.name', 'Friend')
        ->assertJsonPath('data.0.joined', false);
    // Inviting again is not a second notice.
    $this->postJson("/api/v1/events/open_play/{$session->id}/invites", ['user_ids' => [$friend->id]])->assertCreated();

    $notice = AppNotification::query()->where('user_id', $friend->id)->sole();
    expect($notice->link)->toBe($session->publicPath())
        ->and($notice->about)->toBe(['event_type' => 'open_play', 'event_id' => (string) $session->id]);

    $this->actingAs($friend, 'sanctum');
    expect(listedIds($this))->toBe([(string) $session->id]);
    $this->postJson("/api/v1/open-play/{$session->id}/join")->assertSuccessful();

    // Taking the invite back leaves someone who joined in the session.
    $this->actingAs($host, 'sanctum')->deleteJson("/api/v1/events/open_play/{$session->id}/invites/{$friend->id}")->assertOk()->assertJsonPath('data', []);
    $this->actingAs($friend, 'sanctum')->getJson("/api/v1/open-play/{$session->id}")->assertOk();
});

it('lets only the host invite', function (): void {
    $session = accessSession();
    $player = eventPlayer('Curious');

    $this->actingAs($player, 'sanctum')->postJson("/api/v1/events/open_play/{$session->id}/invites", ['user_ids' => [$player->id]])->assertForbidden();
    $this->getJson("/api/v1/events/open_play/{$session->id}/invites")->assertForbidden();
    expect(EventInvite::query()->count())->toBe(0);
});

it('opens a link-only session with its link, and remembers who had it', function (): void {
    $session = accessSession();
    EventVisibility::change($session, 'unlisted');
    $token = $session->fresh()->share_token;
    $player = eventPlayer('Linked');

    expect(listedIds($this))->toBe([]);
    $this->getJson("/api/v1/open-play/{$session->id}?token=wrong")->assertNotFound();
    $this->getJson("/api/v1/open-play/{$session->id}?token={$token}")->assertOk();
    expect(EventInvite::query()->count())->toBe(0);

    $this->actingAs($player, 'sanctum');
    $this->postJson("/api/v1/open-play/{$session->id}/join")->assertNotFound();
    $this->getJson("/api/v1/open-play/{$session->id}?token={$token}")->assertOk();
    $this->postJson("/api/v1/open-play/{$session->id}/join")->assertSuccessful();
});

it('closes the way in for people who only had the link when the session turns private', function (): void {
    $session = accessSession();
    EventVisibility::change($session, 'unlisted');
    $player = eventPlayer('Linked');
    $this->actingAs($player, 'sanctum')->getJson("/api/v1/open-play/{$session->id}?token={$session->fresh()->share_token}")->assertOk();

    EventVisibility::change($session, 'private');

    $this->getJson("/api/v1/open-play/{$session->id}")->assertNotFound();
    expect(listedIds($this))->toBe([]);
});

it('keeps a members-only session in the list so its club can find it', function (): void {
    $host = eventPlayer('Host One');
    $club = Club::factory()->create(['creator_id' => $host->id, 'status' => 'active']);
    ClubMember::factory()->create(['club_id' => $club->id, 'user_id' => $host->id, 'role' => 'owner', 'status' => 'active']);
    $session = accessSession($host, ['organizer_type' => 'community', 'organizer_id' => $club->id, 'members_only' => true]);

    EventVisibility::choose($session, 'public');

    expect(listedIds($this))->toBe([(string) $session->id])
        ->and(EventVisibility::of($session))->toBe('private');
});

it('saves who can find the session while setting it up', function (): void {
    $host = eventPlayer('Host One');
    $session = accessSession($host);

    $this->actingAs($host, 'sanctum')->patchJson("/api/v1/open-play/{$session->id}/share", ['visibility' => 'unlisted'])
        ->assertOk()
        ->assertJsonPath('data.access', 'unlisted')
        ->assertJsonPath('data.page_url', fn (string $url): bool => str_contains($url, "/sessions/{$session->fresh()->slug}?token="));
});

it('applies the same rules to tournaments', function (): void {
    $host = eventPlayer('Host One');
    $friend = eventPlayer('Friend');
    $tournament = Tournament::factory()->create(['organizer_id' => $host->id, 'host_type' => 'personal', 'host_id' => $host->id, 'status' => 'registration', 'match_type' => 'singles', 'format' => 'round_robin', 'entry_fee' => 0]);
    EventVisibility::change($tournament, 'private');
    $url = "/api/v1/tournaments/{$tournament->slug}";

    expect(listedIds($this, 'tournaments'))->toBe([]);
    $this->getJson($url)->assertNotFound();
    $this->actingAs($friend, 'sanctum')->getJson($url)->assertNotFound();
    $this->getJson("{$url}/bracket")->assertNotFound();
    $this->postJson("{$url}/register")->assertConflict()->assertJsonPath('message', 'This tournament is private.');

    $this->actingAs($host, 'sanctum')->postJson("/api/v1/events/tournament/{$tournament->id}/invites", ['user_ids' => [$friend->id]])->assertCreated();

    $this->actingAs($friend, 'sanctum');
    expect(listedIds($this, 'tournaments'))->toBe([(string) $tournament->id]);
    $this->postJson("{$url}/register")->assertSuccessful();
});

it('shows visitors how to pay without the account details', function (): void {
    $session = accessSession(changes: ['organizer_type' => 'venue', 'fee' => 100]);
    TenantPaymentMethod::query()->create(['tenant_id' => $session->tenant_id, 'name' => 'GCash', 'type' => 'gcash', 'account_name' => 'Smash Courts', 'account_number' => '09171234567', 'is_active' => true, 'sort_order' => 0]);

    $this->getJson("/api/v1/open-play/{$session->id}")
        ->assertOk()
        ->assertJsonPath('data.payment_channels.0.name', 'GCash')
        ->assertJsonPath('data.payment_channels.0.account_number', null)
        ->assertDontSee('09171234567');
    $this->actingAs(eventPlayer(), 'sanctum')
        ->getJson("/api/v1/open-play/{$session->id}")
        ->assertJsonPath('data.payment_channels.0.account_number', '09171234567');
});

it('sends sessions with a fee or rules from the older join address to their page', function (): void {
    $session = accessSession(changes: ['fee' => 100]);

    $this->actingAs(eventPlayer(), 'sanctum')->postJson("/api/v1/players/open-play/{$session->id}/join")->assertConflict();
    expect(OpenPlayParticipant::query()->count())->toBe(0);
});
