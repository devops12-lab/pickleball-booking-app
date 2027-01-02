<?php

use App\Models\AuditLog;
use App\Models\Booking;
use App\Models\Club;
use App\Models\ClubMember;
use App\Models\ClubMembershipPayment;
use App\Models\Court;
use App\Models\OpenPlayFeePayment;
use App\Models\OpenPlayFeeRefund;
use App\Models\OpenPlayParticipant;
use App\Models\OpenPlaySession;
use App\Models\OrganizerPaymentMethod;
use App\Models\Payment;
use App\Models\PlayerProfile;
use App\Models\Refund;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\TenantUser;
use App\Models\Tournament;
use App\Models\TournamentFeePayment;
use App\Models\TournamentFeeRefund;
use App\Models\TournamentParticipant;
use App\Models\User;
use App\Models\VenueProfile;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Storage::fake('local');
    $this->seed(RolesAndPermissionsSeeder::class);
    $this->venue = Tenant::factory()->create(['status' => 'active']);
    VenueProfile::query()->updateOrCreate(['tenant_id' => $this->venue->id], ['status' => 'active', 'timezone' => 'Asia/Manila']);
    $this->court = Court::factory()->create(['tenant_id' => $this->venue->id, 'is_active' => true]);
    $this->organizer = User::factory()->create(['account_status' => 'active', 'organizer_status' => 'approved']);
    $this->player = User::factory()->create(['account_status' => 'active']);
    PlayerProfile::query()->create(['user_id' => $this->player->id, 'display_name' => 'Pat']);
});

function venueMember(string $role, ?string $staffRole = null): User
{
    $user = User::factory()->create(['account_status' => 'active']);
    TenantUser::query()->create([
        'tenant_id' => test()->venue->id, 'user_id' => $user->id, 'status' => 'active', 'staff_role' => $staffRole,
        'role_id' => Role::query()->where('name', $role)->firstOrFail()->id,
    ]);

    return $user;
}

function feeSession(string $hostType): OpenPlaySession
{
    return OpenPlaySession::factory()->create([
        'tenant_id' => test()->venue->id, 'court_id' => test()->court->id, 'organizer_type' => $hostType,
        'organizer_id' => $hostType === 'venue' ? test()->venue->id : test()->organizer->id,
        'host_id' => test()->organizer->id, 'fee' => 150, 'status' => 'published',
    ]);
}

function feeTournament(string $hostType = 'personal'): Tournament
{
    return Tournament::factory()->create([
        'tenant_id' => test()->venue->id, 'venue_id' => test()->venue->id, 'organizer_id' => test()->organizer->id,
        'host_type' => $hostType, 'host_id' => $hostType === 'venue' ? test()->venue->id : test()->organizer->id,
        'match_type' => 'singles', 'entry_fee' => 200, 'max_teams' => 8, 'capacity' => 8, 'status' => 'registration',
        'starts_at' => now()->addWeek(), 'registration_deadline' => now()->addDays(5),
    ]);
}

function unpaidBooking(array $attributes = []): Booking
{
    return Booking::factory()->create([
        'tenant_id' => test()->venue->id, 'court_id' => test()->court->id, 'user_id' => test()->player->id,
        'status' => 'confirmed', 'total_amount' => 500, ...$attributes,
    ]);
}

function revenue(string $type, int $id): string
{
    $today = now('Asia/Manila')->toDateString();

    return test()->getJson("/api/v1/organizers/{$type}/{$id}/reports/revenue?from={$today}&to={$today}")->assertOk()->json('data.total');
}

test('a booking payment recorded by staff belongs to the venue and shows in the player history', function (): void {
    $desk = venueMember('staff', 'frontdesk');
    $booking = unpaidBooking();

    $this->actingAs($desk, 'sanctum')
        ->postJson("/api/v1/clubs/{$this->venue->id}/bookings/{$booking->id}/payments", ['amount' => '500', 'method' => 'cash'])
        ->assertCreated()
        ->assertJsonPath('data.received_by.id', (string) $desk->id);

    expect(Payment::query()->sole())
        ->tenant_id->toBe($this->venue->id)
        ->payer_id->toBe($this->player->id)
        ->recorded_by->toBe($desk->id);

    $this->getJson('/api/v1/me/payments')->assertOk()->assertJsonCount(0, 'data');
    $this->actingAs($this->player, 'sanctum')->getJson('/api/v1/me/payments')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.kind', 'court_booking')
        ->assertJsonPath('data.0.paid_to', $this->venue->name);
    $this->getJson('/api/v1/players/payment-history')->assertOk()->assertJsonCount(1, 'data');
});

test('club dues show in the member payment history', function (): void {
    $club = Club::factory()->create();
    $member = ClubMember::factory()->create(['club_id' => $club->id, 'user_id' => $this->player->id]);
    ClubMembershipPayment::query()->create([
        'club_id' => $club->id, 'club_member_id' => $member->id, 'payer_id' => $this->player->id,
        'amount' => 300, 'method' => 'cash', 'description' => 'Monthly dues', 'received_by' => User::factory()->create()->id, 'received_at' => now(),
    ]);

    $this->actingAs($this->player, 'sanctum')->getJson('/api/v1/me/payments')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.status', 'paid')
        ->assertJsonPath('data.0.amount', '300.00');
});

test('a booking takes its price once', function (): void {
    $booking = unpaidBooking();
    $this->actingAs(venueMember('staff', 'frontdesk'), 'sanctum');
    $url = "/api/v1/clubs/{$this->venue->id}/bookings/{$booking->id}/payments";

    $this->postJson($url, ['amount' => '200', 'method' => 'cash', 'idempotency_key' => 'form-1'])->assertCreated();
    $this->postJson($url, ['amount' => '200', 'method' => 'cash', 'idempotency_key' => 'form-1'])->assertCreated();
    expect((float) Payment::query()->sum('amount'))->toBe(200.0);

    $this->postJson($url, ['amount' => '301', 'method' => 'cash'])->assertUnprocessable();
    $this->postJson($url, ['amount' => '300', 'method' => 'cash'])->assertCreated();
    $this->postJson($url, ['amount' => '1', 'method' => 'cash'])->assertConflict();
});

test('a cancelled booking takes no payment', function (): void {
    $booking = unpaidBooking(['status' => 'cancelled']);

    $this->actingAs(venueMember('staff', 'frontdesk'), 'sanctum')
        ->postJson("/api/v1/clubs/{$this->venue->id}/bookings/{$booking->id}/payments", ['amount' => '500', 'method' => 'cash'])
        ->assertConflict();
});

test('a repeated booking refund is recorded once', function (): void {
    $booking = unpaidBooking();
    $payment = Payment::query()->create(['tenant_id' => $this->venue->id, 'booking_id' => $booking->id, 'user_id' => $this->player->id, 'payer_id' => $this->player->id, 'amount' => 500, 'payment_method' => 'cash', 'transaction_reference' => 'R-1', 'status' => 'verified']);
    $this->actingAs(venueMember('staff', 'manager'), 'sanctum');
    $body = ['amount' => '100', 'adjustment_type' => 'refund', 'reason' => 'Rain', 'idempotency_key' => 'form-2'];

    $this->postJson("/api/v1/clubs/{$this->venue->id}/bookings/{$booking->id}/payments/{$payment->id}/adjustments", $body)->assertCreated();
    $this->postJson("/api/v1/clubs/{$this->venue->id}/bookings/{$booking->id}/payments/{$payment->id}/adjustments", $body)->assertCreated();

    expect(Refund::query()->count())->toBe(1);
});

test('a session fee belongs to the host and never to the person who recorded it', function (string $hostType): void {
    $session = feeSession($hostType);
    $participant = OpenPlayParticipant::factory()->create(['open_play_session_id' => $session->id, 'user_id' => $this->player->id, 'fee_due' => 150]);
    $collector = $hostType === 'venue' ? venueMember('staff', 'frontdesk') : $this->organizer;

    $this->actingAs($collector, 'sanctum')
        ->postJson("/api/v1/open-play/{$session->id}/participants/{$participant->id}/payments", ['amount' => '150', 'method' => 'cash'])
        ->assertOk();

    expect(OpenPlayFeePayment::query()->sole())
        ->beneficiary_type->toBe($hostType)
        ->beneficiary_id->toBe($session->organizer_id)
        ->received_by->toBe($collector->id)
        ->and(AuditLog::query()->where('action', 'open_play.fee.recorded')->count())->toBe(1);

    $this->actingAs(venueMember('owner'), 'sanctum');
    expect(revenue('venue', $this->venue->id))->toBe($hostType === 'venue' ? '150.00' : '0.00');
})->with(['venue', 'personal']);

test('the host cannot change once players paid', function (): void {
    $session = feeSession('personal');
    $participant = OpenPlayParticipant::factory()->create(['open_play_session_id' => $session->id, 'fee_due' => 150]);
    OpenPlayFeePayment::query()->create(['open_play_session_id' => $session->id, 'open_play_participant_id' => $participant->id, 'kind' => 'session_fee', 'amount' => 150, 'method' => 'cash', 'status' => 'confirmed', 'received_at' => now()]);
    $session->courts()->sync([$this->court->id]);
    $owner = venueMember('owner');
    $session->update(['host_id' => $owner->id]);

    $this->actingAs($owner, 'sanctum')
        ->patchJson("/api/v1/open-play/{$session->id}", ['organizer_type' => 'venue', 'organizer_id' => $this->venue->id])
        ->assertUnprocessable()
        ->assertJsonStructure(['errors' => ['organizer_id']]);
});

test('venue staff handle session money only within their job', function (?string $staffRole, int $record, int $refund): void {
    $session = feeSession('venue');
    $participant = OpenPlayParticipant::factory()->create(['open_play_session_id' => $session->id, 'fee_due' => 150]);
    $url = "/api/v1/open-play/{$session->id}/participants/{$participant->id}";
    OpenPlayFeePayment::query()->create(['open_play_session_id' => $session->id, 'open_play_participant_id' => $participant->id, 'kind' => 'session_fee', 'amount' => 50, 'method' => 'cash', 'status' => 'confirmed', 'received_at' => now()]);

    $this->actingAs(venueMember('staff', $staffRole), 'sanctum');
    $this->postJson("{$url}/payments", ['amount' => '50', 'method' => 'cash'])->assertStatus($record);
    $this->postJson("{$url}/refund", ['amount' => '10', 'reason' => 'Rain'])->assertStatus($refund);
})->with([
    'manager' => ['manager', 200, 200],
    'front desk' => ['frontdesk', 200, 403],
    'scorer' => ['scorer', 403, 403],
]);

test('a scorer runs the session without seeing receipts', function (): void {
    $session = feeSession('venue');
    $participant = OpenPlayParticipant::factory()->create(['open_play_session_id' => $session->id, 'fee_due' => 150]);
    OpenPlayFeePayment::query()->create(['open_play_session_id' => $session->id, 'open_play_participant_id' => $participant->id, 'kind' => 'session_fee', 'amount' => 150, 'method' => 'gcash', 'status' => 'pending', 'reference_number' => 'GC-77', 'receipt_url' => 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==', 'received_at' => now()]);

    $this->actingAs(venueMember('staff', 'scorer'), 'sanctum')->getJson("/api/v1/open-play/{$session->id}")
        ->assertOk()
        ->assertJsonPath('data.can_manage', true)
        ->assertJsonPath('data.can_handle_payments', false)
        ->assertJsonPath('data.participants.0.receipt_url', null)
        ->assertJsonPath('data.participants.0.payment_reference', null);
});

test('a repeated partial fee or refund is recorded once', function (): void {
    $session = feeSession('personal');
    $participant = OpenPlayParticipant::factory()->create(['open_play_session_id' => $session->id, 'fee_due' => 150]);
    $url = "/api/v1/open-play/{$session->id}/participants/{$participant->id}";
    $this->actingAs($this->organizer, 'sanctum');

    foreach ([1, 2] as $try) {
        $this->postJson("{$url}/payments", ['amount' => '50', 'method' => 'cash', 'idempotency_key' => 'pay'])->assertOk();
        $this->postJson("{$url}/refund", ['amount' => '10', 'reason' => 'Rain', 'idempotency_key' => 'back'])->assertOk();
    }

    expect(OpenPlayFeePayment::query()->count())->toBe(1)
        ->and(OpenPlayFeeRefund::query()->count())->toBe(1);
});

test('each host sees only their own money', function (): void {
    $other = User::factory()->create(['account_status' => 'active', 'organizer_status' => 'approved']);
    $owner = venueMember('owner');

    $this->actingAs($other, 'sanctum')->getJson("/api/v1/organizers/personal/{$this->organizer->id}/payments")->assertForbidden();
    $this->getJson("/api/v1/organizers/venue/{$this->venue->id}/payments")->assertForbidden();
    $this->actingAs($owner, 'sanctum')->getJson("/api/v1/organizers/personal/{$this->organizer->id}/reports/revenue")->assertForbidden();
    $this->actingAs(venueMember('staff', 'frontdesk'), 'sanctum')->getJson("/api/v1/organizers/venue/{$this->venue->id}/payments")->assertForbidden();
    $this->actingAs(venueMember('staff', 'manager'), 'sanctum')->getJson("/api/v1/organizers/venue/{$this->venue->id}/payments")->assertOk();
    $this->actingAs($this->organizer, 'sanctum')->getJson("/api/v1/organizers/personal/{$this->organizer->id}/payments")->assertOk();
});

test('a platform admin can read a host ledger', function (): void {
    Tenant::factory()->create(['slug' => 'platform-admin']);

    $this->actingAs(createSysadmin(), 'sanctum')
        ->getJson("/api/v1/organizers/personal/{$this->organizer->id}/payments")
        ->assertOk();
});

test('a tournament entry fee goes to the organizer, from receipt to refund', function (): void {
    $tournament = feeTournament();
    $this->organizer->load('tenantUsers');
    OrganizerPaymentMethod::query()->create(['user_id' => $this->organizer->id, 'name' => 'My GCash', 'type' => 'gcash', 'account_name' => 'Org', 'account_number' => '0917', 'is_active' => true, 'sort_order' => 1]);
    $entry = ['payment_method' => 'gcash', 'reference' => 'GC-1001', 'receipt' => 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg=='];
    $this->actingAs($this->player, 'sanctum')->postJson("/api/v1/tournaments/{$tournament->slug}/register", $entry)->assertCreated();
    $participant = TournamentParticipant::query()->sole();

    // The receipt opens for the player and the organizer, and for nobody else.
    $receipt = "/api/v1/tournaments/{$tournament->id}/entries/{$participant->id}/receipt";
    $this->get($receipt)->assertOk();
    $this->actingAs(venueMember('owner'), 'sanctum')->getJson($receipt)->assertNotFound();
    $this->actingAs($this->organizer, 'sanctum')->get($receipt)->assertOk();
    expect(revenue('personal', $this->organizer->id))->toBe('0.00');
    $this->getJson("/api/v1/tournaments/{$tournament->slug}/payments")->assertOk()
        ->assertJsonPath('data.summary.pending', '200.00')
        ->assertJsonPath('data.entries.0.status', 'pending');

    $this->postJson("/api/v1/tournaments/{$tournament->slug}/entries/{$participant->id}/payment/confirm")->assertOk();
    expect(revenue('personal', $this->organizer->id))->toBe('200.00');

    $this->postJson("/api/v1/tournaments/{$tournament->slug}/entries/{$participant->id}/refund", ['amount' => '50', 'reason' => 'Late start'])
        ->assertOk()
        ->assertJsonPath('data.entries.0.paid', '150.00')
        ->assertJsonPath('data.entries.0.history.1.type', 'refund');
    expect(revenue('personal', $this->organizer->id))->toBe('150.00');

    $this->deleteJson("/api/v1/tournaments/{$tournament->slug}")->assertConflict();
    $this->actingAs(venueMember('owner'), 'sanctum')->getJson("/api/v1/tournaments/{$tournament->slug}/payments")->assertForbidden();
    expect(revenue('venue', $this->venue->id))->toBe('0.00');
});

test('cash entry fees are recorded once and keep the fee the player agreed to', function (): void {
    $tournament = feeTournament('venue');
    $this->actingAs($this->player, 'sanctum')->postJson("/api/v1/tournaments/{$tournament->slug}/register", ['payment_method' => 'cash'])->assertCreated();
    $participant = TournamentParticipant::query()->sole();
    $tournament->update(['entry_fee' => 900]);
    $url = "/api/v1/tournaments/{$tournament->slug}/entries/{$participant->id}/payments";

    $this->actingAs(venueMember('staff', 'scorer'), 'sanctum')->postJson($url, ['amount' => '200', 'method' => 'cash'])->assertForbidden();
    $this->actingAs(venueMember('staff', 'frontdesk'), 'sanctum')->postJson($url, ['amount' => '200', 'method' => 'cash'])
        ->assertOk()
        ->assertJsonPath('data.entries.0.status', 'paid')
        ->assertJsonPath('data.can_refund', false);
    $this->postJson($url, ['amount' => '200', 'method' => 'cash'])->assertConflict();

    expect(TournamentFeePayment::query()->sole())
        ->beneficiary_type->toBe('venue')
        ->beneficiary_id->toBe($this->venue->id)
        ->payer_id->toBe($this->player->id)
        ->and($participant->fresh()->payment_status)->toBe('paid')
        ->and(TournamentFeeRefund::query()->count())->toBe(0);
});

test('a player who withdrew can still be refunded', function (): void {
    $tournament = feeTournament();
    $entry = TournamentParticipant::query()->create(['tournament_id' => $tournament->id, 'user_id' => $this->player->id, 'status' => 'withdrawn', 'fee_due' => 200, 'payment_method' => 'gcash', 'payment_status' => 'pending']);
    TournamentFeePayment::query()->create(['tournament_id' => $tournament->id, 'tournament_participant_id' => $entry->id, 'payer_id' => $this->player->id, 'amount' => 200, 'method' => 'gcash', 'status' => 'pending', 'received_at' => now()]);
    $url = "/api/v1/tournaments/{$tournament->slug}/entries/{$entry->id}";

    $this->actingAs($this->organizer, 'sanctum')->postJson("{$url}/payment/confirm")->assertOk();
    expect($entry->fresh()->status)->toBe('withdrawn');
    $this->postJson("{$url}/refund", ['amount' => '200', 'reason' => 'Withdrew'])->assertOk()->assertJsonPath('data.entries.0.status', 'refunded');
});

test('one transfer reference pays one fee', function (): void {
    OrganizerPaymentMethod::query()->create(['user_id' => $this->organizer->id, 'name' => 'My GCash', 'type' => 'gcash', 'account_name' => 'Org', 'account_number' => '0917', 'is_active' => true, 'sort_order' => 1]);
    $session = feeSession('personal');
    OpenPlayFeePayment::query()->create(['open_play_session_id' => $session->id, 'kind' => 'session_fee', 'amount' => 150, 'method' => 'gcash', 'status' => 'confirmed', 'reference_number' => 'GC-9', 'received_at' => now()]);

    $this->actingAs($this->player, 'sanctum')
        ->postJson('/api/v1/tournaments/'.feeTournament()->slug.'/register', ['payment_method' => 'gcash', 'reference' => 'GC-9', 'receipt' => 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg=='])
        ->assertUnprocessable()
        ->assertJsonStructure(['errors' => ['reference']]);
});
