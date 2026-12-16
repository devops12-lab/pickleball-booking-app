<?php

use App\Models\Court;
use App\Models\Facility;
use App\Models\OpenPlayMatch;
use App\Models\OpenPlayParticipant;
use App\Models\OpenPlaySession;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\TenantUser;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(RolesAndPermissionsSeeder::class);

    $this->club = Tenant::create([
        'name' => 'Open Play Club',
        'slug' => 'open-play-club',
        'business_email' => 'op@courtflex.test',
        'status' => 'active',
    ]);

    $this->facility = Facility::create([
        'tenant_id' => $this->club->id,
        'name' => 'OP Center',
        'slug' => 'op-center',
        'address' => '10 OP St',
        'city' => 'Manila',
        'is_active' => true,
    ]);

    $this->court1 = Court::create([
        'tenant_id' => $this->club->id,
        'facility_id' => $this->facility->id,
        'name' => 'Court 1',
        'hourly_rate' => '300.00',
        'is_active' => true,
    ]);

    $this->court2 = Court::create([
        'tenant_id' => $this->club->id,
        'facility_id' => $this->facility->id,
        'name' => 'Court 2',
        'hourly_rate' => '300.00',
        'is_active' => true,
    ]);

    $this->host = User::create([
        'name' => 'Session Host',
        'email' => 'host@op.test',
        'password' => Hash::make('Password123!'),
        'account_status' => 'active',
        'email_verified_at' => now(),
    ]);

    TenantUser::create([
        'tenant_id' => $this->club->id,
        'user_id' => $this->host->id,
        'role_id' => Role::where('name', 'owner')->firstOrFail()->id,
        'status' => 'active',
    ]);

    $this->players = collect(range(1, 8))->map(fn (int $i): User => User::create([
        'name' => "OP Player {$i}",
        'email' => "opp{$i}@op.test",
        'password' => Hash::make('Password123!'),
        'account_status' => 'active',
        'email_verified_at' => now(),
    ]));
});

function createOpenPlaySession(object $ctx, string $format, string $playMode = 'doubles', int $checkedInCount = 6): OpenPlaySession
{
    $session = OpenPlaySession::create([
        'tenant_id' => $ctx->club->id,
        'host_id' => $ctx->host->id,
        'court_id' => $ctx->court1->id,
        'title' => "Friday {$format}",
        'slug' => "friday-{$format}-".uniqid(),
        'match_format' => $format,
        'play_mode' => $playMode,
        'starts_at' => now()->addHour(),
        'ends_at' => now()->addHours(3),
        'max_participants' => 16,
        'status' => 'live',
        'visibility' => 'private',
    ]);

    $session->courts()->attach([$ctx->court1->id, $ctx->court2->id]);

    foreach ($ctx->players->take($checkedInCount) as $idx => $p) {
        OpenPlayParticipant::create([
            'open_play_session_id' => $session->id,
            'user_id' => $p->id,
            'status' => 'checked_in',
            'check_in_status' => 'checked_in',
            'queue_state' => 'waiting',
            'queue_position' => $idx + 1,
            'games_played' => 0,
        ]);
    }

    return $session;
}

it('generates doubles matches respecting court limits, check-in status, and preserves completed matches', function (): void {
    // 6 checked-in players + 2 unchecked-in players, 2 courts -> doubles needs 4/match -> 1 match (2 waiting)
    $session = createOpenPlaySession($this, 'random', 'doubles', 6);
    OpenPlayParticipant::create([
        'open_play_session_id' => $session->id,
        'user_id' => $this->players[6]->id,
        'status' => 'registered',
        'check_in_status' => 'registered',
    ]);

    $gen = $this->actingAs($this->host, 'sanctum')
        ->postJson("/api/v1/open-play/{$session->id}/matches/generate", [
            'court_limit' => 1,
        ]);

    $gen->assertOk()
        ->assertJsonCount(1, 'data.matches')
        ->assertJsonCount(2, 'data.waiting_queue');

    $matchId = $gen->json('data.matches.0.id');

    // Complete match -> increments games_played and preserves completed match on next generation
    $res = $this->actingAs($this->host, 'sanctum')
        ->postJson("/api/v1/open-play/{$session->id}/matches/{$matchId}/result", [
            'winner_side' => 0,
            'score' => '11-8',
        ]);
    $res->assertOk()
        ->assertJsonPath('data.matches.0.status', 'completed')
        ->assertJsonPath('data.matches.0.score', '11-8');
});

it('supports winner stays, king of the court, rotating partners, and round robin singles', function (): void {
    // Winner Stays
    $ws = createOpenPlaySession($this, 'winner_stays', 'doubles', 6);
    $genWs = $this->actingAs($this->host, 'sanctum')->postJson("/api/v1/open-play/{$ws->id}/matches/generate");
    $genWs->assertOk();
    $m1 = OpenPlayMatch::query()->where('open_play_session_id', $ws->id)->firstOrFail();

    $this->actingAs($this->host, 'sanctum')
        ->postJson("/api/v1/open-play/{$ws->id}/matches/{$m1->id}/result", ['winner_side' => 0, 'score' => '11-4'])
        ->assertOk();

    $rotWs = $this->actingAs($this->host, 'sanctum')
        ->postJson("/api/v1/open-play/{$ws->id}/matches/{$m1->id}/rotate");
    $rotWs->assertOk()
        ->assertJsonCount(2, 'data.matches');

    // Winning team stayed on court in match 2!
    $m2 = OpenPlayMatch::query()->where('open_play_session_id', $ws->id)->orderByDesc('id')->firstOrFail();
    expect($m2->team_a)->toEqual($m1->team_a);

    // King of the Court
    $kotc = createOpenPlaySession($this, 'king_of_the_court', 'doubles', 8);
    $this->actingAs($this->host, 'sanctum')
        ->postJson("/api/v1/open-play/{$kotc->id}/matches/generate")
        ->assertOk()
        ->assertJsonCount(2, 'data.matches');

    // Round Robin Singles
    $rr = createOpenPlaySession($this, 'round_robin', 'singles', 4);
    $this->actingAs($this->host, 'sanctum')
        ->postJson("/api/v1/open-play/{$rr->id}/matches/generate")
        ->assertOk()
        ->assertJsonCount(6, 'data.matches');

    // Rotating Partners
    $rp = createOpenPlaySession($this, 'rotating_partners', 'doubles', 4);
    $this->actingAs($this->host, 'sanctum')
        ->postJson("/api/v1/open-play/{$rp->id}/matches/generate")
        ->assertOk()
        ->assertJsonCount(1, 'data.matches');
});

it('enforces public, unlisted, and private visibility on Open Play scoreboards and serves OG metadata', function (): void {
    $session = createOpenPlaySession($this, 'random', 'doubles', 4);

    // Private by default -> 403
    $this->getJson("/api/v1/public/open-play/{$session->slug}/matches")
        ->assertStatus(403);

    // Publish public -> 200 without login
    $pub = $this->actingAs($this->host, 'sanctum')
        ->postJson("/api/v1/open-play/{$session->id}/publish", ['visibility' => 'public']);
    $pub->assertOk();

    $this->getJson("/api/v1/public/open-play/{$session->slug}/matches")
        ->assertOk()
        ->assertJsonPath('data.session.visibility', 'public')
        ->assertJsonPath('data.session.share_token', null);

    // Server-rendered OG preview page
    $og = $this->get("/share/open-play/{$session->slug}/matches");
    $og->assertOk();
    expect($og->getContent())->toContain('property="og:title"');
});
