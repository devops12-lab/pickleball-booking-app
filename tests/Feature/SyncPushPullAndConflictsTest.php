<?php

use App\Models\Booking;
use App\Models\Court;
use App\Models\CourtOperatingHour;
use App\Models\Facility;
use App\Models\GameMatch;
use App\Models\MatchPlayer;
use App\Models\Role;
use App\Models\SyncConflict;
use App\Models\Tenant;
use App\Models\TenantUser;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(RolesAndPermissionsSeeder::class);

    $this->club = Tenant::create([
        'name' => 'Sync Club',
        'slug' => 'sync-club',
        'business_email' => 'sync@courtflex.test',
        'status' => 'active',
    ]);

    $this->facility = Facility::create([
        'tenant_id' => $this->club->id,
        'name' => 'Sync Facility',
        'slug' => 'sync-facility',
        'address' => '100 Sync Ave',
        'city' => 'Manila',
        'is_active' => true,
    ]);

    $this->court = Court::create([
        'tenant_id' => $this->club->id,
        'facility_id' => $this->facility->id,
        'name' => 'Court 1',
        'surface_type' => 'acrylic',
        'hourly_rate' => '400.00',
        'is_active' => true,
    ]);

    for ($day = 0; $day <= 6; $day++) {
        CourtOperatingHour::create([
            'court_id' => $this->court->id,
            'day_of_week' => $day,
            'open_time' => '06:00:00',
            'close_time' => '22:00:00',
            'is_closed' => false,
        ]);
    }

    $this->playerA = User::create([
        'name' => 'Player A',
        'email' => 'playera@courtflex.test',
        'password' => Hash::make('Password123!'),
        'account_status' => 'active',
        'email_verified_at' => now(),
    ]);

    $this->playerB = User::create([
        'name' => 'Player B',
        'email' => 'playerb@courtflex.test',
        'password' => Hash::make('Password123!'),
        'account_status' => 'active',
        'email_verified_at' => now(),
    ]);

    $this->staff = User::create([
        'name' => 'Court Staff',
        'email' => 'staff@courtflex.test',
        'password' => Hash::make('Password123!'),
        'account_status' => 'active',
        'email_verified_at' => now(),
    ]);

    TenantUser::create([
        'tenant_id' => $this->club->id,
        'user_id' => $this->staff->id,
        'role_id' => Role::where('name', 'staff')->firstOrFail()->id,
        'staff_role' => 'scorer',
        'status' => 'active',
    ]);
});

it('creates provisional pending offline bookings idempotently and rejects double-booking conflicts', function (): void {
    $start = now()->addDays(2)->utc()->setTime(10, 0, 0);
    $end = $start->copy()->addHour();

    $payload = [
        'device_id' => 'phone-a',
        'operations' => [[
            'id' => 'op-book-1',
            'idempotency_key' => 'idem-book-1',
            'entity_type' => 'booking',
            'client_temp_id' => 'tmp_booking_1',
            'operation' => 'CREATE',
            'payload' => [
                'court_id' => (string) $this->court->id,
                'starts_at' => $start->toIso8601String(),
                'ends_at' => $end->toIso8601String(),
                'payment_method' => 'pay_at_court',
                'notes' => 'Offline request',
            ],
        ]],
    ];

    $first = $this->actingAs($this->playerA, 'sanctum')->postJson('/api/v1/sync/push', $payload);
    $first->assertOk()
        ->assertJsonPath('data.results.0.status', 'applied')
        ->assertJsonPath('data.results.0.duplicate', false)
        ->assertJsonPath('data.results.0.data.status', 'pending');

    expect(Booking::query()->count())->toBe(1);
    $booking = Booking::query()->firstOrFail();
    expect($booking->status)->toBe('pending');

    // Replaying the same idempotency_key must NOT create a duplicate booking
    $replay = $this->actingAs($this->playerA, 'sanctum')->postJson('/api/v1/sync/push', $payload);
    $replay->assertOk()
        ->assertJsonPath('data.results.0.status', 'applied')
        ->assertJsonPath('data.results.0.duplicate', true);
    expect(Booking::query()->count())->toBe(1);

    // Second player requesting the same slot offline must hit a slot_taken conflict
    $conflictPush = $this->actingAs($this->playerB, 'sanctum')->postJson('/api/v1/sync/push', [
        'device_id' => 'phone-b',
        'operations' => [[
            'id' => 'op-book-2',
            'idempotency_key' => 'idem-book-2',
            'entity_type' => 'booking',
            'client_temp_id' => 'tmp_booking_2',
            'operation' => 'CREATE',
            'payload' => [
                'court_id' => (string) $this->court->id,
                'starts_at' => $start->toIso8601String(),
                'ends_at' => $end->toIso8601String(),
                'payment_method' => 'pay_at_court',
            ],
        ]],
    ]);

    $conflictPush->assertOk()
        ->assertJsonPath('data.results.0.status', 'conflict')
        ->assertJsonPath('data.results.0.error_code', 'slot_taken');

    $conflict = SyncConflict::query()->firstOrFail();
    expect($conflict->reason)->toBe('slot_taken');

    // Attempting apply_local on a slot_taken booking conflict must be forbidden (cannot overwrite confirmed/existing slot)
    $this->actingAs($this->playerB, 'sanctum')
        ->postJson("/api/v1/sync/conflicts/{$conflict->id}/resolve", [
            'resolution' => 'apply_local',
        ])
        ->assertStatus(403);

    // Keeping server resolves it cleanly
    $this->actingAs($this->playerB, 'sanctum')
        ->postJson("/api/v1/sync/conflicts/{$conflict->id}/resolve", [
            'resolution' => 'keep_server',
            'notes' => 'Picked another time slot',
        ])
        ->assertOk()
        ->assertJsonPath('data.status', SyncConflict::STATUS_KEEP_SERVER);
});

it('detects concurrent live scoring divergence, preserves history, and syncs across devices via pull cursor', function (): void {
    $match = GameMatch::create([
        'match_type' => 'singles',
        'category' => 'casual',
        'format' => ['target' => 11, 'win_by' => 2, 'best_of' => 1, 'scoring' => 'rally'],
        'status' => 'in_progress',
        'venue_id' => $this->club->id,
        'court_id' => $this->court->id,
        'first_serving' => 0,
        'scorer_id' => $this->staff->id,
        'created_by' => $this->staff->id,
        'score' => '0-0',
    ]);

    MatchPlayer::create(['match_id' => $match->id, 'user_id' => $this->playerA->id, 'side' => 0, 'position' => 0]);
    MatchPlayer::create(['match_id' => $match->id, 'user_id' => $this->playerB->id, 'side' => 1, 'position' => 0]);

    // Both devices last saw the match with no taps (base_version counts taps, as the app's match `version` does).
    // Device 1 records a rally -> succeeds and bumps the match's sync version to 2
    $push1 = $this->actingAs($this->staff, 'sanctum')->postJson('/api/v1/sync/push', [
        'device_id' => 'ref-tablet-1',
        'operations' => [[
            'id' => 'score-1',
            'idempotency_key' => 'ev-rally-1',
            'entity_type' => 'match_score_event',
            'entity_id' => (string) $match->id,
            'operation' => 'CREATE',
            'base_version' => 0,
            'payload' => [
                'match_id' => (string) $match->id,
                'event_uuid' => 'ev-rally-1',
                'type' => 'rally',
                'winner' => 0,
            ],
        ]],
    ]);

    $push1->assertOk()
        ->assertJsonPath('data.results.0.status', 'applied')
        ->assertJsonPath('data.results.0.server_version', 2);

    // Device 2 still thinks there are no taps -> creates score_divergence conflict
    $push2 = $this->actingAs($this->staff, 'sanctum')->postJson('/api/v1/sync/push', [
        'device_id' => 'ref-phone-2',
        'operations' => [[
            'id' => 'score-2',
            'idempotency_key' => 'ev-rally-2',
            'entity_type' => 'match_score_event',
            'entity_id' => (string) $match->id,
            'operation' => 'CREATE',
            'base_version' => 0,
            'payload' => [
                'match_id' => (string) $match->id,
                'event_uuid' => 'ev-rally-2',
                'type' => 'rally',
                'winner' => 1,
            ],
        ]],
    ]);

    $push2->assertOk()
        ->assertJsonPath('data.results.0.status', 'conflict')
        ->assertJsonPath('data.results.0.error_code', 'score_divergence');

    // Another device pulls incremental changes from cursor 0 and receives the updated match
    $pull = $this->actingAs($this->staff, 'sanctum')->postJson('/api/v1/sync/pull', [
        'device_id' => 'ref-tablet-2',
        'cursor' => 0,
        'limit' => 50,
    ]);

    $pull->assertOk();

    $matchChange = collect($pull->json('data.changes'))
        ->first(fn (array $change): bool => $change['entity_type'] === 'match' && $change['entity_id'] === (string) $match->id);

    expect($matchChange)->not->toBeNull();
    expect($pull->json('data.next_cursor'))->toBeGreaterThan(0);
});

it('rejects fabricated offline payment confirmations and skips dependent operations when parent fails', function (): void {
    $response = $this->actingAs($this->playerA, 'sanctum')->postJson('/api/v1/sync/push', [
        'device_id' => 'phone-a',
        'operations' => [
            [
                'id' => 'op-fake-pay',
                'idempotency_key' => 'idem-fake-pay',
                'entity_type' => 'payment',
                'entity_id' => '999',
                'operation' => 'UPDATE',
                'payload' => ['status' => 'paid'],
            ],
            [
                'id' => 'op-child-depends',
                'idempotency_key' => 'idem-child-1',
                'entity_type' => 'booking',
                'depends_on_operation_id' => 'op-fake-pay',
                'operation' => 'CREATE',
                'payload' => [
                    'court_id' => (string) $this->court->id,
                    'starts_at' => now()->addDays(3)->toIso8601String(),
                    'ends_at' => now()->addDays(3)->addHour()->toIso8601String(),
                ],
            ],
        ],
    ]);

    $response->assertOk()
        ->assertJsonPath('data.results.0.status', 'rejected')
        ->assertJsonPath('data.results.0.error_code', 'payment_verification_required')
        ->assertJsonPath('data.results.1.status', 'failed')
        ->assertJsonPath('data.results.1.error_code', 'dependency_failed');
});
