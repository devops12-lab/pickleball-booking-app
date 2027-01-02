<?php

use App\Enums\CourtAllocationStatus;
use App\Enums\MatchLifecycleStatus;
use App\Enums\ParticipantState;
use App\Models\AppNotification;
use App\Models\Court;
use App\Models\Facility;
use App\Models\GameMatch;
use App\Models\OpenPlayCourtAllocation;
use App\Models\OpenPlayMatch;
use App\Models\OpenPlayParticipant;
use App\Models\OpenPlaySession;
use App\Models\PlayerProfile;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\TenantUser;
use App\Models\Tournament;
use App\Models\TournamentMatch;
use App\Models\TournamentParticipant;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(RolesAndPermissionsSeeder::class);

    $ownerRole = Role::where('name', 'club_owner')->first()
        ?? Role::firstOrCreate(['name' => 'owner'], ['label' => 'Owner']);

    $this->host = User::factory()->create(['name' => 'Session Host', 'account_status' => 'active']);
    $this->referee = User::factory()->create(['name' => 'Ref Alex', 'account_status' => 'active']);
    PlayerProfile::create(['user_id' => $this->referee->id, 'display_name' => 'Ref Alex', 'skill_level' => 'intermediate']);

    $this->p1 = User::factory()->create(['name' => 'Player One', 'account_status' => 'active']);
    $this->p2 = User::factory()->create(['name' => 'Player Two', 'account_status' => 'active']);
    PlayerProfile::create(['user_id' => $this->p1->id, 'display_name' => 'Player One', 'skill_level' => 'intermediate']);
    PlayerProfile::create(['user_id' => $this->p2->id, 'display_name' => 'Player Two', 'skill_level' => 'intermediate']);

    $this->tenant = Tenant::create([
        'name' => 'CourtFlex Arena',
        'slug' => 'courtflex-arena',
        'business_email' => 'arena@courtflex.test',
        'status' => 'active',
    ]);
    TenantUser::create([
        'tenant_id' => $this->tenant->id,
        'user_id' => $this->host->id,
        'role_id' => $ownerRole->id,
        'status' => 'active',
    ]);

    $facility = Facility::create([
        'tenant_id' => $this->tenant->id,
        'name' => 'Main Hall',
        'slug' => 'main-hall',
        'address' => '100 Main St',
        'city' => 'Makati',
        'is_active' => true,
    ]);
    $this->court1 = Court::create([
        'tenant_id' => $this->tenant->id,
        'facility_id' => $facility->id,
        'name' => 'Court 1',
        'surface_type' => 'acrylic',
        'is_active' => true,
        'hourly_rate' => 500,
    ]);
    $this->court2 = Court::create([
        'tenant_id' => $this->tenant->id,
        'facility_id' => $facility->id,
        'name' => 'Court 2',
        'surface_type' => 'acrylic',
        'is_active' => true,
        'hourly_rate' => 500,
    ]);

    $this->session = OpenPlaySession::create([
        'tenant_id' => $this->tenant->id,
        'organizer_type' => 'venue',
        'organizer_id' => $this->tenant->id,
        'host_id' => $this->host->id,
        'court_id' => $this->court1->id,
        'title' => 'Friday Night Open Play',
        'play_mode' => 'singles',
        'starts_at' => now()->subMinutes(10),
        'ends_at' => now()->addHours(2),
        'max_participants' => 16,
        'status' => 'in_progress',
    ]);
    $this->session->courts()->sync([$this->court1->id, $this->court2->id]);

    $this->part1 = OpenPlayParticipant::create([
        'open_play_session_id' => $this->session->id,
        'user_id' => $this->p1->id,
        'status' => 'checked_in',
        'check_in_status' => 'checked_in',
        'participant_state' => ParticipantState::Waiting->value,
    ]);
    $this->part2 = OpenPlayParticipant::create([
        'open_play_session_id' => $this->session->id,
        'user_id' => $this->p2->id,
        'status' => 'checked_in',
        'check_in_status' => 'checked_in',
        'participant_state' => ParticipantState::Waiting->value,
    ]);
});

it('assigns manual tag to court and inherits it when starting a match', function (): void {
    $assign = $this->actingAs($this->host, 'sanctum')
        ->patchJson("/api/v1/open-play/{$this->session->id}/courts/{$this->court1->id}/scorer", [
            'scoring_mode' => 'manual',
            'scorer_tag' => 'Ref Carlo',
        ]);

    $assign->assertOk()
        ->assertJsonPath('data.scoring_mode', 'manual')
        ->assertJsonPath('data.scorer_tag', 'Ref Carlo');

    $match = OpenPlayMatch::create([
        'open_play_session_id' => $this->session->id,
        'court_id' => $this->court1->id,
        'team_a' => [$this->part1->id],
        'team_b' => [$this->part2->id],
        'status' => MatchLifecycleStatus::Generated->value,
    ]);

    $start = $this->actingAs($this->host, 'sanctum')
        ->postJson("/api/v1/open-play/{$this->session->id}/matches/{$match->id}/start");

    $start->assertOk()
        ->assertJsonPath('data.scoring_mode', 'manual')
        ->assertJsonPath('data.scorer_tag', 'Ref Carlo')
        ->assertJsonPath('data.game_match_id', null);

    expect($match->fresh()->status)->toBe(MatchLifecycleStatus::InProgress);

    // Tied manual scores are rejected
    $this->actingAs($this->host, 'sanctum')
        ->postJson("/api/v1/open-play/{$this->session->id}/matches/{$match->id}/complete", [
            'team_a_score' => 11,
            'team_b_score' => 11,
        ])
        ->assertUnprocessable();

    // Host inputs final manual scores (11-8) and submits record -> winner is derived automatically
    $this->actingAs($this->host, 'sanctum')
        ->postJson("/api/v1/open-play/{$this->session->id}/matches/{$match->id}/complete", [
            'team_a_score' => 11,
            'team_b_score' => 8,
        ])
        ->assertOk()
        ->assertJsonPath('data.winner_side', 0);

    $done = $match->fresh();
    expect($done->status)->toBe(MatchLifecycleStatus::Completed);
    expect($done->score)->toBe('11-8');
    expect($done->winner_side)->toBe(0);
});

it('assigns registered user as live scorer and auto-records open play match when scorer submits score', function (): void {
    // Inactive user cannot be assigned as Live Scorer
    $inactive = User::factory()->create(['name' => 'Suspended User', 'account_status' => 'suspended']);
    $badAssign = $this->actingAs($this->host, 'sanctum')
        ->patchJson("/api/v1/open-play/{$this->session->id}/courts/{$this->court2->id}/scorer", [
            'scoring_mode' => 'live_scorer',
            'scorer_user_id' => $inactive->id,
        ]);
    $badAssign->assertUnprocessable();

    // Assign eligible registered player as Live Scorer for Court 2
    $assign = $this->actingAs($this->host, 'sanctum')
        ->patchJson("/api/v1/open-play/{$this->session->id}/courts/{$this->court2->id}/scorer", [
            'scoring_mode' => 'live_scorer',
            'scorer_user_id' => $this->referee->id,
        ]);

    $assign->assertOk()
        ->assertJsonPath('data.scoring_mode', 'live_scorer')
        ->assertJsonPath('data.scorer.id', (string) $this->referee->id);

    // Pre-start court assignment notification points to the court live-match resolver route
    $preStartNotif = AppNotification::query()
        ->where('user_id', $this->referee->id)
        ->where('type', 'scorer_assigned')
        ->latest('created_at')
        ->first();
    expect($preStartNotif)->not->toBeNull();
    expect($preStartNotif->link)->toBe($this->session->courtScorePath($this->court2));

    // Court live-match endpoint returns null game_match_id before match starts
    $this->actingAs($this->referee, 'sanctum')
        ->getJson("/api/v1/open-play/{$this->session->id}/courts/{$this->court2->id}/live-match")
        ->assertOk()
        ->assertJsonPath('data.game_match_id', null);

    $match = OpenPlayMatch::create([
        'open_play_session_id' => $this->session->id,
        'court_id' => $this->court2->id,
        'team_a' => [$this->part1->id],
        'team_b' => [$this->part2->id],
        'status' => MatchLifecycleStatus::Generated->value,
    ]);
    OpenPlayCourtAllocation::where('open_play_session_id', $this->session->id)
        ->where('court_id', $this->court2->id)
        ->update(['current_match_id' => $match->id, 'status' => CourtAllocationStatus::InPlay->value]);

    // Host starts the match -> linked GameMatch is assigned to Ref Alex
    $start = $this->actingAs($this->host, 'sanctum')
        ->postJson("/api/v1/open-play/{$this->session->id}/matches/{$match->id}/start");

    $start->assertOk()->assertJsonPath('data.scoring_mode', 'live_scorer');
    $gameMatchId = $start->json('data.game_match_id');
    expect($gameMatchId)->not->toBeNull();

    // Court live-match endpoint now resolves directly to the live GameMatch ID
    $this->actingAs($this->referee, 'sanctum')
        ->getJson("/api/v1/open-play/{$this->session->id}/courts/{$this->court2->id}/live-match")
        ->assertOk()
        ->assertJsonPath('data.game_match_id', (string) $gameMatchId)
        ->assertJsonPath('data.live_url', $this->session->matchPath(GameMatch::query()->findOrFail($gameMatchId)));

    // Earlier pre-start notification link is also upgraded directly to the live GameMatch link
    expect($preStartNotif->fresh()->link)->toBe($this->session->matchPath(GameMatch::query()->findOrFail($gameMatchId)));

    $gameMatch = GameMatch::findOrFail((int) $gameMatchId);
    expect((int) $gameMatch->scorer_id)->toBe((int) $this->referee->id);

    // Assigned referee submits the final score -> OpenPlayMatch is staged as awaiting_confirmation (NOT yet recorded to leaderboard!)
    $submit = $this->actingAs($this->referee, 'sanctum')
        ->postJson("/api/v1/matches/{$gameMatch->id}/submit-result", [
            'winner' => 0,
            'score' => '11-6',
        ]);
    $submit->assertOk();

    $stagedMatch = $match->fresh();
    expect($stagedMatch->status)->toBe(MatchLifecycleStatus::AwaitingConfirmation);
    expect($stagedMatch->score)->toBe('11-6');
    expect($stagedMatch->winner_side)->toBe(0);

    // Leaderboard has NOT recorded the win yet until the host clicks Record Result
    $boardBefore = $this->actingAs($this->p1, 'sanctum')
        ->getJson("/api/v1/open-play/{$this->session->id}/leaderboard");
    $boardBefore->assertOk();
    expect($boardBefore->json('data.entries.0.wins'))->toBe(0);

    // Host clicks Record Result -> now completes match and records to leaderboard!
    $record = $this->actingAs($this->host, 'sanctum')
        ->postJson("/api/v1/open-play/{$this->session->id}/matches/{$match->id}/complete");
    $record->assertOk()->assertJsonPath('data.winner_side', 0);

    $freshMatch = $match->fresh();
    expect($freshMatch->status)->toBe(MatchLifecycleStatus::Completed);
    expect($freshMatch->score)->toBe('11-6');
    expect($freshMatch->winner_side)->toBe(0);

    // Participating player can see their updated stats & leaderboard on the Open Play page
    $board = $this->actingAs($this->p1, 'sanctum')
        ->getJson("/api/v1/open-play/{$this->session->id}/leaderboard");

    $board->assertOk()
        ->assertJsonPath('data.entries.0.player.id', (string) $this->p1->id)
        ->assertJsonPath('data.entries.0.wins', 1);
});

it('exposes ranked leaderboard stats on tournament detail for single elimination players', function (): void {
    $tournament = Tournament::create([
        'tenant_id' => $this->tenant->id,
        'venue_id' => $this->tenant->id,
        'organizer_id' => $this->host->id,
        'host_type' => 'venue',
        'host_id' => $this->tenant->id,
        'name' => 'Singles Open',
        'slug' => 'singles-open-test',
        'format' => 'single_elimination',
        'match_type' => 'singles',
        'starts_at' => now(),
        'ends_at' => now()->addHours(6),
        'registration_deadline' => now()->subHour(),
        'capacity' => 8,
        'max_teams' => 8,
        'status' => 'in_progress',
    ]);

    $e1 = TournamentParticipant::create([
        'tournament_id' => $tournament->id,
        'user_id' => $this->p1->id,
        'status' => 'confirmed',
        'seed' => 1,
    ]);
    $e2 = TournamentParticipant::create([
        'tournament_id' => $tournament->id,
        'user_id' => $this->p2->id,
        'status' => 'confirmed',
        'seed' => 2,
    ]);

    TournamentMatch::create([
        'tournament_id' => $tournament->id,
        'round_number' => 1,
        'match_number' => 1,
        'participant1_id' => $e1->id,
        'participant2_id' => $e2->id,
        'winner_id' => $e1->id,
        'score' => '11-4',
        'status' => 'completed',
    ]);

    $detail = $this->actingAs($this->p1, 'sanctum')
        ->getJson("/api/v1/tournaments/{$tournament->slug}");

    $detail->assertOk()
        ->assertJsonPath('data.my_entry_id', (string) $e1->id)
        ->assertJsonPath('data.leaderboard.0.entry_id', (string) $e1->id)
        ->assertJsonPath('data.leaderboard.0.wins', 1)
        ->assertJsonPath('data.leaderboard.0.point_diff', 7);
});
