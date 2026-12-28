<?php

use App\Models\Booking;
use App\Models\Court;
use App\Models\Payment;
use App\Models\Role;
use App\Models\SyncConflict;
use App\Models\Tenant;
use App\Models\TenantUser;
use App\Models\User;
use App\Models\VenueProfile;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;

use function Pest\Laravel\travelTo;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    travelTo(Carbon::parse('2026-12-01 08:00:00', 'Asia/Manila'));
    $this->seed(RolesAndPermissionsSeeder::class);
    $this->venue = Tenant::factory()->create(['status' => 'active']);
    VenueProfile::query()->updateOrCreate(['tenant_id' => $this->venue->id], ['status' => 'active', 'timezone' => 'Asia/Manila', 'settings' => []]);
    $this->court = Court::factory()->create(['tenant_id' => $this->venue->id, 'is_active' => true, 'hourly_rate' => 400]);
    $this->desk = User::factory()->create(['account_status' => 'active']);
    TenantUser::query()->create([
        'tenant_id' => $this->venue->id,
        'user_id' => $this->desk->id,
        'role_id' => Role::query()->where('name', 'staff')->firstOrFail()->id,
        'staff_role' => 'frontdesk',
        'status' => 'active',
    ]);
});

function deskStep(string $key, array $payload, ?string $tempId = null, ?string $dependsOn = null): array
{
    return [
        'id' => "op-{$key}", 'idempotency_key' => $key, 'entity_type' => 'desk', 'entity_id' => $payload['booking_id'] ?? null,
        'client_temp_id' => $tempId, 'operation' => 'UPDATE', 'depends_on_operation_id' => $dependsOn, 'payload' => $payload,
    ];
}

function offlineWalkIn(object $test, string $from = '10:00', string $to = '11:00'): array
{
    return deskStep("walk-{$from}", [
        'club_id' => (string) $test->venue->id,
        'kind' => 'walk_in',
        'body' => [
            'court_id' => $test->court->id,
            'guest_name' => 'Walk In Guest',
            'starts_at' => "2026-12-01T{$from}:00+08:00",
            'ends_at' => "2026-12-01T{$to}:00+08:00",
        ],
    ], 'tmp_bk_1');
}

function offlineCash(object $test, string $key, string $bookingId, string $amount, ?string $dependsOn = null): array
{
    return deskStep($key, [
        'club_id' => (string) $test->venue->id,
        'kind' => 'cash_payment',
        'booking_id' => $bookingId,
        'body' => ['amount' => $amount, 'idempotency_key' => $key],
    ], dependsOn: $dependsOn);
}

test('a walk-in and its cash taken offline sync as a booking with the payment recorded', function (): void {
    $response = $this->actingAs($this->desk)->postJson('/api/v1/sync/push', [
        'device_id' => 'desk-tablet',
        'operations' => [offlineWalkIn($this), offlineCash($this, 'cash-1', 'tmp_bk_1', '400', 'op-walk-10:00')],
    ])->assertOk();

    $booking = Booking::query()->sole();
    expect(collect($response->json('data.results'))->pluck('status')->all())->toBe(['applied', 'applied'])
        ->and($response->json('data.id_mappings.tmp_bk_1'))->toBe((string) $booking->id)
        ->and($booking)->source->toBe('staff_walk_in')->guest_name->toBe('Walk In Guest')
        ->and(Payment::query()->where('booking_id', $booking->id)->sole())->payment_method->toBe('cash')->amount->toEqual('400.00');
});

test('cash sent twice, in separate syncs, is recorded once', function (): void {
    $booking = Booking::factory()->create(['tenant_id' => $this->venue->id, 'court_id' => $this->court->id, 'status' => 'confirmed', 'total_amount' => 400]);
    $op = offlineCash($this, 'cash-1', (string) $booking->id, '200');

    $this->actingAs($this->desk)->postJson('/api/v1/sync/push', ['device_id' => 'desk-tablet', 'operations' => [$op]])->assertOk();
    // The same cash, under a new sync id (the answer was lost and the device sent it again).
    $again = [...$op, 'id' => 'op-cash-1-retry', 'idempotency_key' => 'cash-1-retry'];
    $this->actingAs($this->desk)->postJson('/api/v1/sync/push', ['device_id' => 'desk-tablet', 'operations' => [$again]])->assertOk()
        ->assertJsonPath('data.results.0.status', 'applied');

    expect(Payment::query()->where('booking_id', $booking->id)->count())->toBe(1);
});

test('a walk-in whose time was taken while offline is kept for review, and its cash is held', function (): void {
    Booking::factory()->create([
        'tenant_id' => $this->venue->id, 'court_id' => $this->court->id, 'status' => 'confirmed',
        'starts_at' => Carbon::parse('2026-12-01 10:00', 'Asia/Manila')->utc(),
        'ends_at' => Carbon::parse('2026-12-01 11:00', 'Asia/Manila')->utc(),
    ]);

    $results = $this->actingAs($this->desk)->postJson('/api/v1/sync/push', [
        'device_id' => 'desk-tablet',
        'operations' => [offlineWalkIn($this), offlineCash($this, 'cash-1', 'tmp_bk_1', '400', 'op-walk-10:00')],
    ])->assertOk()->json('data.results');

    expect(collect($results)->pluck('status')->all())->toBe(['conflict', 'failed'])
        ->and($results[0]['error_code'])->toBe('slot_taken')
        ->and(SyncConflict::query()->where('entity_type', 'desk')->where('reason', 'slot_taken')->count())->toBe(1)
        ->and(Booking::query()->count())->toBe(1)
        ->and(Payment::query()->count())->toBe(0);
});

test('cash that the booking no longer owes is kept for review, not dropped', function (): void {
    $booking = Booking::factory()->create(['tenant_id' => $this->venue->id, 'court_id' => $this->court->id, 'status' => 'confirmed', 'total_amount' => 400]);
    // Paid in full online while the desk was offline.
    $this->actingAs($this->desk)->postJson("/api/v1/clubs/{$this->venue->slug}/bookings/{$booking->id}/payments", ['amount' => '400', 'method' => 'gcash_at_venue', 'reference_number' => 'G-1'])->assertCreated();

    $result = $this->actingAs($this->desk)->postJson('/api/v1/sync/push', [
        'device_id' => 'desk-tablet',
        'operations' => [offlineCash($this, 'cash-1', (string) $booking->id, '400')],
    ])->assertOk()->json('data.results.0');

    expect($result['status'])->toBe('conflict')
        ->and(SyncConflict::query()->where('reason', 'desk_refused')->value('local_payload'))->toMatchArray(['kind' => 'cash_payment'])
        ->and(Payment::query()->where('booking_id', $booking->id)->count())->toBe(1);
});

test('someone who does not work at the venue cannot record desk work', function (): void {
    $booking = Booking::factory()->create(['tenant_id' => $this->venue->id, 'court_id' => $this->court->id, 'status' => 'confirmed', 'total_amount' => 400]);

    $result = $this->actingAs(User::factory()->create(['account_status' => 'active']))->postJson('/api/v1/sync/push', [
        'device_id' => 'stranger',
        'operations' => [offlineCash($this, 'cash-1', (string) $booking->id, '400')],
    ])->assertOk()->json('data.results.0');

    expect($result['status'])->toBe('rejected')->and(Payment::query()->count())->toBe(0);
});
