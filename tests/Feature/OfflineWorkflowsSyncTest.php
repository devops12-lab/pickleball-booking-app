<?php

use App\Models\Court;
use App\Models\Facility;
use App\Models\OpenPlayParticipant;
use App\Models\OpenPlaySession;
use App\Models\Role;
use App\Models\SyncConflict;
use App\Models\Tenant;
use App\Models\TenantUser;
use App\Models\Tournament;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(RolesAndPermissionsSeeder::class);

    config([
        'sync.enabled' => true,
        'sync.tracking_enabled' => true,
    ]);

    $this->ownerRole = Role::where('name', 'club_owner')->first()
        ?? Role::firstOrCreate(['name' => 'owner'], ['label' => 'Owner']);

    $this->owner = User::factory()->create(['name' => 'Venue Owner', 'account_status' => 'active']);
    $this->player = User::factory()->create(['name' => 'Alex Rivera', 'account_status' => 'active']);

    $this->tenant = Tenant::create([
        'name' => 'Metro Pickleball',
        'slug' => 'metro-pickleball',
        'business_email' => 'metro@courtflex.test',
        'status' => 'active',
    ]);
    TenantUser::create([
        'tenant_id' => $this->tenant->id,
        'user_id' => $this->owner->id,
        'role_id' => $this->ownerRole->id,
        'status' => 'active',
    ]);

    $this->facility = Facility::create([
        'tenant_id' => $this->tenant->id,
        'name' => 'Metro Center',
        'slug' => 'metro-center',
        'address' => '123 Metro St',
        'city' => 'Makati',
        'is_active' => true,
    ]);
    $this->court = Court::create([
        'tenant_id' => $this->tenant->id,
        'facility_id' => $this->facility->id,
        'name' => 'Court 1',
        'surface_type' => 'acrylic',
        'is_active' => true,
        'hourly_rate' => 500,
    ]);
});

it('bootstraps coverage_window, courts, players, open_play participants, and tournaments without column errors', function (): void {
    $session = OpenPlaySession::create([
        'tenant_id' => $this->tenant->id,
        'organizer_type' => 'venue',
        'organizer_id' => $this->tenant->id,
        'host_id' => $this->owner->id,
        'court_id' => $this->court->id,
        'title' => 'Evening Open Play',
        'starts_at' => now()->addDay()->setTime(18, 0),
        'ends_at' => now()->addDay()->setTime(20, 0),
        'max_participants' => 12,
        'status' => 'published',
    ]);
    $session->courts()->sync([$this->court->id]);

    OpenPlayParticipant::create([
        'open_play_session_id' => $session->id,
        'user_id' => $this->player->id,
        'status' => 'registered',
    ]);

    $response = $this->actingAs($this->owner, 'sanctum')
        ->getJson('/api/v1/sync/bootstrap?device_id=dev-1&platform=web');

    $response->assertOk()
        ->assertJsonPath('success', true)
        ->assertJsonStructure([
            'data' => [
                'coverage_window' => ['from', 'to'],
                'datasets' => ['clubs', 'courts', 'players', 'open_play', 'participants', 'tournaments'],
            ],
        ])
        ->assertJsonCount(1, 'data.datasets.open_play')
        ->assertJsonCount(1, 'data.datasets.participants');
});

it('pushes an offline open_play_session creation and detects competing court bookings as conflicts', function (): void {
    $start = now()->addDays(2)->setTime(10, 0)->toIso8601String();
    $end = now()->addDays(2)->setTime(12, 0)->toIso8601String();

    $push = $this->actingAs($this->owner, 'sanctum')
        ->postJson('/api/v1/sync/push', [
            'device_id' => 'dev-1',
            'operations' => [
                [
                    'id' => 'op-session-1',
                    'idempotency_key' => 'idem-session-1',
                    'entity_type' => 'open_play_session',
                    'entity_id' => 'tmp_session_abc123',
                    'client_temp_id' => 'tmp_session_abc123',
                    'operation' => 'CREATE',
                    'payload' => [
                        'organizer_type' => 'venue',
                        'organizer_id' => (string) $this->tenant->id,
                        'venue_id' => (string) $this->tenant->id,
                        'court_ids' => [(string) $this->court->id],
                        'title' => 'Offline Synced Open Play',
                        'starts_at' => $start,
                        'ends_at' => $end,
                        'capacity' => 16,
                        'fee' => '150.00',
                    ],
                ],
            ],
        ]);

    $push->assertOk()
        ->assertJsonPath('data.results.0.status', 'applied');

    expect(OpenPlaySession::where('title', 'Offline Synced Open Play')->count())->toBe(1);

    // Competing session on the exact same court & time from another device creates a conflict
    $conflictPush = $this->actingAs($this->owner, 'sanctum')
        ->postJson('/api/v1/sync/push', [
            'device_id' => 'dev-2',
            'operations' => [
                [
                    'id' => 'op-session-2',
                    'idempotency_key' => 'idem-session-2',
                    'entity_type' => 'open_play_session',
                    'entity_id' => 'tmp_session_def456',
                    'client_temp_id' => 'tmp_session_def456',
                    'operation' => 'CREATE',
                    'payload' => [
                        'organizer_type' => 'venue',
                        'organizer_id' => (string) $this->tenant->id,
                        'venue_id' => (string) $this->tenant->id,
                        'court_ids' => [(string) $this->court->id],
                        'title' => 'Competing Offline Session',
                        'starts_at' => $start,
                        'ends_at' => $end,
                        'capacity' => 12,
                    ],
                ],
            ],
        ]);

    $conflictPush->assertOk()
        ->assertJsonPath('data.results.0.status', 'conflict')
        ->assertJsonPath('data.results.0.error_code', 'court_unavailable');

    expect(SyncConflict::where('entity_type', 'open_play_session')->count())->toBe(1);
    expect(OpenPlaySession::where('title', 'Competing Offline Session')->count())->toBe(0);
});

it('pushes an offline tournament creation idempotently without duplicates', function (): void {
    $payload = [
        'device_id' => 'dev-1',
        'operations' => [
            [
                'id' => 'op-t-1',
                'idempotency_key' => 'idem-t-1',
                'entity_type' => 'tournament',
                'entity_id' => 'tmp_tournament_001',
                'client_temp_id' => 'tmp_tournament_001',
                'operation' => 'CREATE',
                'payload' => [
                    'host_type' => 'venue',
                    'host_id' => (string) $this->tenant->id,
                    'venue_id' => (string) $this->tenant->id,
                    'name' => 'Offline Cup 2026',
                    'format' => 'single_elimination',
                    'match_type' => 'singles',
                    'capacity' => 16,
                    'entry_fee' => '200.00',
                    'starts_at' => now()->addDays(5)->toIso8601String(),
                ],
            ],
        ],
    ];

    $first = $this->actingAs($this->owner, 'sanctum')->postJson('/api/v1/sync/push', $payload);
    $first->assertOk()->assertJsonPath('data.results.0.status', 'applied');

    // Replay same idempotency_key must not create a duplicate
    $second = $this->actingAs($this->owner, 'sanctum')->postJson('/api/v1/sync/push', $payload);
    $second->assertOk()->assertJsonPath('data.results.0.duplicate', true);

    expect(Tournament::where('name', 'Offline Cup 2026')->count())->toBe(1);
});
