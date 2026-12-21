<?php

use App\Models\Court;
use App\Models\Facility;
use App\Models\OpenPlayMatch;
use App\Models\OpenPlayParticipant;
use App\Models\OpenPlaySession;
use App\Models\Role;
use App\Models\SyncChangeLog;
use App\Models\SyncDevice;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    config([
        'sync.enabled' => true,
        'sync.tracking_enabled' => true,
    ]);

    Role::query()->firstOrCreate(['name' => 'organizer'], ['label' => 'Organizer']);
    Role::query()->firstOrCreate(['name' => 'player'], ['label' => 'Player']);
});

function createSyncTestCourt(Tenant $tenant): Court
{
    $facility = Facility::query()->create([
        'tenant_id' => $tenant->id,
        'name' => 'Organizer Facility',
        'slug' => 'organizer-facility-'.$tenant->id,
        'address' => '100 Court St',
        'city' => 'Manila',
        'is_active' => true,
    ]);

    return Court::query()->create([
        'tenant_id' => $tenant->id,
        'facility_id' => $facility->id,
        'name' => 'Court A',
        'surface_type' => 'acrylic',
        'hourly_rate' => '400.00',
        'is_active' => true,
    ]);
}

it('tracks online Eloquent writes via SyncModelObserver when tracking is enabled and stays silent when disabled', function (): void {
    $organizer = User::factory()->create(['account_status' => 'active']);
    $tenant = Tenant::factory()->create(['status' => 'active']);
    $court = createSyncTestCourt($tenant);

    // Tracking enabled -> creating a session appends to sync_change_logs
    $session = OpenPlaySession::query()->create([
        'tenant_id' => $tenant->id,
        'court_id' => $court->id,
        'host_id' => $organizer->id,
        'title' => 'Friday Night Dink',
        'starts_at' => now()->addDay(),
        'ends_at' => now()->addDay()->addHours(2),
        'max_participants' => 16,
        'status' => 'published',
    ]);

    expect(SyncChangeLog::query()
        ->where('entity_type', 'open_play_session')
        ->where('entity_id', (string) $session->id)
        ->exists())->toBeTrue();

    // Tracking disabled -> updates incur zero change_log writes
    config(['sync.tracking_enabled' => false]);
    $before = SyncChangeLog::query()->count();

    $session->update(['title' => 'Friday Night Dink Updated']);

    expect(SyncChangeLog::query()->count())->toBe($before);
});

it('bootstraps organizer-hosted sessions and applies Organizer Run Console mutations offline', function (): void {
    $organizer = User::factory()->create(['account_status' => 'active']);
    $player = User::factory()->create(['account_status' => 'active']);
    $intruder = User::factory()->create(['account_status' => 'active']);
    $tenant = Tenant::factory()->create(['status' => 'active']);
    $court = createSyncTestCourt($tenant);

    $session = OpenPlaySession::query()->create([
        'tenant_id' => $tenant->id,
        'court_id' => $court->id,
        'host_id' => $organizer->id,
        'title' => 'Organizer Open Play',
        'starts_at' => now()->addHours(2),
        'ends_at' => now()->addHours(5),
        'max_participants' => 16,
        'status' => 'published',
    ]);

    $participant = OpenPlayParticipant::query()->create([
        'open_play_session_id' => $session->id,
        'user_id' => $player->id,
        'status' => 'registered',
        'check_in_status' => 'pending',
    ]);

    $match = OpenPlayMatch::query()->create([
        'open_play_session_id' => $session->id,
        'team_a' => [$player->id],
        'team_b' => [$organizer->id],
        'status' => 'generated',
    ]);

    // 1. Bootstrap includes organizer-hosted sessions & open_play_matches
    $boot = $this->actingAs($organizer, 'sanctum')
        ->getJson('/api/v1/sync/bootstrap?device_id=org-tablet-1&platform=web');

    $boot->assertOk()
        ->assertJsonPath('data.offline_session_ttl_hours', 72);

    $bootSessionIds = collect($boot->json('data.datasets.open_play'))->pluck('id')->all();
    $bootMatchIds = collect($boot->json('data.datasets.open_play_matches'))->pluck('id')->all();
    expect($bootSessionIds)->toContain((string) $session->id);
    expect($bootMatchIds)->toContain((string) $match->id);

    // 2. Organizer pushes check-in + rest + match score + session start
    $push = $this->actingAs($organizer, 'sanctum')->postJson('/api/v1/sync/push', [
        'device_id' => 'org-tablet-1',
        'operations' => [
            [
                'id' => 'org-op-1',
                'idempotency_key' => 'org-idem-1',
                'entity_type' => 'open_play_participant',
                'entity_id' => (string) $participant->id,
                'operation' => 'UPDATE',
                'base_version' => 1,
                'payload' => [
                    'session_id' => (string) $session->id,
                    'check_in_status' => 'checked_in',
                    'queue_state' => 'resting',
                ],
            ],
            [
                'id' => 'org-op-2',
                'idempotency_key' => 'org-idem-2',
                'entity_type' => 'open_play_match',
                'entity_id' => (string) $match->id,
                'operation' => 'UPDATE',
                'base_version' => 1,
                'payload' => [
                    'session_id' => (string) $session->id,
                    'status' => 'in_progress',
                    'score' => '11-7',
                    'winner_side' => 0,
                ],
            ],
            [
                'id' => 'org-op-3',
                'idempotency_key' => 'org-idem-3',
                'entity_type' => 'open_play_session',
                'entity_id' => (string) $session->id,
                'operation' => 'UPDATE',
                'base_version' => 1,
                'payload' => [
                    'status' => 'in_progress',
                ],
            ],
        ],
    ]);

    $push->assertOk()
        ->assertJsonPath('data.results.0.status', 'applied')
        ->assertJsonPath('data.results.1.status', 'applied')
        ->assertJsonPath('data.results.2.status', 'applied');

    expect($participant->fresh()->check_in_status)->toBe('checked_in');
    expect($participant->fresh()->queue_state)->toBe('resting');
    expect($match->fresh()->status->value)->toBe('completed');
    expect($match->fresh()->score)->toBe('11-7');
    expect($session->fresh()->status->value)->toBe('in_progress');

    // 3. Unauthorized user cannot mutate organizer session
    $denied = $this->actingAs($intruder, 'sanctum')->postJson('/api/v1/sync/push', [
        'device_id' => 'intruder-phone',
        'operations' => [[
            'id' => 'org-op-denied',
            'idempotency_key' => 'org-idem-denied',
            'entity_type' => 'open_play_session',
            'entity_id' => (string) $session->id,
            'operation' => 'UPDATE',
            'base_version' => 2,
            'payload' => ['status' => 'cancelled'],
        ]],
    ]);

    $denied->assertOk()
        ->assertJsonPath('data.results.0.status', 'rejected')
        ->assertJsonPath('data.results.0.error_code', 'unauthorized');
});

it('handles idempotent offline attachment uploads and blocks cross-account key reuse', function (): void {
    Storage::fake('public');

    $userA = User::factory()->create(['account_status' => 'active']);
    $userB = User::factory()->create(['account_status' => 'active']);

    $file = UploadedFile::fake()->image('receipt.png', 200, 200);

    $first = $this->actingAs($userA, 'sanctum')->post('/api/v1/sync/uploads', [
        'device_id' => 'phone-a',
        'client_upload_id' => 'upl-1',
        'idempotency_key' => 'idem-upl-1',
        'entity_type' => 'booking_receipt',
        'entity_id' => '42',
        'file' => $file,
    ]);

    $first->assertCreated()
        ->assertJsonPath('data.duplicate', false)
        ->assertJsonPath('data.status', 'stored');

    // Replay same idempotency_key -> idempotent duplicate: true
    $replay = $this->actingAs($userA, 'sanctum')->post('/api/v1/sync/uploads', [
        'device_id' => 'phone-a',
        'client_upload_id' => 'upl-1',
        'idempotency_key' => 'idem-upl-1',
        'entity_type' => 'booking_receipt',
        'entity_id' => '42',
        'file' => UploadedFile::fake()->image('receipt.png', 200, 200),
    ]);

    $replay->assertOk()
        ->assertJsonPath('data.duplicate', true);

    // Different user reusing same idempotency key -> 409 conflict
    $hijack = $this->actingAs($userB, 'sanctum')->post('/api/v1/sync/uploads', [
        'device_id' => 'phone-b',
        'client_upload_id' => 'upl-1',
        'idempotency_key' => 'idem-upl-1',
        'entity_type' => 'booking_receipt',
        'entity_id' => '42',
        'file' => UploadedFile::fake()->image('receipt.png', 200, 200),
    ]);

    $hijack->assertStatus(409);
});

it('blocks revoked devices and signals requires_rebootstrap when pull cursor is pruned', function (): void {
    $user = User::factory()->create(['account_status' => 'active']);

    SyncDevice::query()->create([
        'user_id' => $user->id,
        'device_id' => 'lost-phone',
        'revoked_at' => now(),
    ]);

    $this->actingAs($user, 'sanctum')
        ->postJson('/api/v1/sync/pull', [
            'device_id' => 'lost-phone',
            'cursor' => 0,
        ])
        ->assertForbidden();

    // Seed change logs starting at sequence 50 to simulate pruned history
    SyncChangeLog::query()->insert([
        'sequence' => 50,
        'entity_type' => 'booking',
        'entity_id' => '1',
        'user_id' => $user->id,
        'action' => SyncChangeLog::ACTION_UPSERT,
        'version' => 1,
        'payload_snapshot' => json_encode(['id' => '1']),
        'created_at' => now(),
    ]);

    $pull = $this->actingAs($user, 'sanctum')->postJson('/api/v1/sync/pull', [
        'device_id' => 'stale-phone',
        'cursor' => 5,
    ]);

    $pull->assertOk()
        ->assertJsonPath('data.requires_rebootstrap', true);
});
