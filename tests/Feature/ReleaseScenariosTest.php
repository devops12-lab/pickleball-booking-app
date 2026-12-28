<?php

use App\Models\AppNotification;
use App\Models\Booking;
use App\Models\Court;
use App\Models\OpenPlayFeePayment;
use App\Models\OpenPlayParticipant;
use App\Models\OpenPlaySession;
use App\Models\Payment;
use App\Models\PlayerProfile;
use App\Models\PlayerStatistic;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\TenantUser;
use App\Models\UmpireAssignment;
use App\Models\User;
use App\Models\VenueProfile;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;

uses(RefreshDatabase::class);

/** Whole journeys from the release checklist, through the API only. */
beforeEach(function (): void {
    $this->travelTo(Carbon::parse('2026-12-01 08:00:00', 'Asia/Manila'));
    $this->seed(RolesAndPermissionsSeeder::class);
    $this->venue = Tenant::factory()->create(['status' => 'active']);
    VenueProfile::query()->updateOrCreate(['tenant_id' => $this->venue->id], ['status' => 'active', 'timezone' => 'Asia/Manila', 'latitude' => 14.5, 'longitude' => 121.0]);
    $this->court = Court::factory()->create(['tenant_id' => $this->venue->id, 'is_active' => true, 'hourly_rate' => 500]);
    $this->organizer = User::factory()->create(['account_status' => 'active', 'organizer_status' => 'approved', 'email_verified_at' => now()]);
});

test('an umpire keeps the court from one match to the next, and hears about each match', function (): void {
    $umpire = User::factory()->create(['account_status' => 'active']);
    PlayerProfile::query()->create(['user_id' => $umpire->id, 'display_name' => 'Uma', 'skill_level' => 'intermediate']);
    $session = OpenPlaySession::factory()->inProgress()->create([
        'organizer_type' => 'personal', 'organizer_id' => $this->organizer->id, 'host_id' => $this->organizer->id,
        'court_id' => $this->court->id, 'play_mode' => 'singles', 'automation_mode' => 'manual',
        'starts_at' => now()->subHour(), 'ends_at' => now()->addHours(3),
    ]);
    $session->courts()->sync([$this->court->id]);
    $url = "/api/v1/open-play/{$session->id}";

    $this->actingAs($this->organizer, 'sanctum')
        ->patchJson("{$url}/courts/{$this->court->id}/scorer", ['scoring_mode' => 'live_scorer', 'scorer_user_id' => $umpire->id])
        ->assertOk();

    foreach ([1, 2] as $number) {
        [$first, $second] = OpenPlayParticipant::factory()->count(2)->checkedIn()->create([
            'open_play_session_id' => $session->id, 'participant_state' => 'reserved',
        ]);
        $match = $session->matches()->create(['team_a' => [$first->id], 'team_b' => [$second->id], 'match_number' => $number, 'round_number' => 1, 'status' => 'generated']);

        $this->actingAs($this->organizer, 'sanctum')
            ->postJson("{$url}/matches/{$match->id}/assign-court", ['court_id' => $this->court->id])
            ->assertOk();
        $notices = AppNotification::query()->where('user_id', $umpire->id)->where('type', 'umpire_match_ready')->pluck('body');
        expect($notices)->toHaveCount($number)
            ->and($notices->filter(fn (string $body): bool => str_contains($body, "Match 00{$number}")))->toHaveCount(1);

        $gameId = $this->postJson("{$url}/matches/{$match->id}/start")->assertOk()->json('data.game_match_id');
        $this->actingAs($umpire, 'sanctum')
            ->postJson("/api/v1/matches/{$gameId}/submit-result", ['winner' => 0, 'score' => '11-5'])
            ->assertOk();
        $this->actingAs($this->organizer, 'sanctum')
            ->postJson("{$url}/matches/{$match->id}/complete", ['team_a_score' => 11, 'team_b_score' => 5])
            ->assertOk();

        expect($match->fresh())->status->value->toBe('completed')->score->toBe('11-5')->scorer_user_id->toBe($umpire->id)
            ->and((int) PlayerStatistic::query()->where('user_id', $first->user_id)->value('matches_played'))->toBe(1)
            ->and(UmpireAssignment::query()->sole()->status)->toBe(UmpireAssignment::STATUS_ACTIVE);
    }

    $this->postJson("{$url}/complete")->assertOk();
    expect(UmpireAssignment::query()->sole()->status)->toBe(UmpireAssignment::STATUS_ENDED);
});

test('an organizer books a court, hosts on it and collects fees, and each side sees only its own money', function (): void {
    $member = function (string $role, ?string $staffRole = null): User {
        $user = User::factory()->create(['account_status' => 'active']);
        TenantUser::query()->create([
            'tenant_id' => $this->venue->id, 'user_id' => $user->id, 'status' => 'active', 'staff_role' => $staffRole,
            'role_id' => Role::query()->where('name', $role)->firstOrFail()->id,
        ]);

        return $user;
    };
    $owner = $member('owner');
    $session = [
        'organizer_type' => 'personal', 'organizer_id' => $this->organizer->id, 'venue_id' => $this->venue->id,
        'title' => 'Friday dinks', 'court_ids' => [$this->court->id], 'capacity' => 8, 'fee' => '150', 'member_fee' => '150',
        'starts_at' => '2026-12-04T10:00:00+08:00', 'ends_at' => '2026-12-04T12:00:00+08:00',
    ];

    $this->actingAs($this->organizer, 'sanctum')->postJson('/api/v1/open-play', $session)
        ->assertCreated()
        ->assertJsonPath('data.status', 'pending_approval');
    // This host books the courts instead of waiting for the venue.
    OpenPlaySession::query()->sole()->delete();

    $booking = Booking::factory()->create([
        'tenant_id' => $this->venue->id, 'court_id' => $this->court->id, 'user_id' => $this->organizer->id,
        'status' => 'confirmed', 'total_amount' => 1000,
        'starts_at' => Carbon::parse('2026-12-04 10:00', 'Asia/Manila')->utc(),
        'ends_at' => Carbon::parse('2026-12-04 12:00', 'Asia/Manila')->utc(),
    ]);
    $this->actingAs($member('staff', 'frontdesk'), 'sanctum')
        ->postJson("/api/v1/clubs/{$this->venue->id}/bookings/{$booking->id}/payments", ['amount' => '1000', 'method' => 'cash'])
        ->assertCreated();

    $this->actingAs($this->organizer, 'sanctum')->postJson('/api/v1/open-play', $session)->assertCreated();
    $created = OpenPlaySession::query()->sole();
    $participant = OpenPlayParticipant::factory()->create(['open_play_session_id' => $created->id, 'fee_due' => 150]);
    $this->postJson("/api/v1/open-play/{$created->id}/participants/{$participant->id}/payments", ['amount' => '150', 'method' => 'cash'])
        ->assertSuccessful();

    expect(Payment::query()->sole())->tenant_id->toBe($this->venue->id)->payer_id->toBe($this->organizer->id)
        ->and(OpenPlayFeePayment::query()->sole())
        ->beneficiary_id->toBe($this->organizer->id)
        ->payer_id->toBe($participant->user_id);

    $total = fn (User $viewer, string $type, int $id) => $this->actingAs($viewer, 'sanctum')
        ->getJson("/api/v1/organizers/{$type}/{$id}/reports/revenue?from=2026-12-01&to=2026-12-01");
    $total($this->organizer, 'personal', $this->organizer->id)->assertOk()->assertJsonPath('data.total', '150.00');
    $total($owner, 'venue', $this->venue->id)->assertOk()->assertJsonPath('data.total', '1000.00');
    $total($this->organizer, 'venue', $this->venue->id)->assertForbidden();
    $total($owner, 'personal', $this->organizer->id)->assertForbidden();
});

test('MySQL reads show what was saved while a request waited for its turn', function (): void {
    // With MySQL's default level, a host and an umpire scoring at the same
    // moment miscount the players' wins. SQLite cannot reproduce that here.
    expect(config('database.connections.mysql.isolation_level'))->toBe('READ COMMITTED');
});
