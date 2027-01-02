<?php

use App\Models\AppNotification;
use App\Models\Booking;
use App\Models\Court;
use App\Models\OpenPlayParticipant;
use App\Models\OpenPlaySession;
use App\Models\OrganizerPaymentMethod;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\TenantUser;
use App\Models\User;
use App\Models\VenueProfile;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;

use function Pest\Laravel\travelTo;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    travelTo(Carbon::parse('2026-12-01 08:00:00', 'Asia/Manila'));
    $this->seed(RolesAndPermissionsSeeder::class);

    $this->venue = Tenant::factory()->create(['status' => 'active']);
    VenueProfile::query()->updateOrCreate(['tenant_id' => $this->venue->id], ['status' => 'active', 'timezone' => 'Asia/Manila', 'latitude' => 14.5, 'longitude' => 121.0]);
    $this->court = Court::factory()->create(['tenant_id' => $this->venue->id, 'is_active' => true, 'hourly_rate' => 500]);
    $this->owner = hostingWorker($this->venue, 'owner');
    $this->manager = hostingWorker($this->venue, 'staff', 'manager');
    $this->player = User::factory()->create(['account_status' => 'active', 'email_verified_at' => now()]);
});

function hostingWorker(Tenant $venue, string $role, ?string $staffRole = null): User
{
    $user = User::factory()->create(['account_status' => 'active', 'email_verified_at' => now()]);
    TenantUser::query()->create([
        'tenant_id' => $venue->id,
        'user_id' => $user->id,
        'role_id' => Role::query()->where('name', $role)->value('id'),
        'staff_role' => $staffRole,
        'status' => 'active',
    ]);

    return $user;
}

/** Create a session from 10 to noon, hosted by the venue or by the person. */
function createHostedBy(User $user, string $type, array $attributes = [])
{
    return test()->actingAs($user, 'sanctum')->postJson('/api/v1/open-play', [
        'organizer_type' => $type,
        'organizer_id' => $type === 'venue' ? test()->venue->id : 0,
        'venue_id' => test()->venue->id,
        'title' => 'Friday dinks',
        'court_ids' => [test()->court->id],
        'starts_at' => '2026-12-04T10:00:00+08:00',
        'ends_at' => '2026-12-04T12:00:00+08:00',
        'capacity' => 8,
        'fee' => '0',
        'member_fee' => '0',
        ...$attributes,
    ]);
}

/** @return list<int> */
function peopleTold(string $type): array
{
    return AppNotification::query()->where('type', $type)->orderBy('user_id')->pluck('user_id')->map(fn ($id): int => (int) $id)->all();
}

function answerRequest(User $user, OpenPlaySession $session, string $action, array $input = [])
{
    return test()->actingAs($user, 'sanctum')->postJson("/api/v1/open-play/{$session->id}/{$action}", $input);
}

test('the owner publishes at once on their own courts', function (): void {
    createHostedBy($this->owner, 'venue')->assertCreated()->assertJsonPath('data.status', 'published');

    expect(peopleTold('court_request'))->toBe([]);
});

test('every staff role waits for the owner, and only the owner can answer', function (string $staffRole): void {
    $staff = hostingWorker($this->venue, 'staff', $staffRole);
    createHostedBy($staff, 'venue')->assertCreated()->assertJsonPath('data.status', 'pending_approval')->assertJsonPath('data.can_approve', false);
    $session = OpenPlaySession::query()->sole();

    expect(peopleTold('court_request'))->toBe([$this->owner->id]);

    foreach ([$staff, $this->manager] as $notAllowed) {
        answerRequest($notAllowed, $session, 'approve')->assertForbidden();
    }
    $this->postJson("/api/v1/open-play/{$session->id}/lifecycle", ['action' => 'publish'])->assertConflict();
    $this->postJson("/api/v1/open-play/{$session->id}/start")->assertConflict();

    answerRequest($this->owner, $session, 'approve')->assertOk()->assertJsonPath('data.status', 'published');
    expect(peopleTold('court_request_decided'))->toBe([$staff->id])
        ->and(AppNotification::query()->where('type', 'court_request_decided')->value('link'))
        ->toBe("/staff/v/{$this->venue->slug}/open-play/{$session->id}");
})->with(['manager', 'frontdesk', 'scorer']);

test('a player asks the venue, and the owner or a manager can answer', function (): void {
    createHostedBy($this->player, 'personal')->assertCreated()->assertJsonPath('data.status', 'pending_approval');
    $session = OpenPlaySession::query()->sole();

    expect(peopleTold('court_request'))->toBe([$this->owner->id, $this->manager->id]);

    $elsewhere = hostingWorker(Tenant::factory()->create(['status' => 'active']), 'owner');
    foreach ([$this->player, $elsewhere, hostingWorker($this->venue, 'staff', 'frontdesk')] as $notAllowed) {
        answerRequest($notAllowed, $session, 'approve')->assertForbidden();
    }

    $this->actingAs($this->manager, 'sanctum')->getJson("/api/v1/open-play/{$session->id}")->assertJsonPath('data.can_approve', true);
    answerRequest($this->manager, $session, 'approve')->assertOk();
    expect($session->refresh()->getRawOriginal('status'))->toBe('published')
        ->and(peopleTold('court_request_decided'))->toBe([$this->player->id]);
});

test('a manager who hosts as an organizer cannot approve it themselves', function (): void {
    $this->manager->update(['organizer_status' => 'approved']);
    createHostedBy($this->manager, 'personal')->assertCreated()->assertJsonPath('data.status', 'pending_approval');

    answerRequest($this->manager, OpenPlaySession::query()->sole(), 'approve')->assertForbidden();
    expect(peopleTold('court_request'))->toBe([$this->owner->id]);
});

test('the first approved request gets the court', function (): void {
    createHostedBy($this->player, 'personal')->assertCreated();
    createHostedBy($this->manager, 'venue')->assertCreated();
    [$first, $second] = OpenPlaySession::query()->orderBy('id')->get();

    answerRequest($this->owner, $first, 'approve')->assertOk();
    answerRequest($this->owner, $second, 'approve')->assertConflict();
    expect($second->refresh()->getRawOriginal('status'))->toBe('pending_approval');
});

test('player hosts keep to CourtFlex venues and casual games', function (array $attributes, string $field): void {
    createHostedBy($this->player, 'personal', $attributes)->assertUnprocessable()->assertJsonValidationErrors($field);
})->with([
    'somewhere else' => [[
        'venue_mode' => 'external',
        'external_venue' => ['name' => 'Backyard', 'address' => '12 Mabini Street', 'city' => 'Pasig'],
        'external_courts' => [['name' => 'Court 1']],
    ], 'venue_mode'],
    'ranked' => [['is_ranked' => true], 'is_ranked'],
]);

test('a player without a verified email cannot host', function (): void {
    $this->player->forceFill(['email_verified_at' => null])->save();

    createHostedBy($this->player, 'personal')->assertForbidden();
});

test('a player can have three requests waiting', function (): void {
    foreach ([5, 6, 7] as $day) {
        createHostedBy($this->player, 'personal', ['starts_at' => "2026-12-0{$day}T10:00:00+08:00", 'ends_at' => "2026-12-0{$day}T12:00:00+08:00"])->assertCreated();
    }

    createHostedBy($this->player, 'personal')->assertConflict();
    createHostedBy($this->player, 'personal', ['status' => 'draft'])->assertCreated();
    $draft = OpenPlaySession::query()->where('status', 'draft')->sole();
    $this->postJson("/api/v1/open-play/{$draft->id}/lifecycle", ['action' => 'publish'])->assertConflict();
});

test('online payment details show only for organizer hosts', function (): void {
    OrganizerPaymentMethod::query()->create([
        'user_id' => $this->player->id, 'name' => 'GCash', 'type' => 'gcash', 'account_name' => 'Host',
        'account_number' => '09170000000', 'is_active' => true, 'sort_order' => 1,
    ]);
    createHostedBy($this->player, 'personal', ['fee' => '100', 'member_fee' => '100'])->assertCreated()->assertJsonCount(0, 'data.payment_channels');

    $this->player->update(['organizer_status' => 'approved']);
    $this->getJson('/api/v1/open-play/'.OpenPlaySession::query()->value('id'))->assertJsonCount(1, 'data.payment_channels');
});

test('booked courts skip the request unless the venue approves every session', function (bool $approvesAll): void {
    VenueProfile::query()->where('tenant_id', $this->venue->id)->first()->update(['settings' => ['require_open_play_approval' => $approvesAll]]);
    Booking::factory()->create([
        'tenant_id' => $this->venue->id, 'court_id' => $this->court->id, 'user_id' => $this->player->id, 'status' => 'confirmed',
        'starts_at' => Carbon::parse('2026-12-04T10:00:00+08:00')->utc(), 'ends_at' => Carbon::parse('2026-12-04T12:00:00+08:00')->utc(),
    ]);

    createHostedBy($this->player, 'personal')->assertCreated()
        ->assertJsonPath('data.status', $approvesAll ? 'pending_approval' : 'published')
        ->assertJsonPath('data.court_request', null);
    expect(peopleTold('court_request'))->toBe($approvesAll ? [$this->owner->id, $this->manager->id] : []);
})->with(['approves every session' => true, 'trusts bookings' => false]);

test('staff who move a published session ask again, and other edits do not', function (): void {
    createHostedBy($this->owner, 'venue')->assertCreated();
    $session = OpenPlaySession::query()->sole();
    $url = "/api/v1/open-play/{$session->id}";

    $this->actingAs($this->manager, 'sanctum')->patchJson($url, ['title' => 'Friday social'])->assertOk()->assertJsonPath('data.status', 'published');
    $move = ['starts_at' => '2026-12-04T14:00:00+08:00', 'ends_at' => '2026-12-04T16:00:00+08:00', 'registration_deadline' => '2026-12-04T13:00:00+08:00'];
    $this->actingAs(hostingWorker($this->venue, 'staff', 'frontdesk'), 'sanctum')->patchJson($url, $move)->assertForbidden();
    $this->actingAs($this->manager, 'sanctum')->patchJson($url, $move)->assertOk()->assertJsonPath('data.status', 'pending_approval');

    answerRequest($this->owner, $session, 'approve')->assertOk()->assertJsonPath('data.status', 'published');
});

test('a declined session can be sent again with another time', function (): void {
    createHostedBy($this->player, 'personal')->assertCreated();
    $session = OpenPlaySession::query()->sole();
    answerRequest($this->owner, $session, 'reject', ['reason' => 'League night'])->assertOk()->assertJsonPath('data.status', 'rejected');
    expect(AppNotification::query()->where('type', 'court_request_decided')->sole()->body)->toBe('League night');

    $this->actingAs($this->player, 'sanctum')->patchJson("/api/v1/open-play/{$session->id}", [
        'starts_at' => '2026-12-05T10:00:00+08:00', 'ends_at' => '2026-12-05T12:00:00+08:00', 'registration_deadline' => '2026-12-05T09:00:00+08:00',
    ])->assertOk()->assertJsonPath('data.status', 'pending_approval')->assertJsonPath('data.status_reason', null);
    expect(AppNotification::query()->where('type', 'court_request')->where('user_id', $this->owner->id)->count())->toBe(2);
});

test('withdrawing a request tells whoever had to answer', function (string $method): void {
    createHostedBy($this->player, 'personal')->assertCreated();
    $session = OpenPlaySession::query()->sole();

    $method === 'delete'
        ? $this->deleteJson("/api/v1/open-play/{$session->id}")->assertOk()
        : answerRequest($this->player, $session, 'cancel', ['reason' => 'Rain'])->assertOk();

    expect(peopleTold('court_request_withdrawn'))->toBe([$this->owner->id, $this->manager->id]);
})->with(['cancel', 'delete']);

test('an unanswered request reminds the venue once, then closes at the start time', function (): void {
    createHostedBy($this->player, 'personal')->assertCreated();
    $session = OpenPlaySession::query()->sole();

    travelTo(Carbon::parse('2026-12-03 12:00:00', 'Asia/Manila'));
    $this->artisan('notifications:send-reminders')->assertSuccessful();
    $this->artisan('notifications:send-reminders')->assertSuccessful();
    expect(peopleTold('court_request_reminder'))->toBe([$this->owner->id, $this->manager->id]);

    travelTo(Carbon::parse('2026-12-04 10:05:00', 'Asia/Manila'));
    $this->artisan('notifications:send-reminders')->assertSuccessful();
    expect($session->refresh()->getRawOriginal('status'))->toBe('rejected')
        ->and(peopleTold('court_request_decided'))->toBe([$this->player->id]);
});

test('approving after the start time closes the request instead', function (): void {
    createHostedBy($this->player, 'personal')->assertCreated();
    $session = OpenPlaySession::query()->sole();
    travelTo(Carbon::parse('2026-12-04 10:05:00', 'Asia/Manila'));

    answerRequest($this->owner, $session, 'approve')->assertConflict();
    expect($session->refresh()->getRawOriginal('status'))->toBe('rejected');
});

test('a player runs their own session, and nobody else\'s', function (): void {
    createHostedBy($this->player, 'personal', ['fee' => '100', 'member_fee' => '100'])->assertCreated();
    $session = OpenPlaySession::query()->sole();
    answerRequest($this->owner, $session, 'approve')->assertOk();
    $guest = User::factory()->create(['account_status' => 'active', 'email_verified_at' => now()]);
    $this->actingAs($guest, 'sanctum')->postJson("/api/v1/open-play/{$session->id}/register")->assertSuccessful();
    $entry = $session->participants()->sole();
    $url = "/api/v1/open-play/{$session->id}/participants/{$entry->id}";

    foreach (["{$url}/check-in", "{$url}/payments", "/api/v1/open-play/{$session->id}/participants/check-in-all"] as $path) {
        $this->postJson($path, ['amount' => '100', 'method' => 'cash'])->assertForbidden();
    }

    $this->actingAs($this->player, 'sanctum')->getJson("/api/v1/open-play/{$session->id}")->assertJsonPath('data.cash_only', true);
    $this->postJson("{$url}/payments", ['amount' => '100', 'method' => 'gcash_on_site'])->assertUnprocessable()->assertJsonValidationErrors('method');
    $this->postJson("{$url}/payments", ['amount' => '100', 'method' => 'cash'])->assertSuccessful();
    $this->postJson("/api/v1/open-play/{$session->id}/lifecycle", ['action' => 'open_check_in'])->assertOk();
    $this->postJson("/api/v1/open-play/{$session->id}/participants/check-in-all")->assertOk();
    expect($entry->refresh()->status)->toBe('checked_in');
});

test('copies and sessions created offline by staff wait for the owner too', function (): void {
    createHostedBy($this->manager, 'venue')->assertCreated();
    $session = OpenPlaySession::query()->sole();
    $this->postJson("/api/v1/open-play/{$session->id}/copies", ['dates' => ['2026-12-11T10:00:00+08:00'], 'status' => 'published'])->assertCreated();

    $this->postJson('/api/v1/sync/push', ['device_id' => 'desk-tablet', 'operations' => [[
        'id' => 'op-offline-1',
        'idempotency_key' => 'op-offline-1',
        'entity_type' => 'open_play_session',
        'operation' => 'CREATE',
        'client_temp_id' => 'local-1',
        'payload' => [
            'venue_id' => $this->venue->id,
            'title' => 'Made offline',
            'court_ids' => [$this->court->id],
            'starts_at' => '2026-12-18T10:00:00+08:00',
            'ends_at' => '2026-12-18T12:00:00+08:00',
            'capacity' => 8,
        ],
    ]]])->assertOk();

    expect(OpenPlaySession::query()->count())->toBe(3)
        ->and(OpenPlaySession::query()->toBase()->pluck('status')->unique()->all())->toBe(['pending_approval']);
});

it('never shows a database error to a player who joins', function (): void {
    config()->set('app.debug', false);
    $session = OpenPlaySession::query()->findOrFail(createHostedBy($this->owner, 'venue')->assertSuccessful()->json('data.id'));
    OpenPlayParticipant::creating(function (): void {
        throw new QueryException('sqlite', 'insert into "open_play_participants"', [], new PDOException('database is locked'));
    });

    $this->actingAs($this->player, 'sanctum')->postJson("/api/v1/open-play/{$session->id}/join")
        ->assertInternalServerError()
        ->assertDontSee('open_play_participants')
        ->assertDontSee('SQLSTATE')
        ->assertDontSee('locked');
});

it('lets the front desk and scorers set up only the sessions they host', function (string $staffRole): void {
    $worker = hostingWorker($this->venue, 'staff', $staffRole);
    $venues = OpenPlaySession::query()->findOrFail(createHostedBy($this->owner, 'venue')->assertSuccessful()->json('data.id'));
    $own = OpenPlaySession::query()->findOrFail(createHostedBy($worker, 'venue', ['starts_at' => '2026-12-05T10:00:00+08:00', 'ends_at' => '2026-12-05T12:00:00+08:00'])->assertSuccessful()->json('data.id'));

    $this->actingAs($worker, 'sanctum');
    $this->patchJson("/api/v1/open-play/{$venues->id}", ['title' => 'Changed'])->assertForbidden();
    $this->postJson("/api/v1/open-play/{$venues->id}/cancel", ['reason' => 'No reason'])->assertForbidden();
    $this->deleteJson("/api/v1/open-play/{$venues->id}")->assertForbidden();
    $this->getJson("/api/v1/open-play/{$venues->id}")->assertOk()
        ->assertJsonPath('data.can_edit', false)
        ->assertJsonPath('data.can_manage', true);

    $this->patchJson("/api/v1/open-play/{$own->id}", ['title' => 'My own'])->assertOk();

    expect($venues->fresh()->title)->toBe('Friday dinks')
        ->and($own->fresh()->title)->toBe('My own');
})->with(['frontdesk', 'scorer']);

it('lets a manager set up any of the venue\'s sessions', function (): void {
    $session = OpenPlaySession::query()->findOrFail(createHostedBy($this->owner, 'venue')->assertSuccessful()->json('data.id'));

    $this->actingAs($this->manager, 'sanctum')->patchJson("/api/v1/open-play/{$session->id}", ['title' => 'Changed'])->assertOk();

    expect($session->fresh()->title)->toBe('Changed');
});
