<?php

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
use App\Support\Compat\PlayerBookingView;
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
        'name' => 'Duration Test Club',
        'slug' => 'duration-test',
        'business_email' => 'duration@courtflex.test',
        'status' => 'active',
    ]);

    $this->owner = User::create([
        'name' => 'Owner',
        'email' => 'owner@duration.test',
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
        'name' => 'Player',
        'email' => 'player@duration.test',
        'password' => Hash::make('Password123!'),
        'account_status' => 'active',
        'email_verified_at' => now(),
    ]);

    PlayerProfile::create(['user_id' => $this->player->id, 'display_name' => 'Player']);

    $facility = Facility::create([
        'tenant_id' => $this->club->id,
        'name' => 'Test Arena',
        'slug' => 'test-arena',
        'address' => '1 Test St',
        'city' => 'Manila',
        'is_active' => true,
    ]);

    $this->court = Court::create([
        'tenant_id' => $this->club->id,
        'facility_id' => $facility->id,
        'name' => 'Court 1',
        'hourly_rate' => 200,
        'is_active' => true,
    ]);

    VenueProfile::create([
        'tenant_id' => $this->club->id,
        'address' => '1 Test St',
        'city' => 'Manila',
        'province' => 'Metro Manila',
        'latitude' => 14.6,
        'longitude' => 121.0,
        'timezone' => 'Asia/Manila',
        'status' => 'active',
        'settings' => ['allow_online_booking' => true],
    ]);

    TenantPaymentMethod::create([
        'tenant_id' => $this->club->id,
        'name' => 'Cash',
        'type' => 'cash',
        'is_active' => true,
        'sort_order' => 1,
    ]);

    foreach (range(0, 6) as $weekday) {
        CourtOperatingHour::create([
            'court_id' => $this->court->id,
            'day_of_week' => $weekday,
            'open_time' => '06:00:00',
            'close_time' => '22:00:00',
            'is_closed' => false,
        ]);
    }
});

test('a 4-hour booking from 6:00 AM to 10:00 AM calculates as 4 hours, not 5', function (): void {
    $start = now('Asia/Manila')->addDay()->setTime(6, 0, 0);
    $end = $start->copy()->addHours(4); // 10:00 AM

    $booking = Booking::create([
        'tenant_id' => $this->club->id,
        'court_id' => $this->court->id,
        'user_id' => $this->player->id,
        'created_by' => $this->player->id,
        'booking_reference' => 'BK-DUR4HR',
        'starts_at' => $start->setTimezone('UTC'),
        'ends_at' => $end->setTimezone('UTC'),
        'total_amount' => '800.00',
        'status' => 'confirmed',
        'source' => 'player_app',
        'payment_method' => 'pay_at_court',
    ]);

    $view = PlayerBookingView::view($booking->fresh(), (string) $this->player->id);

    expect($view['duration_minutes'])->toBe(240)
        ->and($view['duration_minutes'] / 60)->toBe(4);
});

test('the compat booking endpoint creates a 4-hour booking with correct total', function (): void {
    $start = now('Asia/Manila')->addDay()->setTime(6, 0, 0);

    $response = $this->actingAs($this->player)
        ->postJson('/api/v1/bookings', [
            'court_id' => $this->court->id,
            'starts_at' => $start->toIso8601String(),
            'duration_minutes' => 240,
            'payment_method' => 'pay_at_court',
            'expected_total' => '800.00',
        ])
        ->assertCreated();

    $booking = Booking::latest()->first();

    // 4 hours × ₱200/hr = ₱800
    expect((float) $booking->total_amount)->toBe(800.0);

    // The view must also report 240 minutes
    $view = PlayerBookingView::view($booking->fresh(), (string) $this->player->id);
    expect($view['duration_minutes'])->toBe(240);
});

test('the compat quote endpoint returns 240 duration_minutes for a 4-hour booking', function (): void {
    $start = now('Asia/Manila')->addDay()->setTime(6, 0, 0);

    $response = $this->actingAs($this->player)
        ->getJson('/api/v1/bookings/quote?'.http_build_query([
            'court_id' => $this->court->id,
            'starts_at' => $start->toIso8601String(),
            'duration_minutes' => 240,
        ]))
        ->assertOk();

    expect($response->json('data.duration_minutes'))->toBe(240)
        ->and((float) $response->json('data.total'))->toBe(800.0);
});
