<?php

use App\Models\AppNotification;
use App\Models\Court;
use App\Models\CourtOperatingHour;
use App\Models\Facility;
use App\Models\OpenPlayFeePayment;
use App\Models\OpenPlayParticipant;
use App\Models\OpenPlaySession;
use App\Models\PlayerProfile;
use App\Models\Tenant;
use App\Models\TenantPaymentMethod;
use App\Models\TournamentParticipant;
use App\Models\User;
use App\Models\VenueProfile;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

const REGISTRATION_RECEIPT = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==';
const SECOND_RECEIPT = 'data:image/webp;base64,UklGRiIAAABXRUJQVlA4IBYAAAAwAQCdASoBAAEAAUAmJaQAA3AA/vuUAAA=';

/**
 * Organizers keep their own checkout list for the sessions and tournaments
 * they host, and take cash only while it is empty.
 */
beforeEach(function (): void {
    Storage::fake('local');

    $this->venue = Tenant::create([
        'name' => 'Open Court Manila',
        'slug' => 'open-court-manila',
        'business_email' => 'hello@opencourt.test',
        'status' => 'active',
    ]);

    VenueProfile::create([
        'tenant_id' => $this->venue->id,
        'address' => '1 Court Street',
        'city' => 'Manila',
        'province' => 'Metro Manila',
        'latitude' => 14.6,
        'longitude' => 121.0,
        'timezone' => 'Asia/Manila',
        'status' => 'active',
        'settings' => ['allow_player_open_play' => true],
    ]);

    $facility = Facility::create([
        'tenant_id' => $this->venue->id,
        'name' => 'Open Court Arena',
        'slug' => 'open-court-arena',
        'address' => '1 Court Street',
        'city' => 'Manila',
        'is_active' => true,
    ]);

    $this->court = Court::create([
        'tenant_id' => $this->venue->id,
        'facility_id' => $facility->id,
        'name' => 'Court 1',
        'hourly_rate' => 400,
        'is_active' => true,
    ]);

    foreach (range(0, 6) as $weekday) {
        CourtOperatingHour::create([
            'court_id' => $this->court->id,
            'day_of_week' => $weekday,
            'open_time' => '00:00:00',
            'close_time' => '23:59:00',
            'is_closed' => false,
        ]);
    }

    $this->organizer = User::create([
        'name' => 'Solo Organizer',
        'email' => 'solo@organizer.test',
        'password' => Hash::make('Password123!'),
        'account_status' => 'active',
        'organizer_status' => 'approved',
    ]);

    $this->player = User::create([
        'name' => 'Playing Pete',
        'email' => 'pete@player.test',
        'password' => Hash::make('Password123!'),
        'account_status' => 'active',
        'email_verified_at' => now(),
    ]);

    PlayerProfile::create(['user_id' => $this->player->id, 'display_name' => 'Playing Pete']);
});

/** @param array<string, mixed> $overrides */
function hostedSession(object $test, array $overrides = []): array
{
    $starts = Carbon::now('Asia/Manila')->addDays(2)->setTime(18, 0);
    bookCourt($test->organizer, $test->court, $starts, $starts->copy()->addHours(2), ['total_amount' => 0]);

    $response = $test->actingAs($test->organizer)
        ->postJson('/api/v1/open-play', [
            'organizer_type' => 'personal',
            'organizer_id' => (string) $test->organizer->id,
            'venue_id' => (string) $test->venue->id,
            'court_ids' => [(string) $test->court->id],
            'title' => 'Friday Night Dinks',
            'description' => 'Casual games for everyone.',
            'session_type' => 'open_play',
            'skill_level' => 'all',
            'starts_at' => $starts->toIso8601String(),
            'ends_at' => $starts->copy()->addHours(2)->toIso8601String(),
            'registration_deadline' => $starts->toIso8601String(),
            'capacity' => 12,
            'fee' => '150',
            'member_fee' => '150',
            'members_only' => false,
            ...$overrides,
        ])
        ->assertCreated();

    return $response->json('data');
}

test('an organizer manages their own payment methods', function (): void {
    $this->actingAs($this->organizer)
        ->postJson('/api/v1/organizer/payment-methods', [
            'name' => 'GCash — Solo',
            'type' => 'gcash',
            'account_name' => 'Solo Organizer',
            'account_number' => '09171234567',
            'is_active' => true,
        ])
        ->assertCreated()
        ->assertJsonPath('data.type', 'gcash')
        ->assertJsonPath('data.account_number', '09171234567');

    $this->actingAs($this->organizer)
        ->getJson('/api/v1/organizer/payment-methods')
        ->assertOk()
        ->assertJsonCount(1, 'data');

    $other = User::create([
        'name' => 'Other Organizer',
        'email' => 'other@organizer.test',
        'password' => Hash::make('Password123!'),
        'account_status' => 'active',
        'organizer_status' => 'approved',
    ]);

    $method = $this->organizer->organizerPaymentMethods()->firstOrFail();

    $this->actingAs($other)
        ->patchJson("/api/v1/organizer/payment-methods/{$method->id}", ['name' => 'Mine now'])
        ->assertNotFound();
});

test('a hosted session shows the organizer channels and accepts them on join', function (): void {
    $this->actingAs($this->organizer)
        ->postJson('/api/v1/organizer/payment-methods', [
            'name' => 'GCash — Solo',
            'type' => 'gcash',
            'account_name' => 'Solo Organizer',
            'account_number' => '09171234567',
            'is_active' => true,
        ])
        ->assertCreated();

    // The venue has its own channel; the organizer's list wins for their session.
    TenantPaymentMethod::create([
        'tenant_id' => $this->venue->id,
        'name' => 'Venue Maya',
        'type' => 'maya',
        'account_number' => '09189999999',
        'is_active' => true,
        'sort_order' => 1,
    ]);

    $session = hostedSession($this);

    $detail = $this->getJson("/api/v1/open-play/{$session['id']}")->assertOk();

    expect($detail->json('data.payment_channels'))->toHaveCount(1)
        ->and($detail->json('data.payment_channels.0.name'))->toBe('GCash — Solo')
        ->and($detail->json('data.payment_channels.0.type'))->toBe('gcash');

    // The venue's Maya channel is not accepted on this session.
    $this->actingAs($this->player)
        ->postJson("/api/v1/open-play/{$session['id']}/join", [
            'payment_method' => 'maya',
            'reference' => 'MAYA1234',
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('payment_method');

    $this->actingAs($this->player)
        ->postJson("/api/v1/open-play/{$session['id']}/join", [
            'payment_method' => 'gcash',
            'reference' => 'GCASH1234',
            'receipt' => REGISTRATION_RECEIPT,
        ])
        ->assertCreated()
        ->assertJsonPath('data.my_registration.fee_status', 'pending');

    // The join path must fill the state column too, not only the legacy status.
    expect(OpenPlayParticipant::query()
        ->where('open_play_session_id', $session['id'])
        ->where('user_id', $this->player->id)
        ->first()?->participant_state?->value)->toBe('registered');
});

/** @param array<string, mixed> $overrides */
function hostedTournament(object $test, array $overrides = []): array
{
    $starts = Carbon::now('Asia/Manila')->addDays(7)->setTime(8, 0);
    $closes = $starts->copy()->subDay();
    bookCourt($test->organizer, $test->court, $starts, $starts->copy()->addHours(8), ['total_amount' => 0]);

    return $test->actingAs($test->organizer)
        ->postJson('/api/v1/tournaments', [
            'host' => ['type' => 'personal', 'id' => (string) $test->organizer->id],
            'name' => 'Solo Open Singles',
            'description' => 'One day of singles.',
            'match_type' => 'singles',
            'format' => 'single_elimination',
            'game' => ['target' => 11, 'win_by' => 2, 'best_of' => 1, 'scoring' => 'side_out'],
            'venue_id' => (string) $test->venue->id,
            'court_ids' => [(string) $test->court->id],
            'starts_at' => $starts->toIso8601String(),
            'registration_closes_at' => $closes->toIso8601String(),
            'capacity' => 8,
            'entry_fee' => '200',
            'pools' => null,
            ...$overrides,
        ])
        ->assertCreated()
        ->json('data');
}

test('a player pays a session fee into the organizer channel and the organizer confirms it', function (): void {
    $this->actingAs($this->organizer)
        ->postJson('/api/v1/organizer/payment-methods', [
            'name' => 'GCash — Solo',
            'type' => 'gcash',
            'account_name' => 'Solo Organizer',
            'account_number' => '09171234567',
            'is_active' => true,
        ])
        ->assertCreated();

    $session = hostedSession($this);

    $joined = $this->actingAs($this->player)
        ->postJson("/api/v1/open-play/{$session['id']}/join", [
            'payment_method' => 'gcash',
            'reference' => 'GCASH-SESSION-1',
            'receipt' => REGISTRATION_RECEIPT,
        ])
        ->assertCreated()
        ->assertJsonPath('data.my_registration.fee_status', 'pending');

    $participantId = $joined->json('data.my_registration.id');

    $payment = OpenPlayFeePayment::query()
        ->where('open_play_participant_id', $participantId)
        ->where('kind', 'session_fee')
        ->firstOrFail();

    expect($payment->method)->toBe('gcash')
        ->and($payment->status)->toBe('pending')
        ->and($payment->reference_number)->toBe('GCASH-SESSION-1')
        // The picture is a private file, never part of the row.
        ->and($payment->receipt_url)->toBeNull()
        ->and(Storage::disk('local')->exists($payment->receipt_path))->toBeTrue();

    $this->actingAs($this->organizer)
        ->postJson("/api/v1/open-play/{$session['id']}/participants/{$participantId}/payment/confirm")
        ->assertOk()
        ->assertJsonPath('message', 'Payment confirmed. The spot is theirs.');

    expect($payment->fresh()->status)->toBe('confirmed')
        ->and((int) $payment->fresh()->received_by)->toBe((int) $this->organizer->id);

    $this->actingAs($this->player)
        ->getJson("/api/v1/open-play/{$session['id']}")
        ->assertOk()
        ->assertJsonPath('data.my_registration.fee_status', 'paid');
});

test('a returning player replaces an unanswered pending payment with the new receipt', function (): void {
    $this->actingAs($this->organizer)
        ->postJson('/api/v1/organizer/payment-methods', [
            'name' => 'GCash — Solo',
            'type' => 'gcash',
            'account_name' => 'Solo Organizer',
            'account_number' => '09171234567',
            'is_active' => true,
        ])
        ->assertCreated();

    $session = hostedSession($this);

    $joined = $this->actingAs($this->player)
        ->postJson("/api/v1/open-play/{$session['id']}/join", [
            'payment_method' => 'gcash',
            'reference' => 'GCASH-SESSION-OLD',
            'receipt' => REGISTRATION_RECEIPT,
        ])
        ->assertCreated();

    $participantId = $joined->json('data.my_registration.id');

    $this->actingAs($this->player)
        ->postJson("/api/v1/open-play/{$session['id']}/leave")
        ->assertOk();

    $this->actingAs($this->player)
        ->postJson("/api/v1/open-play/{$session['id']}/join", [
            'payment_method' => 'gcash',
            'reference' => 'GCASH-SESSION-NEW',
            'receipt' => SECOND_RECEIPT,
        ])
        ->assertCreated()
        ->assertJsonPath('data.my_registration.fee_status', 'pending');

    $payments = OpenPlayFeePayment::query()
        ->where('open_play_participant_id', $participantId)
        ->where('kind', 'session_fee')
        ->get();

    expect($payments)->toHaveCount(1)
        ->and($payments->first()->reference_number)->toBe('GCASH-SESSION-NEW')
        // Only the newer picture is kept.
        ->and(Storage::disk('local')->allFiles('receipts'))->toBe([$payments->first()->receipt_path]);
});

test('a player pays a tournament entry into the organizer channel and the organizer confirms it', function (): void {
    $this->actingAs($this->organizer)
        ->postJson('/api/v1/organizer/payment-methods', [
            'name' => 'GCash — Solo',
            'type' => 'gcash',
            'account_name' => 'Solo Organizer',
            'account_number' => '09171234567',
            'is_active' => true,
        ])
        ->assertCreated();

    $tournament = hostedTournament($this);

    $registered = $this->actingAs($this->player)
        ->postJson("/api/v1/tournaments/{$tournament['id']}/register", [
            'payment_method' => 'gcash',
            'reference' => 'GCASH-ENTRY-1',
            'receipt' => REGISTRATION_RECEIPT,
        ])
        ->assertCreated()
        ->assertJsonPath('message', 'Registered. Your entry is held until the organizer confirms your payment.');

    $entry = TournamentParticipant::query()
        ->where('tournament_id', $tournament['id'])
        ->where('user_id', $this->player->id)
        ->firstOrFail();

    expect($entry->status)->toBe('pending_payment')
        ->and($entry->payment_status)->toBe('pending')
        ->and($entry->payment_method)->toBe('gcash')
        ->and($entry->payment_reference)->toBe('GCASH-ENTRY-1')
        ->and($entry->payment_receipt_url)->toBeNull()
        ->and(Storage::disk('local')->exists($entry->payment_receipt_path))->toBeTrue()
        ->and($registered->json('data.entries.0.status'))->toBe('pending_payment')
        // Only the organizer sees the screenshot.
        ->and($registered->json('data.entries.0.receipt_url'))->toBeNull();

    $this->actingAs($this->organizer)
        ->getJson("/api/v1/tournaments/{$tournament['id']}")
        ->assertOk()
        ->assertJsonPath('data.entries.0.receipt_url', "/tournaments/{$tournament['id']}/entries/{$entry->id}/receipt")
        ->assertJsonPath('data.entries.0.payment_reference', 'GCASH-ENTRY-1');

    $this->actingAs($this->organizer)
        ->postJson("/api/v1/tournaments/{$tournament['id']}/entries/{$entry->id}/payment/confirm")
        ->assertOk()
        ->assertJsonPath('message', 'Payment confirmed. The entry is in the draw.');

    expect($entry->fresh()->status)->toBe('registered')
        ->and($entry->fresh()->payment_status)->toBe('paid');

    $this->actingAs($this->player)
        ->getJson("/api/v1/tournaments/{$tournament['id']}")
        ->assertOk()
        ->assertJsonPath('data.entries.0.payment_status', 'paid');
});

test('a receipt payment lands in the host inbox, not just the entries list', function (): void {
    $this->actingAs($this->organizer)
        ->postJson('/api/v1/organizer/payment-methods', [
            'name' => 'GCash — Solo',
            'type' => 'gcash',
            'account_name' => 'Solo Organizer',
            'account_number' => '09171234567',
            'is_active' => true,
        ])
        ->assertCreated();

    $session = hostedSession($this);

    $this->actingAs($this->player)
        ->postJson("/api/v1/open-play/{$session['id']}/join", [
            'payment_method' => 'gcash',
            'reference' => 'GCASH-INBOX-1',
            'receipt' => REGISTRATION_RECEIPT,
        ])
        ->assertCreated();

    $alert = AppNotification::query()
        ->where('user_id', $this->organizer->id)
        ->where('type', 'open_play_payment_received')
        ->firstOrFail();

    expect($alert->category)->toBe('clubs')
        ->and($alert->link)->toBe(OpenPlaySession::findByAddress($session['id'])->publicPath())
        ->and($alert->title)->toContain('Friday Night Dinks')
        ->and($alert->body)->toContain('Playing Pete')
        ->and($alert->body)->toContain('GCash')
        ->and($alert->body)->toContain('GCASH-INBOX-1');

    // Only the host hears about it; the player who paid gets no alert of their own.
    expect(AppNotification::query()->where('user_id', $this->player->id)->count())->toBe(0);

    $tournament = hostedTournament($this);

    $this->actingAs($this->player)
        ->postJson("/api/v1/tournaments/{$tournament['id']}/register", [
            'payment_method' => 'gcash',
            'reference' => 'GCASH-INBOX-2',
            'receipt' => REGISTRATION_RECEIPT,
        ])
        ->assertCreated();

    $alert = AppNotification::query()
        ->where('user_id', $this->organizer->id)
        ->where('type', 'tournament_payment_received')
        ->firstOrFail();

    expect($alert->category)->toBe('tournaments')
        ->and($alert->link)->toBe("/tournaments/{$tournament['slug']}")
        ->and($alert->body)->toContain('GCASH-INBOX-2');
});

test('the organizer dashboard lists the receipts still waiting for a decision', function (): void {
    foreach (['gcash', 'maya'] as $type) {
        $this->actingAs($this->organizer)
            ->postJson('/api/v1/organizer/payment-methods', [
                'name' => $type === 'gcash' ? 'GCash — Solo' : 'Maya — Solo',
                'type' => $type,
                'account_name' => 'Solo Organizer',
                'account_number' => $type === 'gcash' ? '09171234567' : '09171234568',
                'is_active' => true,
            ])
            ->assertCreated();
    }

    $session = hostedSession($this);
    $joined = $this->actingAs($this->player)
        ->postJson("/api/v1/open-play/{$session['id']}/join", [
            'payment_method' => 'gcash',
            'reference' => 'GCASH-REVIEW-1',
            'receipt' => REGISTRATION_RECEIPT,
        ])
        ->assertCreated();

    $tournament = hostedTournament($this);
    $this->actingAs($this->player)
        ->postJson("/api/v1/tournaments/{$tournament['id']}/register", [
            'payment_method' => 'maya',
            'reference' => 'MAYA-REVIEW-1',
            'receipt' => REGISTRATION_RECEIPT,
        ])
        ->assertCreated();

    $reviews = $this->actingAs($this->organizer)
        ->getJson('/api/v1/organizer/payment-reviews')
        ->assertOk()
        ->json('data');

    $sessionReview = collect($reviews)->firstWhere('kind', 'session');
    $entryReview = collect($reviews)->firstWhere('kind', 'tournament');

    expect($reviews)->toHaveCount(2)
        ->and($sessionReview['event_id'])->toBe((string) $session['id'])
        ->and($sessionReview['event_title'])->toBe('Friday Night Dinks')
        ->and($sessionReview['player_name'])->toBe('Playing Pete')
        ->and($sessionReview['amount'])->toBe('150.00')
        ->and($sessionReview['method'])->toBe('gcash')
        ->and($sessionReview['reference'])->toBe('GCASH-REVIEW-1')
        ->and($entryReview['event_slug'])->toBe($tournament['slug'])
        ->and($entryReview['player_name'])->toBe('Playing Pete')
        ->and($entryReview['amount'])->toBe('200.00')
        ->and($entryReview['method'])->toBe('maya')
        ->and($entryReview['reference'])->toBe('MAYA-REVIEW-1');

    // Another organizer's dashboard stays empty.
    $other = User::create([
        'name' => 'Other Organizer',
        'email' => 'other@organizer.test',
        'password' => Hash::make('Password123!'),
        'account_status' => 'active',
        'organizer_status' => 'approved',
    ]);

    $this->actingAs($other)
        ->getJson('/api/v1/organizer/payment-reviews')
        ->assertOk()
        ->assertJsonCount(0, 'data');

    // Confirming the session receipt clears it from the list.
    $this->actingAs($this->organizer)
        ->postJson("/api/v1/open-play/{$session['id']}/participants/{$joined->json('data.my_registration.id')}/payment/confirm")
        ->assertOk();

    $remaining = $this->actingAs($this->organizer)
        ->getJson('/api/v1/organizer/payment-reviews')
        ->assertOk()
        ->json('data');

    expect($remaining)->toHaveCount(1)
        ->and($remaining[0]['kind'])->toBe('tournament');
});

test('without organizer channels the hosted session is cash only and never shows the venue list', function (): void {
    TenantPaymentMethod::create([
        'tenant_id' => $this->venue->id,
        'name' => 'Venue GCash',
        'type' => 'gcash',
        'account_name' => 'Open Court Manila',
        'account_number' => '09175550000',
        'is_active' => true,
        'sort_order' => 1,
    ]);

    $session = hostedSession($this);

    $this->getJson("/api/v1/open-play/{$session['id']}")
        ->assertOk()
        ->assertJsonPath('data.payment_channels', []);
    $this->actingAs($this->player)
        ->postJson("/api/v1/open-play/{$session['id']}/join", [
            'payment_method' => 'gcash',
            'reference' => 'GCASH1234',
            'receipt' => REGISTRATION_RECEIPT,
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('payment_method');
    $this->actingAs($this->player)
        ->postJson("/api/v1/open-play/{$session['id']}/join", ['payment_method' => 'cash'])
        ->assertOk()
        ->assertJsonPath('data.my_registration.fee_status', 'unpaid');
});
