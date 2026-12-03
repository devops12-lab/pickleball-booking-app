<?php

use App\Models\Court;
use App\Models\CourtOperatingHour;
use App\Models\Facility;
use App\Models\PlayerProfile;
use App\Models\Tenant;
use App\Models\TenantPaymentMethod;
use App\Models\User;
use App\Models\VenueProfile;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;

uses(RefreshDatabase::class);

/**
 * Court checkout has no payment settings of its own: it reads the venue's one
 * list of payment channels, the same list open play uses.
 */
beforeEach(function (): void {
    $this->club = Tenant::create([
        'name' => 'Northbank Pickleball',
        'slug' => 'northbank-pickleball',
        'business_email' => 'northbank@courtflex.test',
        'status' => 'active',
    ]);

    $this->player = User::create([
        'name' => 'Playing Pete',
        'email' => 'pete@player.test',
        'password' => Hash::make('Password123!'),
        'account_status' => 'active',
        'email_verified_at' => now(),
    ]);

    PlayerProfile::create(['user_id' => $this->player->id, 'display_name' => 'Playing Pete']);

    $facility = Facility::create([
        'tenant_id' => $this->club->id,
        'name' => 'Northbank Arena',
        'slug' => 'northbank-arena',
        'address' => '1 Court Road',
        'city' => 'Lapu-Lapu',
        'is_active' => true,
    ]);

    $this->court = Court::create([
        'tenant_id' => $this->club->id,
        'facility_id' => $facility->id,
        'name' => 'Court 1',
        'hourly_rate' => 350,
        'is_active' => true,
    ]);

    foreach (range(0, 6) as $weekday) {
        CourtOperatingHour::create([
            'court_id' => $this->court->id,
            'day_of_week' => $weekday,
            'open_time' => '06:00:00',
            'close_time' => '23:00:00',
            'is_closed' => false,
        ]);
    }

    VenueProfile::create([
        'tenant_id' => $this->club->id,
        'address' => '1 Court Road',
        'city' => 'Lapu-Lapu',
        'province' => 'Cebu',
        'latitude' => 10.27,
        'longitude' => 123.96,
        'timezone' => 'Asia/Manila',
        'status' => 'active',
        'settings' => ['allow_online_booking' => true],
    ]);
});

/** @param array<string, mixed> $attributes */
function channel(object $test, array $attributes): TenantPaymentMethod
{
    return TenantPaymentMethod::create([
        'tenant_id' => $test->club->id,
        'name' => 'Channel',
        'type' => 'cash',
        'is_active' => true,
        'sort_order' => 1,
        ...$attributes,
    ]);
}

function slot(object $test): array
{
    return [
        'court_id' => $test->court->id,
        'starts_at' => now('Asia/Manila')->addDay()->setTime(18, 0)->toIso8601String(),
        'duration_minutes' => 60,
        'expected_total' => '350.00',
    ];
}

test('booking checkout lists only the active payment channels', function (): void {
    channel($this, ['name' => 'Cash at the desk', 'type' => 'cash', 'sort_order' => 1]);
    channel($this, [
        'name' => 'GCash — front desk',
        'type' => 'gcash',
        'account_name' => 'Northbank Pickleball',
        'account_number' => '09171234567',
        'sort_order' => 2,
    ]);
    channel($this, [
        'name' => 'Maya',
        'type' => 'maya',
        'account_name' => 'Northbank Pickleball',
        'account_number' => '09181234567',
        'is_active' => false,
        'sort_order' => 3,
    ]);

    $response = $this->getJson("/api/v1/venues/{$this->club->slug}/booking-day")->assertOk();

    expect($response->json('data.venue.payments.pay_at_court'))->toBeTrue()
        ->and($response->json('data.venue.payments.gcash.account_number'))->toBe('09171234567')
        ->and($response->json('data.venue.payments.maya'))->toBeNull();
});

test('a player can only check out with an active channel, and the booking keeps its account', function (): void {
    channel($this, [
        'name' => 'GCash — front desk',
        'type' => 'gcash',
        'account_name' => 'Northbank Pickleball',
        'account_number' => '09171234567',
        'qr_image' => 'payment-methods/northbank-gcash.png',
    ]);

    // Cash is not a channel here, so pay-at-court is not offered.
    $this->actingAs($this->player)
        ->postJson('/api/v1/bookings', [...slot($this), 'payment_method' => 'pay_at_court'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('payment_method');

    $created = $this->actingAs($this->player)
        ->postJson('/api/v1/bookings', [...slot($this), 'payment_method' => 'gcash'])
        ->assertCreated();

    expect($created->json('data.payment_method'))->toBe('gcash')
        ->and($created->json('data.pay_to.account_number'))->toBe('09171234567')
        ->and($created->json('data.pay_to.account_name'))->toBe('Northbank Pickleball')
        // The owner's uploaded QR travels with the booking so the player can scan it.
        ->and($created->json('data.pay_to.qr_url'))->toContain('payment-methods/northbank-gcash.png');

    $this->actingAs($this->player)
        ->getJson("/api/v1/bookings/{$created->json('data.id')}")
        ->assertOk()
        ->assertJsonPath('data.pay_to.account_number', '09171234567');
});

test('a venue with no channels cannot take a booking in the app', function (): void {
    $this->actingAs($this->player)
        ->postJson('/api/v1/bookings', [...slot($this), 'payment_method' => 'pay_at_court'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('payment_method')
        ->assertJsonPath('errors.payment_method.0', "{$this->club->name} hasn't set up payments in the app yet.");
});
