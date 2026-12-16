<?php

use App\Models\Court;
use App\Models\Facility;
use App\Models\MatchResultAudit;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\TenantUser;
use App\Models\Tournament;
use App\Models\TournamentMatch;
use App\Models\TournamentParticipant;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(RolesAndPermissionsSeeder::class);

    $this->club = Tenant::create([
        'name' => 'Bracket Arena',
        'slug' => 'bracket-arena',
        'business_email' => 'arena@courtflex.test',
        'status' => 'active',
    ]);

    $this->facility = Facility::create([
        'tenant_id' => $this->club->id,
        'name' => 'Arena Main',
        'slug' => 'arena-main',
        'address' => '1 Arena Way',
        'city' => 'Manila',
        'is_active' => true,
    ]);

    $this->court1 = Court::create([
        'tenant_id' => $this->club->id,
        'facility_id' => $this->facility->id,
        'name' => 'Court 1',
        'hourly_rate' => '400.00',
        'is_active' => true,
    ]);

    $this->court2 = Court::create([
        'tenant_id' => $this->club->id,
        'facility_id' => $this->facility->id,
        'name' => 'Court 2',
        'hourly_rate' => '400.00',
        'is_active' => true,
    ]);

    $this->organizer = User::create([
        'name' => 'Tournament Organizer',
        'email' => 'org@bracket.test',
        'password' => Hash::make('Password123!'),
        'account_status' => 'active',
        'email_verified_at' => now(),
    ]);

    TenantUser::create([
        'tenant_id' => $this->club->id,
        'user_id' => $this->organizer->id,
        'role_id' => Role::where('name', 'owner')->firstOrFail()->id,
        'status' => 'active',
    ]);

    $this->players = collect(range(1, 6))->map(function (int $i): User {
        return User::create([
            'name' => "Player {$i}",
            'email' => "p{$i}@bracket.test",
            'password' => Hash::make('Password123!'),
            'account_status' => 'active',
            'email_verified_at' => now(),
        ]);
    });
});

function createTournamentWithEntries(object $ctx, string $format, int $count = 4, ?int $pools = null): Tournament
{
    $tournament = Tournament::create([
        'tenant_id' => $ctx->club->id,
        'venue_id' => $ctx->club->id,
        'organizer_id' => $ctx->organizer->id,
        'name' => "CourtFlex {$format} Open",
        'slug' => "courtflex-{$format}-".uniqid(),
        'format' => $format,
        'match_type' => 'singles',
        'court_ids' => [$ctx->court1->id, $ctx->court2->id],
        'starts_at' => now()->addDay(),
        'ends_at' => now()->addDays(2),
        'capacity' => 16,
        'pools' => $pools,
        'status' => 'registration',
        'visibility' => 'public',
    ]);

    foreach ($ctx->players->take($count) as $idx => $player) {
        TournamentParticipant::create([
            'tournament_id' => $tournament->id,
            'user_id' => $player->id,
            'rating' => 1500 - ($idx * 50),
            'status' => 'confirmed',
        ]);
    }

    return $tournament;
}

it('returns 503 when brackets kill switch is disabled in production', function (): void {
    config(['brackets.enabled' => false]);
    $tournament = createTournamentWithEntries($this, 'single_elimination', 4);

    $this->getJson("/api/v1/public/tournaments/{$tournament->slug}/bracket")
        ->assertStatus(503)
        ->assertJsonPath('errors.code.0', 'brackets_disabled');
});

it('generates single elimination with uneven participants and BYEs, advances winners, and locks regeneration after start', function (): void {
    // 5 participants -> bracket size 8 with 3 BYEs auto-advanced to Round 2
    $tournament = createTournamentWithEntries($this, 'single_elimination', 5);

    $gen = $this->actingAs($this->organizer, 'sanctum')
        ->postJson("/api/v1/tournaments/{$tournament->id}/bracket/generate", [
            'seeding_mode' => 'rating',
        ]);

    $gen->assertOk()
        ->assertJsonPath('data.tournament.format', 'single_elimination');

    $matches = collect($gen->json('data.matches'));
    expect($matches->where('bye', true)->count())->toBe(3);

    // Regeneration without confirm_regenerate is rejected (409)
    $this->actingAs($this->organizer, 'sanctum')
        ->postJson("/api/v1/tournaments/{$tournament->id}/bracket/generate")
        ->assertStatus(409);

    // Regeneration WITH confirm_regenerate before any match starts succeeds
    $regen = $this->actingAs($this->organizer, 'sanctum')
        ->postJson("/api/v1/tournaments/{$tournament->id}/bracket/generate", [
            'seeding_mode' => 'random',
            'confirm_regenerate' => true,
        ]);
    $regen->assertOk();

    // Find a ready Round 1 match, test invalid score rejection, then submit valid score
    $readyMatch = TournamentMatch::query()
        ->where('tournament_id', $tournament->id)
        ->where('status', 'ready')
        ->firstOrFail();

    $this->actingAs($this->organizer, 'sanctum')
        ->postJson("/api/v1/tournaments/{$tournament->id}/matches/{$readyMatch->id}/result", [
            'winner_id' => $readyMatch->participant1_id,
            'score' => 'invalid-score',
        ])
        ->assertStatus(422);

    $submit = $this->actingAs($this->organizer, 'sanctum')
        ->postJson("/api/v1/tournaments/{$tournament->id}/matches/{$readyMatch->id}/result", [
            'winner_id' => $readyMatch->participant1_id,
            'score' => '11-7, 11-9',
        ]);

    $submit->assertOk();

    // Duplicate result without is_correction must be rejected (409)
    $this->actingAs($this->organizer, 'sanctum')
        ->postJson("/api/v1/tournaments/{$tournament->id}/matches/{$readyMatch->id}/result", [
            'winner_id' => $readyMatch->participant1_id,
            'score' => '11-7, 11-9',
        ])
        ->assertStatus(409);

    // Regeneration after a completed match must be blocked (409)
    $this->actingAs($this->organizer, 'sanctum')
        ->postJson("/api/v1/tournaments/{$tournament->id}/bracket/generate", [
            'confirm_regenerate' => true,
        ])
        ->assertStatus(409);

    // Dispute workflow logs audit entry
    $this->actingAs($this->organizer, 'sanctum')
        ->postJson("/api/v1/tournaments/{$tournament->id}/matches/{$readyMatch->id}/dispute", [
            'reason' => 'Scorekeeper entered wrong side in set 2',
        ])
        ->assertOk();

    expect(MatchResultAudit::query()->where('entity_id', $readyMatch->id)->where('action', 'disputed')->exists())->toBeTrue();
});

it('generates double elimination with winners, losers, and grand final and drops losers into losers bracket', function (): void {
    $tournament = createTournamentWithEntries($this, 'double_elimination', 4);

    $gen = $this->actingAs($this->organizer, 'sanctum')
        ->postJson("/api/v1/tournaments/{$tournament->id}/bracket/generate");

    $gen->assertOk();
    $matches = collect($gen->json('data.matches'));

    expect($matches->where('bracket_side', 'winners')->count())->toBe(3);
    expect($matches->where('bracket_side', 'losers')->count())->toBe(2);
    expect($matches->where('bracket_side', 'grand_final')->count())->toBe(1);

    // Complete Winners Round 1 Match 1 -> winner goes to Winners Final, loser drops to Losers Round 1
    $wr1 = TournamentMatch::query()
        ->where('tournament_id', $tournament->id)
        ->where('bracket_side', 'winners')
        ->where('round_number', 1)
        ->firstOrFail();

    $winnerId = $wr1->participant1_id;
    $loserId = $wr1->participant2_id;

    $this->actingAs($this->organizer, 'sanctum')
        ->postJson("/api/v1/tournaments/{$tournament->id}/matches/{$wr1->id}/result", [
            'winner_id' => $winnerId,
            'score' => '11-6',
        ])
        ->assertOk();

    $losersMatch = TournamentMatch::query()->findOrFail($wr1->loser_next_match_id);
    expect([$losersMatch->participant1_id, $losersMatch->participant2_id])->toContain($loserId);
});

it('supports round robin and pool play + knockout automatic stage advancement', function (): void {
    $rr = createTournamentWithEntries($this, 'round_robin', 4);
    $rrRes = $this->actingAs($this->organizer, 'sanctum')
        ->postJson("/api/v1/tournaments/{$rr->id}/bracket/generate");
    $rrRes->assertOk();
    expect(count($rrRes->json('data.matches')))->toBe(6);

    $poolKo = createTournamentWithEntries($this, 'pool_knockout', 4, 2);
    $pkRes = $this->actingAs($this->organizer, 'sanctum')
        ->postJson("/api/v1/tournaments/{$poolKo->id}/bracket/generate");
    $pkRes->assertOk();

    // Complete all pool matches -> knockout stage should auto-generate
    $poolMatches = TournamentMatch::query()->where('tournament_id', $poolKo->id)->where('stage', 'pool')->get();
    expect($poolMatches->count())->toBe(2);

    foreach ($poolMatches as $pm) {
        $this->actingAs($this->organizer, 'sanctum')
            ->postJson("/api/v1/tournaments/{$poolKo->id}/matches/{$pm->id}/result", [
                'winner_id' => $pm->participant1_id,
                'score' => '11-5',
            ])
            ->assertOk();
    }

    expect(TournamentMatch::query()->where('tournament_id', $poolKo->id)->where('stage', 'knockout')->count())->toBeGreaterThan(0);
});

it('enforces public, unlisted token, and private visibility and serves Open Graph metadata', function (): void {
    $tournament = createTournamentWithEntries($this, 'single_elimination', 4);

    // Publish as unlisted
    $pub = $this->actingAs($this->organizer, 'sanctum')
        ->postJson("/api/v1/tournaments/{$tournament->id}/publish", [
            'visibility' => 'unlisted',
        ]);
    $pub->assertOk();
    $token = $pub->json('data.tournament.share_token');
    expect($token)->not->toBeEmpty();

    // Unlisted without token -> 403
    $this->getJson("/api/v1/public/tournaments/{$tournament->slug}/bracket")
        ->assertStatus(403);

    // Unlisted with valid token -> 200 without login (and no private fields)
    $this->getJson("/api/v1/public/tournaments/{$tournament->slug}/bracket?token={$token}")
        ->assertOk()
        ->assertJsonPath('data.tournament.share_token', null);

    // Server-rendered OG preview page
    $og = $this->get("/share/tournaments/{$tournament->slug}/bracket?token={$token}");
    $og->assertOk();
    expect($og->getContent())->toContain('property="og:title"');
    expect($og->getContent())->toContain('name="twitter:card"');

    // Unpublish -> private -> 403
    $this->actingAs($this->organizer, 'sanctum')
        ->postJson("/api/v1/tournaments/{$tournament->id}/unpublish")
        ->assertOk();

    $this->getJson("/api/v1/public/tournaments/{$tournament->slug}/bracket?token={$token}")
        ->assertStatus(403);

    // Unauthorized player cannot submit results
    $this->actingAs($this->players->first(), 'sanctum')
        ->postJson("/api/v1/tournaments/{$tournament->id}/bracket/generate")
        ->assertStatus(403);
});
