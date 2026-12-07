<?php

use App\Mail\CourtFlexMail;
use App\Models\Booking;
use App\Models\Court;
use App\Models\CourtOperatingHour;
use App\Models\Facility;
use App\Models\PlayerProfile;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\TenantPaymentMethod;
use App\Models\TenantUser;
use App\Models\User;
use App\Models\VenueProfile;
use App\Services\Mail\EmailSettingsService;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(RolesAndPermissionsSeeder::class);

    Mail::fake();

    app(EmailSettingsService::class)->save([
        'enabled' => true,
        'host' => 'smtp.test',
        'port' => 587,
        'username' => '',
        'encryption' => 'tls',
        'from_address' => 'no-reply@courtflex.test',
        'from_name' => 'CourtFlex',
    ]);

    $this->club = Tenant::create([
        'name' => 'Metro Pickleball Club',
        'slug' => 'metro-pickleball',
        'business_email' => 'metro@courtflex.test',
        'status' => 'active',
    ]);

    $this->owner = User::create([
        'name' => 'Owner Alice',
        'email' => 'alice@metro.test',
        'password' => Hash::make('Password123!'),
        'account_status' => 'active',
    ]);

    TenantUser::create([
        'tenant_id' => $this->club->id,
        'user_id' => $this->owner->id,
        'role_id' => Role::where('name', 'owner')->firstOrFail()->id,
        'status' => 'active',
    ]);

    $this->player = User::create([
        'name' => 'Playing Pete',
        'email' => 'pete@player.test',
        'password' => Hash::make('Password123!'),
        'account_status' => 'active',
    ]);

    $facility = Facility::create([
        'tenant_id' => $this->club->id,
        'name' => 'Metro Arena',
        'slug' => 'metro-arena',
        'address' => '123 Main St',
        'city' => 'Manila',
        'is_active' => true,
    ]);

    $this->court = Court::create([
        'tenant_id' => $this->club->id,
        'facility_id' => $facility->id,
        'name' => 'Court 1',
        'hourly_rate' => 350,
        'is_active' => true,
    ]);
});

function bookedCourt(object $test, string $status = 'confirmed'): Booking
{
    return Booking::create([
        'tenant_id' => $test->club->id,
        'court_id' => $test->court->id,
        'user_id' => $test->player->id,
        'created_by' => $test->player->id,
        'booking_reference' => 'BK-PAID01',
        'starts_at' => now()->addDay()->setHour(18)->setMinute(0),
        'ends_at' => now()->addDay()->setHour(19)->setMinute(0),
        'total_amount' => '350.00',
        'status' => $status,
        'source' => 'player_app',
        'payment_method' => 'pay_at_court',
    ]);
}

test('booking a court emails the player the details and the code', function (): void {
    $this->player->forceFill(['email_verified_at' => now()])->save();
    PlayerProfile::create(['user_id' => $this->player->id, 'display_name' => 'Playing Pete']);

    VenueProfile::create([
        'tenant_id' => $this->club->id,
        'address' => '123 Main St',
        'city' => 'Manila',
        'province' => 'Metro Manila',
        'latitude' => 14.6,
        'longitude' => 121.0,
        'timezone' => 'Asia/Manila',
        'status' => 'active',
        'settings' => [
            'allow_online_booking' => true,
        ],
    ]);

    // Checkout reads the venue's one payment list, so cash must be a channel.
    TenantPaymentMethod::create([
        'tenant_id' => $this->club->id,
        'name' => 'Cash at the desk',
        'type' => 'cash',
        'is_active' => true,
        'sort_order' => 1,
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

    $start = now('Asia/Manila')->addDay()->setTime(18, 0);

    $this->actingAs($this->player)
        ->postJson('/api/v1/bookings', [
            'court_id' => $this->court->id,
            'starts_at' => $start->toIso8601String(),
            'duration_minutes' => 60,
            'payment_method' => 'pay_at_court',
            'expected_total' => '350.00',
        ])
        ->assertCreated();

    Mail::assertSent(
        CourtFlexMail::class,
        fn (CourtFlexMail $mail): bool => $mail->hasTo('pete@player.test')
            && str_contains($mail->subjectLine, 'Metro Pickleball Club is confirmed')
            && str_contains($mail->lines[1], 'When: ')
            && str_contains($mail->lines[4], 'Booking code: BK-')
            && str_contains((string) $mail->actionUrl, '/bookings/'),
    );
});

test('recording the full payment emails the player that the booking is paid', function (): void {
    $booking = bookedCourt($this);

    $this->actingAs($this->owner)
        ->postJson("/api/v1/clubs/{$this->club->id}/bookings/{$booking->id}/payments", [
            'amount' => '350.00',
            'method' => 'cash',
        ])
        ->assertCreated();

    Mail::assertSent(
        CourtFlexMail::class,
        fn (CourtFlexMail $mail): bool => $mail->hasTo('pete@player.test')
            && str_contains($mail->subjectLine, 'BK-PAID01')
            && str_contains($mail->lines[0], 'confirmed your booking'),
    );
});

test('a part payment does not email the player yet', function (): void {
    $booking = bookedCourt($this);

    $this->actingAs($this->owner)
        ->postJson("/api/v1/clubs/{$this->club->id}/bookings/{$booking->id}/payments", [
            'amount' => '100.00',
            'method' => 'cash',
        ])
        ->assertCreated();

    Mail::assertNothingSent();
});

test('a booking still waiting on a receipt is not emailed as paid', function (): void {
    $booking = bookedCourt($this, 'pending');

    $this->actingAs($this->owner)
        ->postJson("/api/v1/clubs/{$this->club->id}/bookings/{$booking->id}/payments", [
            'amount' => '350.00',
            'method' => 'cash',
        ])
        ->assertCreated();

    Mail::assertNothingSent();
});

test('an approved receipt emails the guest who booked without an account', function (): void {
    $booking = Booking::create([
        'tenant_id' => $this->club->id,
        'court_id' => $this->court->id,
        'user_id' => null,
        'guest_name' => 'Guest Gina',
        'guest_email' => 'gina@guest.test',
        'guest_phone' => '09171234567',
        'booking_reference' => 'BK-GUEST1',
        'starts_at' => now()->addDay()->setHour(9)->setMinute(0),
        'ends_at' => now()->addDay()->setHour(10)->setMinute(0),
        'total_amount' => '350.00',
        'status' => 'pending',
        'source' => 'guest_web',
        'payment_method' => 'gcash',
        'hold_expires_at' => now()->addMinutes(30),
    ]);

    $booking->receipts()->create([
        'image_url' => 'data:image/png;base64,'.base64_encode('receipt'),
        'reference_number' => 'GCASH123456',
        'status' => 'in_review',
    ]);

    $this->actingAs($this->owner)
        ->postJson("/api/v1/clubs/{$this->club->id}/bookings/{$booking->id}/receipt/approve")
        ->assertOk();

    Mail::assertSent(
        CourtFlexMail::class,
        fn (CourtFlexMail $mail): bool => $mail->hasTo('gina@guest.test')
            && str_contains($mail->subjectLine, 'BK-GUEST1'),
    );

    expect($booking->fresh()->status)->toBe('confirmed');
});
