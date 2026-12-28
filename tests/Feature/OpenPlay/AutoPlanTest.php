<?php

use App\Enums\CourtAllocationStatus;
use App\Enums\ParticipantState;
use App\Models\Court;
use App\Models\Facility;
use App\Models\OpenPlayCourtAllocation;
use App\Models\OpenPlayMatch;
use App\Models\OpenPlayParticipant;
use App\Models\OpenPlaySession;
use App\Models\PlayerProfile;
use App\Models\User;
use App\Services\OpenPlay\AutoPlanner;
use App\Services\OpenPlay\MatchLifecycleManager;
use App\Services\OpenPlay\PostMatchProcessor;
use App\Support\OpenPlay\DashboardView;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

function addCourtToSession(OpenPlaySession $session): Court
{
    $facility = Facility::factory()->create(['tenant_id' => $session->tenant_id]);
    $court = Court::factory()->create(['facility_id' => $facility->id]);

    $session->courts()->attach($court->id);

    return $court;
}

test('starting a session auto-plans matches on every available court', function (): void {
    $host = User::factory()->create();
    $session = OpenPlaySession::factory()->ready()->create([
        'host_id' => $host->id,
        'organizer_id' => $host->id,
        'status' => 'ready',
        'play_mode' => 'doubles',
    ]);
    addCourtToSession($session);

    OpenPlayParticipant::factory()->count(8)->checkedIn()->create([
        'open_play_session_id' => $session->id,
    ]);

    Sanctum::actingAs($host);

    $this->postJson("/api/v1/open-play/{$session->id}/start")
        ->assertOk()
        ->assertJsonPath('data.planned_matches', 2);

    expect(OpenPlayMatch::query()->where('open_play_session_id', $session->id)->count())->toBe(2)
        ->and(OpenPlayCourtAllocation::query()
            ->where('open_play_session_id', $session->id)
            ->where('status', CourtAllocationStatus::InPlay->value)
            ->count())->toBe(2)
        ->and(OpenPlayParticipant::query()
            ->where('open_play_session_id', $session->id)
            ->where('participant_state', ParticipantState::Called->value)
            ->count())->toBe(8)
        ->and(OpenPlayMatch::query()
            ->where('open_play_session_id', $session->id)
            ->where('status', 'called')
            ->count())->toBe(2);
});

test('starting a session checks in registered players and queues them automatically', function (): void {
    $host = User::factory()->create();
    $session = OpenPlaySession::factory()->ready()->create([
        'host_id' => $host->id,
        'organizer_id' => $host->id,
        'status' => 'ready',
        'play_mode' => 'doubles',
    ]);
    addCourtToSession($session);

    OpenPlayParticipant::factory()->count(8)->checkedIn()->create(['open_play_session_id' => $session->id]);
    // Registered, but not here yet: nobody calls them to a court.
    $absent = OpenPlayParticipant::factory()->create([
        'open_play_session_id' => $session->id,
        'status' => 'registered',
        'participant_state' => ParticipantState::Registered->value,
    ]);

    Sanctum::actingAs($host);

    $this->postJson("/api/v1/open-play/{$session->id}/start")
        ->assertOk()
        ->assertJsonPath('data.queued_players', 8)
        ->assertJsonPath('data.planned_matches', 2);

    expect($absent->fresh()->participant_state)->toBe(ParticipantState::Registered)
        ->and(OpenPlayParticipant::query()
            ->where('open_play_session_id', $session->id)
            ->where('status', 'checked_in')
            ->count())->toBe(8)
        ->and(OpenPlayParticipant::query()
            ->where('open_play_session_id', $session->id)
            ->where('participant_state', ParticipantState::Called->value)
            ->count())->toBe(8)
        ->and(OpenPlayMatch::query()->where('open_play_session_id', $session->id)->count())->toBe(2);
});

test('starting a session queues players that only have legacy check-in columns', function (): void {
    $host = User::factory()->create();
    $session = OpenPlaySession::factory()->ready()->create([
        'host_id' => $host->id,
        'organizer_id' => $host->id,
        'status' => 'ready',
        'play_mode' => 'doubles',
    ]);
    addCourtToSession($session);

    $players = OpenPlayParticipant::factory()->count(8)->checkedIn()->create([
        'open_play_session_id' => $session->id,
    ]);

    OpenPlayParticipant::query()
        ->whereIn('id', $players->pluck('id'))
        ->update([
            'status' => 'checked_in',
            'queue_state' => 'waiting',
            'participant_state' => null,
        ]);

    Sanctum::actingAs($host);

    $this->postJson("/api/v1/open-play/{$session->id}/start")
        ->assertOk()
        ->assertJsonPath('data.queued_players', 8)
        ->assertJsonPath('data.planned_matches', 2);

    expect(OpenPlayMatch::query()->where('open_play_session_id', $session->id)->count())->toBe(2)
        ->and(OpenPlayParticipant::query()
            ->where('open_play_session_id', $session->id)
            ->whereNull('participant_state')
            ->count())->toBe(0);
});

test('checking in during a live session auto-plans the next match', function (): void {
    $host = User::factory()->create();
    $session = OpenPlaySession::factory()->inProgress()->create([
        'host_id' => $host->id,
        'organizer_id' => $host->id,
        'play_mode' => 'doubles',
    ]);

    OpenPlayParticipant::factory()->count(3)->waiting()->create([
        'open_play_session_id' => $session->id,
    ]);

    $late = OpenPlayParticipant::factory()->create([
        'open_play_session_id' => $session->id,
    ]);

    Sanctum::actingAs($host);

    $this->postJson("/api/v1/open-play/{$session->id}/participants/{$late->id}/check-in")
        ->assertOk()
        ->assertJsonPath('data.id', (string) $session->id)
        ->assertJsonStructure(['data' => ['id', 'participants', 'status']]);

    expect(OpenPlayMatch::query()->where('open_play_session_id', $session->id)->count())->toBe(1)
        ->and($late->fresh()->participant_state)->toBe(ParticipantState::Called);
});

test('check-in all checks in every registered player in the session', function (): void {
    $host = User::factory()->create(['organizer_status' => 'approved']);
    $session = OpenPlaySession::factory()->published()->create([
        'host_id' => $host->id,
        'organizer_id' => $host->id,
        'starts_at' => now(),
        'status' => 'check_in_open',
    ]);

    OpenPlayParticipant::factory()->count(3)->create([
        'open_play_session_id' => $session->id,
        'status' => 'registered',
    ]);

    Sanctum::actingAs($host);

    $this->postJson("/api/v1/open-play/{$session->id}/participants/check-in-all")
        ->assertOk()
        ->assertJsonPath('data.id', (string) $session->id);

    expect($session->participants()->where('status', 'checked_in')->count())->toBe(3)
        ->and($session->participants()->where('participant_state', ParticipantState::CheckedIn->value)->count())->toBe(3)
        ->and($session->participants()->whereNull('checked_in_at')->count())->toBe(0);
});

test('check-in all works before the 2 hour window and is idempotent when everyone is checked in', function (): void {
    $host = User::factory()->create(['organizer_status' => 'approved']);
    $session = OpenPlaySession::factory()->published()->create([
        'host_id' => $host->id,
        'organizer_id' => $host->id,
        'starts_at' => now()->addHours(8),
        'ends_at' => now()->addHours(10),
        'status' => 'check_in_open',
    ]);

    $participants = OpenPlayParticipant::factory()->count(2)->create([
        'open_play_session_id' => $session->id,
        'status' => 'registered',
    ]);

    Sanctum::actingAs($host);

    $this->postJson("/api/v1/open-play/{$session->id}/participants/check-in-all")
        ->assertOk();

    expect($session->participants()->where('status', 'checked_in')->count())->toBe(2)
        ->and($session->participants()->where('participant_state', ParticipantState::CheckedIn->value)->count())->toBe(2);

    $this->postJson("/api/v1/open-play/{$session->id}/participants/check-in-all")
        ->assertOk()
        ->assertJsonPath('data.id', (string) $session->id);

    expect($session->participants()->where('status', 'checked_in')->count())->toBe(2);
});

test('completing a match auto-plans the next match on the freed court', function (): void {
    $host = User::factory()->create();
    $session = OpenPlaySession::factory()->inProgress()->create([
        'host_id' => $host->id,
        'organizer_id' => $host->id,
        'play_mode' => 'doubles',
    ]);

    $participants = OpenPlayParticipant::factory()->count(8)->waiting()->create([
        'open_play_session_id' => $session->id,
    ]);

    $first = app(AutoPlanner::class)->plan($session)->first();
    expect($first)->not->toBeNull();

    $firstIds = $first->allPlayerIds();

    app(MatchLifecycleManager::class)->submitQuickResult($first, '11-4', 0, $host->id);
    $result = app(PostMatchProcessor::class)->process($first->fresh(), $host->id);

    $matches = OpenPlayMatch::query()->where('open_play_session_id', $session->id)->get();
    $second = $matches->firstWhere('id', '!=', $first->id);

    expect($result->nextMatchesGenerated)->toBe(1)
        ->and($matches)->toHaveCount(2)
        ->and($second)->not->toBeNull()
        ->and(array_intersect($firstIds, $second->allPlayerIds()))->toBe([])
        ->and(OpenPlayCourtAllocation::query()
            ->where('open_play_session_id', $session->id)
            ->first()
            ->current_match_id)->toBe($second->id);
});

test('opening the live console auto-plans waiting players onto a free court', function (): void {
    $host = User::factory()->create();
    $session = OpenPlaySession::factory()->inProgress()->create([
        'host_id' => $host->id,
        'organizer_id' => $host->id,
        'play_mode' => 'doubles',
    ]);

    OpenPlayParticipant::factory()->count(4)->waiting()->create([
        'open_play_session_id' => $session->id,
    ]);

    Sanctum::actingAs($host);

    $this->getJson("/api/v1/open-play/{$session->id}/dashboard")
        ->assertOk()
        ->assertJsonPath('data.courts.0.status', 'in_play')
        ->assertJsonPath('data.courts.0.current_match.status', 'called');

    expect(OpenPlayMatch::query()->where('open_play_session_id', $session->id)->count())->toBe(1);
});

test('host can add several manual players in one request', function (): void {
    $host = User::factory()->create(['organizer_status' => 'approved']);
    $session = OpenPlaySession::factory()->published()->create([
        'host_id' => $host->id,
        'organizer_id' => $host->id,
        'max_participants' => 10,
        'fee' => 0,
    ]);

    $players = User::factory()->count(3)->create();
    foreach ($players as $player) {
        PlayerProfile::create(['user_id' => $player->id, 'display_name' => $player->name]);
    }

    Sanctum::actingAs($host);

    $this->postJson("/api/v1/open-play/{$session->id}/participants", [
        'player_ids' => $players->pluck('id')->map(fn ($id): string => (string) $id)->all(),
    ])->assertCreated();

    expect($session->participants()->count())->toBe(3)
        ->and($session->participants()->where('status', 'registered')->count())->toBe(3);
});

test('dashboard queue lists waiting and on-court players with detail fields', function (): void {
    $session = OpenPlaySession::factory()->inProgress()->create();
    $waiting = OpenPlayParticipant::factory()->waiting()->create([
        'open_play_session_id' => $session->id,
        'fairness_score' => 0.8,
        'games_played' => 2,
    ]);
    OpenPlayParticipant::factory()->count(3)->waiting()->create([
        'open_play_session_id' => $session->id,
    ]);

    app(AutoPlanner::class)->plan($session);

    $data = app(DashboardView::class)->build($session->fresh());
    $row = collect($data['queue']['participants'])->firstWhere('participant_id', (string) $waiting->id);

    expect($row)->not->toBeNull()
        ->and($row)->toHaveKeys([
            'state',
            'state_label',
            'position',
            'games_played',
            'waiting_minutes',
            'last_played_at',
            'fairness_score',
        ])
        ->and($row['state'])->toBe(ParticipantState::Called->value);
});

test('check-in all is rejected until check-in opens', function (): void {
    $host = User::factory()->create(['organizer_status' => 'approved']);
    $session = OpenPlaySession::factory()->published()->create([
        'host_id' => $host->id,
        'organizer_id' => $host->id,
        'status' => 'published',
    ]);

    OpenPlayParticipant::factory()->count(2)->create([
        'open_play_session_id' => $session->id,
        'status' => 'registered',
    ]);

    Sanctum::actingAs($host);

    $this->postJson("/api/v1/open-play/{$session->id}/participants/check-in-all")
        ->assertStatus(409)
        ->assertJsonPath('message', 'Check-in is not open yet. Open check-in for this session first.');
});
