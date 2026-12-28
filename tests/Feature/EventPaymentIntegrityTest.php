<?php

use App\Models\Club;
use App\Models\ClubMember;
use App\Models\Court;
use App\Models\OpenPlayFeePayment;
use App\Models\OpenPlayParticipant;
use App\Models\OpenPlaySession;
use App\Models\PlayerProfile;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\TenantPaymentMethod;
use App\Models\TenantUser;
use App\Models\Tournament;
use App\Models\TournamentParticipant;
use App\Models\User;
use App\Models\VenueProfile;
use App\Support\Compat\CompetitionView;
use App\Support\Compat\Contract;
use App\Support\Compat\OrganizerLedgerView;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

function paidSession(User $host, array $attributes = []): OpenPlaySession
{
    $venue = Tenant::factory()->create(['status' => 'active']);
    VenueProfile::query()->updateOrCreate(['tenant_id' => $venue->id], ['status' => 'active', 'timezone' => 'Asia/Manila']);
    $court = Court::factory()->create(['tenant_id' => $venue->id, 'is_active' => true]);

    return OpenPlaySession::factory()->create([
        'tenant_id' => $venue->id,
        'court_id' => $court->id,
        'organizer_type' => 'personal',
        'organizer_id' => $host->id,
        'host_id' => $host->id,
        'starts_at' => now()->addDay(),
        'ends_at' => now()->addDay()->addHours(2),
        'registration_deadline' => now()->addDay(),
        'members_only' => false,
        'fee' => 150,
        'member_fee' => 150,
        'court_fee' => 800,
        'status' => 'published',
        ...$attributes,
    ]);
}

function feeOn(OpenPlaySession $session, ?OpenPlayParticipant $participant, string $status, float $amount, string $kind = 'session_fee'): OpenPlayFeePayment
{
    return OpenPlayFeePayment::query()->create([
        'open_play_session_id' => $session->id,
        'open_play_participant_id' => $participant?->id,
        'kind' => $kind,
        'payer_id' => $participant?->user_id,
        'amount' => $amount,
        'method' => 'gcash',
        'status' => $status,
        'received_at' => now(),
    ]);
}

function venueStaff(OpenPlaySession $session, string $staffRole, string $status = 'active'): User
{
    $staff = User::factory()->create(['account_status' => 'active']);
    TenantUser::query()->create([
        'tenant_id' => $session->tenant_id,
        'user_id' => $staff->id,
        'role_id' => Role::query()->firstOrCreate(['name' => 'staff'], ['label' => 'Staff'])->id,
        'staff_role' => $staffRole,
        'status' => $status,
    ]);

    return $staff;
}

test('the venue payment list only shows on the venue own events', function (string $hostType, array $expected): void {
    $host = User::factory()->create(['organizer_status' => 'approved']);
    $session = paidSession($host, ['organizer_type' => $hostType]);
    TenantPaymentMethod::query()->create(['tenant_id' => $session->tenant_id, 'name' => 'Venue GCash', 'type' => 'gcash', 'account_number' => '0917', 'is_active' => true, 'sort_order' => 1]);
    $tournament = Tournament::factory()->create([
        'tenant_id' => $session->tenant_id,
        'venue_id' => $session->tenant_id,
        'organizer_id' => $host->id,
        'host_type' => $hostType,
        'host_id' => $hostType === 'venue' ? $session->tenant_id : $host->id,
        'entry_fee' => 200,
        'max_teams' => 8,
    ]);

    expect(array_column(Contract::openPlaySession($session, null)['payment_channels'], 'name'))->toBe($expected)
        ->and(array_column(CompetitionView::detail($tournament, null)['payment_channels'], 'name'))->toBe($expected);
})->with([
    'venue' => ['venue', ['Venue GCash']],
    'community' => ['community', []],
    'personal' => ['personal', []],
]);

test('the ledger only counts money that was received', function (): void {
    $club = Club::factory()->create(['max_members' => 50]);
    $session = paidSession($club->creator ?? User::factory()->create(), ['organizer_type' => 'community', 'organizer_id' => $club->id]);
    $participant = OpenPlayParticipant::factory()->create(['open_play_session_id' => $session->id]);
    feeOn($session, $participant, 'confirmed', 150);
    feeOn($session, $participant, 'pending', 70);
    feeOn($session, $participant, 'rejected', 30);

    $entries = OrganizerLedgerView::entries('community', $club->id, CarbonImmutable::now()->subDay(), CarbonImmutable::now()->addDay());

    expect(array_column($entries, 'amount'))->toBe(['150.00']);
});

test('recording or confirming the same fee twice keeps one payment', function (): void {
    $host = User::factory()->create(['organizer_status' => 'approved']);
    $session = paidSession($host);
    $cash = OpenPlayParticipant::factory()->create(['open_play_session_id' => $session->id, 'fee_due' => 150]);
    $online = OpenPlayParticipant::factory()->create(['open_play_session_id' => $session->id, 'fee_due' => 150]);
    feeOn($session, $online, 'pending', 150);
    $this->actingAs($host, 'sanctum');
    $payment = ['amount' => '150', 'method' => 'cash'];

    $this->postJson("/api/v1/open-play/{$session->id}/participants/{$cash->id}/payments", $payment)->assertOk();
    $this->postJson("/api/v1/open-play/{$session->id}/participants/{$cash->id}/payments", $payment)->assertConflict();
    $this->postJson("/api/v1/open-play/{$session->id}/participants/{$online->id}/payment/confirm")->assertOk();
    $this->postJson("/api/v1/open-play/{$session->id}/participants/{$online->id}/payment/confirm")->assertConflict();

    expect(OpenPlayFeePayment::query()->where('status', 'confirmed')->count())->toBe(2);
});

test('a refund only draws from confirmed payments', function (): void {
    $host = User::factory()->create(['organizer_status' => 'approved']);
    $session = paidSession($host);
    $participant = OpenPlayParticipant::factory()->create(['open_play_session_id' => $session->id, 'fee_due' => 300]);
    $confirmed = feeOn($session, $participant, 'confirmed', 150);
    $rejected = feeOn($session, $participant, 'rejected', 150);

    $this->actingAs($host, 'sanctum')
        ->postJson("/api/v1/open-play/{$session->id}/participants/{$participant->id}/refund", ['amount' => '150', 'reason' => 'Rain'])
        ->assertOk();

    expect((float) $confirmed->refunds()->sum('amount'))->toBe(150.0)
        ->and($rejected->refunds()->count())->toBe(0);
});

test('only active front desk staff record a court fee, once', function (): void {
    $session = paidSession(User::factory()->create(['organizer_status' => 'approved']));
    $url = "/api/v1/open-play/{$session->id}/court-fee";
    $payment = ['amount' => '800', 'method' => 'cash'];

    $this->actingAs(venueStaff($session, 'scorer'), 'sanctum')->postJson($url, $payment)->assertForbidden();
    $this->actingAs(venueStaff($session, 'frontdesk', 'inactive'), 'sanctum')->postJson($url, $payment)->assertForbidden();
    $this->actingAs(venueStaff($session, 'frontdesk'), 'sanctum')->postJson($url, $payment)->assertOk();
    $this->postJson($url, $payment)->assertConflict();

    expect(OpenPlayFeePayment::query()->sole())->kind->toBe('court_fee')->status->toBe('confirmed');
});

test('a suspended club member cannot register through either address', function (string $action): void {
    $club = Club::factory()->create(['max_members' => 50]);
    $session = paidSession(User::factory()->create(), ['organizer_type' => 'community', 'organizer_id' => $club->id, 'fee' => 0, 'member_fee' => 0]);
    $player = User::factory()->create(['account_status' => 'active']);
    ClubMember::factory()->create(['club_id' => $club->id, 'user_id' => $player->id, 'role' => 'member', 'status' => 'suspended']);

    $this->actingAs($player, 'sanctum')->postJson("/api/v1/open-play/{$session->id}/{$action}")->assertForbidden();

    expect($session->participants()->count())->toBe(0);
})->with(['join', 'register']);

test('a tournament entry is taken once and never past capacity', function (): void {
    $tournament = Tournament::factory()->create([
        'host_type' => 'personal',
        'status' => 'registration',
        'match_type' => 'singles',
        'starts_at' => now()->addWeek(),
        'registration_deadline' => now()->addDays(5),
        'entry_fee' => 0,
        'capacity' => 4,
        'max_teams' => 4,
    ]);
    TournamentParticipant::query()->insert(User::factory()->count(3)->create()->map(fn (User $user): array => [
        'tournament_id' => $tournament->id, 'user_id' => $user->id, 'status' => 'registered', 'created_at' => now(), 'updated_at' => now(),
    ])->all());
    [$fourth, $fifth] = User::factory()->count(2)->create(['account_status' => 'active'])->all();
    PlayerProfile::query()->create(['user_id' => $fourth->id, 'display_name' => 'Fourth']);
    PlayerProfile::query()->create(['user_id' => $fifth->id, 'display_name' => 'Fifth']);
    $url = "/api/v1/tournaments/{$tournament->id}/register";

    $this->actingAs($fourth, 'sanctum')->postJson($url)->assertCreated();
    $this->postJson($url)->assertConflict();
    $this->actingAs($fifth, 'sanctum')->postJson($url)->assertConflict();

    expect($tournament->participants()->count())->toBe(4);
});
