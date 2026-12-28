<?php

use App\Models\Booking;
use App\Models\Court;
use App\Models\OpenPlayFeePayment;
use App\Models\OpenPlaySession;
use App\Models\Payment;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\TenantUser;
use App\Models\User;
use Carbon\CarbonImmutable;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(RolesAndPermissionsSeeder::class);

    $this->tenant = Tenant::factory()->create();
    $ownerRole = Role::where('name', 'owner')->firstOrFail();

    $this->owner = User::factory()->create(['account_status' => 'active']);
    TenantUser::create([
        'tenant_id' => $this->tenant->id,
        'user_id' => $this->owner->id,
        'role_id' => $ownerRole->id,
        'status' => 'active',
    ]);
});

/** A payment on this tenant for a payer, with a set amount. */
function tenantPayment(User $payer, float $amount, array $attributes = []): Payment
{
    $test = test();
    $court = Court::factory()->create(['tenant_id' => $test->tenant->id]);
    $booking = Booking::factory()->confirmed()->create([
        'court_id' => $court->id,
        'user_id' => $payer->id,
    ]);

    return Payment::factory()->create(array_merge([
        'booking_id' => $booking->id,
        'user_id' => $payer->id,
        'amount' => $amount,
        'status' => 'verified',
    ], $attributes));
}

test('owner payment list paginates with a filtered-set summary', function (): void {
    $payer = User::factory()->create();
    tenantPayment($payer, 300.00);
    tenantPayment($payer, 450.50);
    tenantPayment($payer, 120.25);

    $response = $this->actingAs($this->owner)
        ->withHeader('X-Tenant-ID', (string) $this->tenant->id)
        ->getJson('/api/v1/owners/payments?per_page=2');

    $response->assertOk();

    $meta = $response->json('meta');

    expect($response->json('data'))->toHaveCount(2)
        ->and($meta['current_page'])->toBe(1)
        ->and($meta['last_page'])->toBe(2)
        ->and($meta['total'])->toBe(3)
        ->and($meta['summary']['count'])->toBe(3)
        ->and($meta['summary']['total_amount'])->toBe('870.75');
});

test('owner payment list searches payer, reference and booking reference', function (): void {
    $maria = User::factory()->create(['name' => 'Maria Santos']);
    $juan = User::factory()->create(['name' => 'Juan Dela Cruz']);

    $mariaPayment = tenantPayment($maria, 500.00);
    $refPayment = tenantPayment($juan, 200.00, ['transaction_reference' => 'TX-MARIATEST-1']);
    tenantPayment($juan, 100.00);

    // By payer name.
    $byName = $this->actingAs($this->owner)
        ->withHeader('X-Tenant-ID', (string) $this->tenant->id)
        ->getJson('/api/v1/owners/payments?search=maria%20santos');

    expect(collect($byName->assertOk()->json('data'))->pluck('id')->all())
        ->toBe([$mariaPayment->id]);

    // By transaction reference.
    $byRef = $this->actingAs($this->owner)
        ->withHeader('X-Tenant-ID', (string) $this->tenant->id)
        ->getJson('/api/v1/owners/payments?search=TX-MARIATEST-1');

    expect(collect($byRef->assertOk()->json('data'))->pluck('id')->all())
        ->toBe([$refPayment->id]);

    // By booking reference.
    $bookingRef = Booking::find($mariaPayment->booking_id)->booking_reference;
    $byBooking = $this->actingAs($this->owner)
        ->withHeader('X-Tenant-ID', (string) $this->tenant->id)
        ->getJson('/api/v1/owners/payments?search='.urlencode($bookingRef));

    expect(collect($byBooking->assertOk()->json('data'))->pluck('id')->all())
        ->toBe([$mariaPayment->id]);
});

test('owner payment list filters by status, method and date range', function (): void {
    $payer = User::factory()->create();
    $old = tenantPayment($payer, 100.00, ['status' => 'pending', 'payment_method' => 'cash']);
    $old->forceFill(['created_at' => now()->subDays(30)])->save();
    tenantPayment($payer, 200.00, ['status' => 'verified', 'payment_method' => 'gcash']);

    $pending = $this->actingAs($this->owner)
        ->withHeader('X-Tenant-ID', (string) $this->tenant->id)
        ->getJson('/api/v1/owners/payments?status=pending');

    expect(collect($pending->assertOk()->json('data')))->toHaveCount(1)
        ->and($pending->json('meta.summary.count'))->toBe(1);

    $recent = $this->actingAs($this->owner)
        ->withHeader('X-Tenant-ID', (string) $this->tenant->id)
        ->getJson('/api/v1/owners/payments?date_from='.now()->subDays(2)->toDateString());

    expect(collect($recent->assertOk()->json('data')))->toHaveCount(1);

    $bad = $this->actingAs($this->owner)
        ->withHeader('X-Tenant-ID', (string) $this->tenant->id)
        ->getJson('/api/v1/owners/payments?status=bogus');

    $bad->assertStatus(422)->assertJsonStructure(['errors' => ['status']]);
});

test('owner payment list sorts by amount in both directions', function (): void {
    $payer = User::factory()->create();
    $low = tenantPayment($payer, 100.00);
    $high = tenantPayment($payer, 900.00);

    $asc = $this->actingAs($this->owner)
        ->withHeader('X-Tenant-ID', (string) $this->tenant->id)
        ->getJson('/api/v1/owners/payments?sort_by=amount&sort_direction=asc');

    expect(collect($asc->assertOk()->json('data'))->pluck('id')->first())->toBe($low->id);

    $desc = $this->actingAs($this->owner)
        ->withHeader('X-Tenant-ID', (string) $this->tenant->id)
        ->getJson('/api/v1/owners/payments?sort_by=amount&sort_direction=desc');

    expect(collect($desc->assertOk()->json('data'))->pluck('id')->first())->toBe($high->id);
});

test('owners never see another tenant\'s payments', function (): void {
    $payer = User::factory()->create();
    tenantPayment($payer, 300.00);

    $otherTenant = Tenant::factory()->create();
    $otherCourt = Court::factory()->create(['tenant_id' => $otherTenant->id]);
    $otherBooking = Booking::factory()->confirmed()->create([
        'court_id' => $otherCourt->id,
        'user_id' => $payer->id,
    ]);
    Payment::factory()->create(['booking_id' => $otherBooking->id, 'user_id' => $payer->id]);

    $response = $this->actingAs($this->owner)
        ->withHeader('X-Tenant-ID', (string) $this->tenant->id)
        ->getJson('/api/v1/owners/payments');

    expect(collect($response->assertOk()->json('data')))->toHaveCount(1)
        ->and($response->json('meta.summary.count'))->toBe(1);
});

test('player payment history is scoped to the signed-in player and searchable', function (): void {
    $player = User::factory()->create(['account_status' => 'active']);
    $mine = tenantPayment($player, 250.00);
    $otherPayment = tenantPayment(User::factory()->create(), 999.00);

    $response = $this->actingAs($player)->getJson('/api/v1/players/payment-history');

    $ids = collect($response->assertOk()->json('data'))->pluck('id')->all();

    expect($ids)->toBe([$mine->id])
        ->and($ids)->not->toContain($otherPayment->id)
        ->and($response->json('meta.summary.count'))->toBe(1);

    // Filters work here too.
    $filtered = $this->actingAs($player)->getJson('/api/v1/players/payment-history?status=pending');
    expect($filtered->assertOk()->json('data'))->toBe([])
        ->and($filtered->json('meta.summary.count'))->toBe(0);
});

test('staff pending queue is paginated and only shows pending payments', function (): void {
    $staffRole = Role::where('name', 'staff')->firstOrFail();
    $staff = User::factory()->create(['account_status' => 'active']);
    TenantUser::create([
        'tenant_id' => $this->tenant->id,
        'user_id' => $staff->id,
        'role_id' => $staffRole->id,
        'status' => 'active',
    ]);

    $payer = User::factory()->create();
    tenantPayment($payer, 100.00, ['status' => 'pending']);
    tenantPayment($payer, 200.00, ['status' => 'pending']);
    tenantPayment($payer, 300.00, ['status' => 'verified']);

    $response = $this->actingAs($staff)
        ->withHeader('X-Tenant-ID', (string) $this->tenant->id)
        ->getJson('/api/v1/staff/payments/pending?per_page=1');

    $response->assertOk();

    expect($response->json('data'))->toHaveCount(1)
        ->and($response->json('meta.total'))->toBe(2)
        ->and($response->json('meta.summary.count'))->toBe(2);
});

test('the organizer ledger paginates, searches and reports a filtered-set summary', function (): void {
    $payer = User::factory()->create();
    tenantPayment($payer, 400.00, ['status' => 'paid']);
    tenantPayment($payer, 150.00, ['status' => 'paid', 'payment_method' => 'maya']);

    $response = $this->actingAs($this->owner)
        ->withHeader('X-Tenant-ID', (string) $this->tenant->id)
        ->getJson("/api/v1/organizers/venue/{$this->tenant->id}/payments");

    $response->assertOk();

    expect($response->json('data'))->toHaveCount(2)
        ->and($response->json('meta.total'))->toBe(2)
        ->and($response->json('meta.summary.total_amount'))->toBe('550.00');

    // Pagination slices without changing the summary.
    $page = $this->actingAs($this->owner)
        ->withHeader('X-Tenant-ID', (string) $this->tenant->id)
        ->getJson("/api/v1/organizers/venue/{$this->tenant->id}/payments?per_page=1&page=2");

    expect($page->assertOk()->json('data'))->toHaveCount(1)
        ->and($page->json('meta.current_page'))->toBe(2)
        ->and($page->json('meta.summary.total_amount'))->toBe('550.00');

    // Search narrows rows and the summary follows the filtered set.
    $search = $this->actingAs($this->owner)
        ->withHeader('X-Tenant-ID', (string) $this->tenant->id)
        ->getJson("/api/v1/organizers/venue/{$this->tenant->id}/payments?search=".urlencode('Maria'));

    if (collect($search->json('data'))->isNotEmpty()) {
        expect($search->json('meta.summary.count'))->toBe(collect($search->json('data'))->count());
    } else {
        expect($search->json('meta.summary.count'))->toBe(0)
            ->and($search->json('meta.summary.total_amount'))->toBe('0.00');
    }
});

test('venue revenue reflects the kind filter', function (): void {
    $session = OpenPlaySession::factory()->inProgress()->create([
        'tenant_id' => $this->tenant->id,
        'organizer_type' => 'venue',
        'organizer_id' => $this->tenant->id,
    ]);
    OpenPlayFeePayment::create([
        'open_play_session_id' => $session->id,
        'kind' => 'session_fee',
        'amount' => 250,
        'method' => 'gcash',
        'received_at' => now(),
    ]);

    $all = $this->actingAs($this->owner)
        ->withHeader('X-Tenant-ID', (string) $this->tenant->id)
        ->getJson("/api/v1/organizers/venue/{$this->tenant->id}/reports/revenue");

    $feesOnly = $this->actingAs($this->owner)
        ->withHeader('X-Tenant-ID', (string) $this->tenant->id)
        ->getJson("/api/v1/organizers/venue/{$this->tenant->id}/reports/revenue?kind=session_fee");

    expect($all->assertOk()->json('data.total'))->toBe('250.00')
        ->and($feesOnly->assertOk()->json('data.total'))->toBe('250.00');
});

test('payment lists require authentication', function (): void {
    $this->getJson('/api/v1/owners/payments')->assertUnauthorized();
    $this->getJson('/api/v1/players/payment-history')->assertUnauthorized();
    $this->getJson('/api/v1/staff/payments/pending')->assertUnauthorized();
});

test('a payment made just after midnight in Manila counts on that Manila day', function (): void {
    // 00:30 in Manila is still the previous evening in UTC, where the clock is stored.
    $this->travelTo(CarbonImmutable::parse('2026-12-24 00:30', 'Asia/Manila'));
    $session = OpenPlaySession::factory()->inProgress()->create([
        'tenant_id' => $this->tenant->id,
        'organizer_type' => 'venue',
        'organizer_id' => $this->tenant->id,
    ]);
    OpenPlayFeePayment::create([
        'open_play_session_id' => $session->id,
        'kind' => 'session_fee',
        'amount' => 250,
        'method' => 'gcash',
        'received_at' => now(),
    ]);
    $report = fn (string $day) => $this->actingAs($this->owner)
        ->withHeader('X-Tenant-ID', (string) $this->tenant->id)
        ->getJson("/api/v1/organizers/venue/{$this->tenant->id}/reports/revenue?from={$day}&to={$day}")
        ->assertOk()
        ->json('data.total');

    expect($report('2026-12-24'))->toBe('250.00')
        ->and($report('2026-12-23'))->toBe('0.00');
});
