<?php

use App\Models\AppNotification;
use App\Models\AuditLog;
use App\Models\Court;
use App\Models\OpenPlayFeePayment;
use App\Models\OpenPlayGroup;
use App\Models\OpenPlayParticipant;
use App\Models\OpenPlaySession;
use App\Models\OrganizerPaymentMethod;
use App\Models\PlayerProfile;
use App\Models\PlayerStatistic;
use App\Models\User;
use App\Services\OpenPlay\MatchLifecycleManager;
use App\Services\OpenPlay\MatchmakingEngine;
use App\Services\OpenPlay\Registrations;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

function joiner(string $name = 'Pat Player', string $level = 'beginner'): User
{
    $user = User::factory()->create(['name' => $name]);
    PlayerProfile::query()->updateOrCreate(['user_id' => $user->id], ['display_name' => $name, 'skill_level' => $level]);

    return $user;
}

/** Sessions can only be edited while their courts belong to the venue. */
function onItsOwnCourt(OpenPlaySession $session): OpenPlaySession
{
    $court = Court::factory()->create(['tenant_id' => $session->tenant_id]);
    $session->update(['court_id' => $court->id]);
    $session->courts()->sync([$court->id]);

    return $session;
}

/** @param  array<string, mixed>  $join */
function joinableSession(array $join = [], array $attributes = []): OpenPlaySession
{
    $host = joiner('Hana Host');
    $host->update(['organizer_status' => 'approved', 'organizer_approved_at' => now()]);

    return OpenPlaySession::factory()->published()->create($attributes + [
        'host_id' => $host->id,
        'organizer_type' => 'personal',
        'organizer_id' => $host->id,
        'title' => 'Friday Games',
        'max_participants' => 4,
        'fee' => 0,
        'member_fee' => 0,
        'starts_at' => now()->addDays(3),
        'ends_at' => now()->addDays(3)->addHours(3),
        'registration_deadline' => now()->addDays(2),
        'settings' => $join === [] ? null : ['join' => $join],
    ]);
}

function onList(OpenPlaySession $session, string $status = 'registered', array $attributes = [], ?User $user = null): OpenPlayParticipant
{
    return OpenPlayParticipant::factory()->create($attributes + [
        'open_play_session_id' => $session->id,
        'user_id' => ($user ?? joiner(fake()->unique()->name()))->id,
        'status' => $status,
        'participant_state' => $status,
    ]);
}

function sessionPath(OpenPlaySession $session, string $path): string
{
    return "/api/v1/open-play/{$session->id}/{$path}";
}

function toldAbout(int $userId, string $type): bool
{
    return AppNotification::query()->where('user_id', $userId)->where('type', $type)->exists();
}

function acceptsMethod(OpenPlaySession $session, string $type): void
{
    OrganizerPaymentMethod::query()->create([
        'user_id' => $session->host_id,
        'type' => $type,
        'name' => 'Host account',
        'account_name' => 'Hana Host',
        'account_number' => '09170000000',
        'is_active' => true,
    ]);
}

/** @return array<string, mixed> */
function proof(string $reference = 'REF-12345'): array
{
    return ['payment_method' => 'gcash', 'reference' => $reference, 'receipt' => UploadedFile::fake()->image('r.png', 40, 60)];
}

// ─── Approval ───────────────────────────────────────────────────────────────

it('turns joining into a request that takes no spot and asks for no payment yet', function (): void {
    $session = joinableSession(['approval' => 'manual'], ['fee' => 150]);
    $player = joiner();

    $this->actingAs($player, 'sanctum')->postJson(sessionPath($session, 'join'))
        ->assertCreated()
        ->assertJsonPath('data.my_registration.registration_status', 'requested')
        ->assertJsonPath('data.open_spots', 4);

    expect(toldAbout($session->host_id, 'open_play_request'))->toBeTrue()
        ->and($session->participants()->sole()->status)->toBe('requested');
});

it('approves into a spot, or onto the waitlist when the session is full', function (): void {
    $session = joinableSession(['approval' => 'manual'], ['max_participants' => 1]);
    [$first, $second] = [onList($session, 'requested'), onList($session, 'requested')];
    $this->actingAs($session->host, 'sanctum');

    $this->postJson(sessionPath($session, "participants/{$first->id}/approve"))->assertOk();
    $this->postJson(sessionPath($session, "participants/{$second->id}/approve"))->assertOk();
    $this->postJson(sessionPath($session, "participants/{$first->id}/approve"))->assertConflict();

    expect($first->refresh()->status)->toBe('registered')
        ->and($second->refresh()->status)->toBe('waitlisted')
        ->and($second->waitlist_position)->toBe(1)
        ->and(toldAbout($first->user_id, 'registration_approved'))->toBeTrue()
        ->and(AuditLog::query()->where('action', 'open_play.registration.approved')->count())->toBe(2);
});

it('declines with a reason the player can read, and they cannot ask again', function (): void {
    $session = joinableSession(['approval' => 'manual']);
    $player = joiner();
    $row = onList($session, 'requested', user: $player);

    $this->actingAs($session->host, 'sanctum')
        ->postJson(sessionPath($session, "participants/{$row->id}/decline"), ['reason' => 'Members first this week'])->assertOk();

    $this->actingAs($player, 'sanctum')->getJson("/api/v1/open-play/{$session->id}")
        ->assertJsonPath('data.my_registration.registration_status', 'declined')
        ->assertJsonPath('data.my_registration.decision_reason', 'Members first this week');
    $this->postJson(sessionPath($session, 'join'))->assertConflict();
});

it('keeps every host action away from other players', function (string $method, string $action): void {
    $session = joinableSession(['approval' => 'manual']);
    $row = onList($session, 'requested');

    $this->actingAs(joiner(), 'sanctum')
        ->json($method, sessionPath($session, "participants/{$row->id}/{$action}"), ['position' => 1, 'guest_name' => 'Someone'])
        ->assertForbidden();
    expect($row->refresh()->status)->toBe('requested');
})->with([
    ['POST', 'approve'], ['POST', 'decline'], ['POST', 'promote'], ['POST', 'offer'], ['PUT', 'waitlist-position'], ['POST', 'replace'],
    ['POST', 'accept'], ['POST', 'give-up'], ['POST', 'receipt'],
]);

it('refuses a level the session does not take', function (): void {
    $session = joinableSession(['levels_only' => true], ['skill_level' => 'advanced']);

    $this->actingAs(joiner(level: 'beginner'), 'sanctum')->postJson(sessionPath($session, 'join'))
        ->assertUnprocessable()->assertJsonValidationErrors('skill_level');
    $this->actingAs(joiner('Ada Advanced', 'advanced'), 'sanctum')->postJson(sessionPath($session, 'join'))->assertSuccessful();
});

// ─── The waitlist ───────────────────────────────────────────────────────────

it('gives a freed spot to the first person waiting', function (): void {
    $session = joinableSession([], ['max_participants' => 1]);
    $leaving = onList($session);
    [$next, $last] = [onList($session, 'waitlisted', ['waitlist_position' => 1]), onList($session, 'waitlisted', ['waitlist_position' => 2])];

    $this->actingAs($leaving->user, 'sanctum')->postJson(sessionPath($session, 'leave'))->assertOk();

    expect($next->refresh()->status)->toBe('registered')
        ->and($last->refresh()->status)->toBe('waitlisted')
        ->and($last->waitlist_position)->toBe(1)
        ->and(toldAbout($next->user_id, 'waitlist_promoted'))->toBeTrue();
});

it('holds an offered spot, then passes it on when nobody answers', function (): void {
    $session = joinableSession(['waitlist' => 'offer', 'offer_minutes' => 30], ['max_participants' => 1]);
    $leaving = onList($session);
    [$next, $last] = [onList($session, 'waitlisted', ['waitlist_position' => 1]), onList($session, 'waitlisted', ['waitlist_position' => 2])];
    app(Registrations::class)->leave($session, $leaving, $leaving->user);

    expect($next->refresh()->hasOffer())->toBeTrue()
        ->and(app(Registrations::class)->openSpots($session))->toBe(0);

    $this->travel(31)->minutes();
    $this->artisan('open-play:release-spots')->assertSuccessful();

    expect($next->refresh()->status)->toBe('cancelled')
        ->and($last->refresh()->hasOffer())->toBeTrue()
        ->and(toldAbout($next->user_id, 'waitlist_offer_expired'))->toBeTrue();

    $this->actingAs($next->user, 'sanctum')->postJson(sessionPath($session, "participants/{$next->id}/accept"))->assertConflict();
    $this->actingAs($last->user, 'sanctum')->postJson(sessionPath($session, "participants/{$last->id}/accept"))->assertOk();
    expect($last->refresh()->status)->toBe('registered')
        ->and($session->participants()->where('status', 'registered')->count())->toBe(1);
});

it('lets the host reorder and promote, but never past the number of spots', function (): void {
    $session = joinableSession(['waitlist' => 'manual'], ['max_participants' => 1]);
    $seated = onList($session);
    $rows = collect([1, 2, 3])->map(fn (int $i) => onList($session, 'waitlisted', ['waitlist_position' => $i]));
    $this->actingAs($session->host, 'sanctum');

    $this->putJson(sessionPath($session, "participants/{$rows[2]->id}/waitlist-position"), ['position' => 1])->assertOk();
    expect($rows->map(fn ($row) => $row->refresh()->waitlist_position)->all())->toBe([2, 3, 1]);

    $this->postJson(sessionPath($session, "participants/{$rows[1]->id}/promote"))->assertConflict();
    app(Registrations::class)->leave($session, $seated, $session->host);
    expect($session->participants()->where('status', 'registered')->count())->toBe(0);

    $this->postJson(sessionPath($session, "participants/{$rows[1]->id}/promote"))->assertOk();
    expect($rows[1]->refresh()->status)->toBe('registered');
});

it('keeps a waitlist for each group and passes over people whose group is full', function (): void {
    $session = joinableSession([], ['max_participants' => 10]);
    $group = fn (string $name, string $level) => OpenPlayGroup::query()->create([
        'open_play_session_id' => $session->id, 'name' => $name, 'sort_order' => 0, 'levels' => [$level], 'max_players' => 1,
    ]);
    [$beginner, $advanced] = [$group('Beginner', 'beginner'), $group('Advanced', 'advanced')];
    onList($session, 'registered', ['open_play_group_id' => $beginner->id, 'group_source' => 'host']);
    $adv = onList($session, 'registered', ['open_play_group_id' => $advanced->id, 'group_source' => 'host']);

    $this->actingAs(joiner('Bea', 'beginner'), 'sanctum')->postJson(sessionPath($session, 'register'), ['preferred_group_id' => $beginner->id])->assertCreated();
    $waitingBeginner = $session->participants()->where('status', 'waitlisted')->sole();
    $waitingAdvanced = onList($session, 'waitlisted', ['waitlist_position' => 2, 'preferred_group_id' => $advanced->id], joiner('Al', 'advanced'));

    app(Registrations::class)->leave($session, $adv, $adv->user);

    expect($waitingBeginner->refresh()->status)->toBe('waitlisted')
        ->and($waitingAdvanced->refresh()->status)->toBe('registered');
});

it('moves the waitlist up when the host adds spots', function (): void {
    $session = onItsOwnCourt(joinableSession([], ['max_participants' => 4]));
    foreach (range(1, 4) as $ignored) {
        onList($session);
    }
    $waiting = onList($session, 'waitlisted', ['waitlist_position' => 1]);

    $this->actingAs($session->host, 'sanctum')->patchJson("/api/v1/open-play/{$session->id}", ['capacity' => 5])->assertOk();

    expect($waiting->refresh()->status)->toBe('registered');
});

// ─── Guests and substitutes ─────────────────────────────────────────────────

it('counts guests toward the spots and the limit for each player', function (): void {
    $session = joinableSession(['guests_per_player' => 1], ['max_participants' => 2, 'fee' => 100]);
    $player = joiner();
    onList($session, user: $player);
    $this->actingAs($player, 'sanctum');

    $this->postJson(sessionPath($session, 'guests'), ['name' => 'Gia Guest', 'level' => 'novice'])
        ->assertCreated()
        ->assertJsonPath('data.open_spots', 0)
        ->assertJsonPath('data.my_guests.0.name', 'Gia Guest')
        ->assertJsonPath('data.my_guests.0.payment_status', 'unpaid');
    $this->postJson(sessionPath($session, 'guests'), ['name' => 'Second Guest'])->assertConflict();
});

it('refuses guests when the host does not take them, but the host can always add one', function (): void {
    $session = joinableSession();
    $player = joiner();
    onList($session, user: $player);

    $this->actingAs($player, 'sanctum')->postJson(sessionPath($session, 'guests'), ['name' => 'Gia Guest'])->assertConflict();
    $this->actingAs($session->host, 'sanctum')->postJson(sessionPath($session, 'guests'), ['name' => 'Walk In'])->assertCreated();
    expect($session->participants()->whereNull('user_id')->sole()->guest_name)->toBe('Walk In');
});

it('takes a player\'s guests off the list when they leave', function (): void {
    $session = joinableSession(['guests_per_player' => 2]);
    $player = joiner();
    $row = onList($session, user: $player);
    $guest = app(Registrations::class)->addGuest($session, 'Gia Guest', $player);

    app(Registrations::class)->leave($session, $row, $player);

    expect($guest->refresh()->status)->toBe('cancelled');
});

it('replaces a player with someone who owes their own fee', function (): void {
    $session = joinableSession([], ['fee' => 100, 'max_participants' => 1]);
    $row = onList($session);
    $sub = joiner('Sub Player');

    $this->actingAs($session->host, 'sanctum')
        ->postJson(sessionPath($session, "participants/{$row->id}/replace"), ['player_id' => $sub->id])->assertOk();

    $new = $session->participants()->where('user_id', $sub->id)->sole();
    expect($row->refresh()->status)->toBe('cancelled')
        ->and($new->status)->toBe('registered')
        ->and($new->substitute_for_id)->toBe($row->id)
        ->and($new->fee_status)->toBe('unpaid');
});

it('adds back a player who left before', function (): void {
    $session = joinableSession();
    $row = onList($session, 'cancelled');

    $this->actingAs($session->host, 'sanctum')
        ->postJson(sessionPath($session, 'participants'), ['player_ids' => [$row->user_id]])->assertSuccessful();

    expect($session->participants()->sole()->status)->toBe('registered');
});

// ─── Paying the host ────────────────────────────────────────────────────────

it('gives an unpaid spot to the next player when the time to pay runs out', function (): void {
    $session = joinableSession(['payment_hours' => 2], ['fee' => 100, 'max_participants' => 1]);
    $this->actingAs($player = joiner(), 'sanctum')->postJson(sessionPath($session, 'register'))->assertCreated()
        ->assertJsonPath('data.my_registration.registration_status', 'approved');
    $waiting = onList($session, 'waitlisted', ['waitlist_position' => 1]);

    $this->travel(3)->hours();
    $this->artisan('open-play:release-spots')->assertSuccessful();

    expect($session->participants()->where('user_id', $player->id)->sole()->status)->toBe('cancelled')
        ->and($waiting->refresh()->status)->toBe('registered');
});

it('keeps the spot of a player whose receipt is waiting for the host', function (): void {
    Storage::fake('local');
    $session = joinableSession(['payment_hours' => 2], ['fee' => 100]);
    acceptsMethod($session, 'gcash');
    $row = onList($session, attributes: ['fee_due' => 100, 'fee_status' => 'unpaid', 'payment_due_at' => now()->addHours(2)]);
    $this->actingAs($row->user, 'sanctum')->post(sessionPath($session, "participants/{$row->id}/receipt"), proof(), ['Accept' => 'application/json'])->assertOk();

    $this->travel(3)->hours();
    $this->artisan('open-play:release-spots');

    expect($row->refresh()->status)->toBe('registered');
});

it('keeps receipts private and replaces one that is still unanswered', function (): void {
    Storage::fake('local');
    $session = joinableSession([], ['fee' => 100]);
    acceptsMethod($session, 'gcash');
    $row = onList($session, attributes: ['fee_due' => 100, 'fee_status' => 'unpaid']);
    $send = fn (string $reference) => $this->post(sessionPath($session, "participants/{$row->id}/receipt"), proof($reference), ['Accept' => 'application/json']);

    $this->actingAs($row->user, 'sanctum');
    $send('REF-0001')->assertOk();
    $send('REF-0002')->assertOk();

    $payment = OpenPlayFeePayment::query()->sole();
    expect($payment->reference_number)->toBe('REF-0002')
        ->and(Storage::disk('local')->allFiles('receipts'))->toHaveCount(1);

    $url = sessionPath($session, "receipts/{$payment->id}");
    $this->get($url)->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff');
    $this->actingAs($session->host, 'sanctum')->get($url)->assertOk();
    $this->actingAs(joiner('Nosy'), 'sanctum')->getJson($url)->assertNotFound();
});

it('tells the player why a payment was turned down and lets them send another', function (): void {
    Storage::fake('local');
    $session = joinableSession([], ['fee' => 100]);
    acceptsMethod($session, 'gcash');
    $row = onList($session, attributes: ['fee_due' => 100, 'fee_status' => 'unpaid']);
    $receipt = sessionPath($session, "participants/{$row->id}/receipt");
    $this->actingAs($row->user, 'sanctum')->post($receipt, proof('REF-0001'), ['Accept' => 'application/json'])->assertOk();

    $this->actingAs($session->host, 'sanctum')
        ->postJson(sessionPath($session, "participants/{$row->id}/payment/reject"), ['reason' => 'Wrong amount'])->assertOk();

    $this->actingAs($row->user, 'sanctum')->getJson("/api/v1/open-play/{$session->id}")
        ->assertJsonPath('data.my_registration.payment_status', 'rejected')
        ->assertJsonPath('data.my_registration.payment_rejection_reason', 'Wrong amount');
    $this->post($receipt, proof('REF-0002'), ['Accept' => 'application/json'])->assertOk();

    $confirm = sessionPath($session, "participants/{$row->id}/payment/confirm");
    $this->actingAs($session->host, 'sanctum')->postJson($confirm)->assertOk();
    $this->postJson($confirm)->assertConflict();
    expect(toldAbout($row->user_id, 'open_play_payment_rejected'))->toBeTrue()
        ->and(toldAbout($row->user_id, 'open_play_payment_confirmed'))->toBeTrue()
        ->and(OpenPlayFeePayment::query()->where('status', 'confirmed')->count())->toBe(1);
});

it('refuses a file that is not a picture', function (): void {
    Storage::fake('local');
    $session = joinableSession([], ['fee' => 100]);
    acceptsMethod($session, 'gcash');
    $row = onList($session, attributes: ['fee_due' => 100, 'fee_status' => 'unpaid']);

    $this->actingAs($row->user, 'sanctum')
        ->postJson(sessionPath($session, "participants/{$row->id}/receipt"), ['receipt' => 'data:text/html;base64,PGI+'] + proof())
        ->assertUnprocessable()->assertJsonValidationErrors('receipt');
});

it('lists, searches and exports payments only for who handles the money', function (): void {
    $session = joinableSession([], ['fee' => 100]);
    foreach (['=Formula Fay' => 'AAA-111', 'Ben Santos' => 'BBB_222'] as $name => $reference) {
        $row = onList($session, attributes: ['fee_due' => 100], user: joiner($name));
        OpenPlayFeePayment::query()->create([
            'open_play_session_id' => $session->id, 'open_play_participant_id' => $row->id, 'payer_id' => $row->user_id, 'kind' => 'session_fee',
            'amount' => 100, 'method' => 'gcash', 'reference_number' => $reference, 'status' => 'confirmed', 'received_at' => now(),
        ]);
    }

    $this->actingAs($session->host, 'sanctum')->getJson(sessionPath($session, 'payments?search=B_2'))
        ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.reference', 'BBB_222');
    $this->getJson(sessionPath($session, 'payments?per_page=1'))
        ->assertJsonPath('meta.total', 2)->assertJsonPath('meta.summary.collected', '200.00');

    $csv = $this->get(sessionPath($session, 'payments/export'))->assertOk()->streamedContent();
    expect($csv)->toContain('BBB_222')->toContain("'=Formula Fay");

    $this->actingAs(joiner('Nosy'), 'sanctum')->getJson(sessionPath($session, 'payments'))->assertForbidden();
    $this->getJson(sessionPath($session, 'payments/export'))->assertForbidden();
});

// ─── What the host sees ─────────────────────────────────────────────────────

it('keeps registration, payment and attendance apart, and warns before the start', function (): void {
    $session = joinableSession(['approval' => 'manual'], ['fee' => 100, 'min_participants' => 4]);
    onList($session, 'requested');
    $row = onList($session, 'checked_in', ['fee_due' => 100, 'fee_status' => 'unpaid']);

    $data = $this->actingAs($session->host, 'sanctum')->getJson("/api/v1/open-play/{$session->id}")->assertOk()->json('data');
    $mine = collect($data['participants'])->firstWhere('id', (string) $row->id);

    expect($mine)->toMatchArray(['registration_status' => 'confirmed', 'payment_status' => 'unpaid', 'attendance_status' => 'checked_in', 'is_guest' => false])
        ->and(collect($data['start_checks'])->pluck('key')->all())->toContain('minimum', 'payment', 'requests');

    $public = $this->actingAs(joiner('Visitor'), 'sanctum')->getJson("/api/v1/open-play/{$session->id}")->json('data');
    expect($public['start_checks'])->toBe([])->and($public['roster'])->toHaveCount(1);
});

it('saves how players join and keeps the other settings', function (): void {
    $session = onItsOwnCourt(joinableSession(['guests_per_player' => 2]));

    $this->actingAs($session->host, 'sanctum')
        ->patchJson("/api/v1/open-play/{$session->id}", ['join_rules' => ['approval' => 'manual', 'payment_hours' => 24]])->assertOk()
        ->assertJsonPath('data.join_rules.approval', 'manual')->assertJsonPath('data.join_rules.guests_per_player', 2);
    $this->patchJson("/api/v1/open-play/{$session->id}", ['join_rules' => ['guests_per_player' => 9]])->assertUnprocessable();
});

// ─── Guests on court ────────────────────────────────────────────────────────

it('plays, scores and shows a match with a guest, without counting it in the rankings', function (): void {
    $host = joiner('Hana Host');
    $session = OpenPlaySession::factory()->inProgress()->create(['host_id' => $host->id, 'play_mode' => 'singles', 'is_ranked' => true, 'visibility' => 'public']);
    $player = OpenPlayParticipant::factory()->waiting()->create(['open_play_session_id' => $session->id, 'user_id' => joiner('Pat Player')->id]);
    $guest = OpenPlayParticipant::factory()->waiting()->create(['open_play_session_id' => $session->id, 'user_id' => null, 'guest_name' => 'Gia Guest']);
    $match = $session->matches()->create(['team_a' => [$player->id], 'team_b' => [$guest->id], 'status' => 'generated', 'round_number' => 1, 'match_number' => 1]);

    app(MatchmakingEngine::class)->confirmReservation($match);
    expect(app(MatchLifecycleManager::class)->startMatch($match->fresh(), $host))->toBeNull();

    $this->actingAs($host, 'sanctum');
    $this->getJson(sessionPath($session, 'dashboard'))->assertOk()->assertSee('Gia Guest');
    $this->postJson(sessionPath($session, "matches/{$match->id}/complete"), ['winner_side' => 1, 'score' => '11-4'])->assertSuccessful();

    expect($match->fresh()->status->value)->toBe('completed')
        ->and($guest->fresh()->participant_state->value)->not->toBe('playing')
        ->and(PlayerStatistic::query()->where('user_id', $player->user_id)->value('singles_matches') ?? 0)->toBe(0);
});
