<?php

use App\Models\Court;
use App\Models\CourtImage;
use App\Models\Facility;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\TenantUser;
use App\Models\User;
use App\Models\VenueProfile;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->tenant = Tenant::create([
        'name' => 'The Paddle Co. Court',
        'slug' => 'lapu-lapu-pickleball-club',
        'business_email' => 'hello@paddle.test',
        'status' => 'active',
    ]);

    VenueProfile::create([
        'tenant_id' => $this->tenant->id,
        'tagline' => 'Island pickleball every night',
        'contact_phone' => '0917 555 0210',
        'address' => 'Basak',
        'city' => 'City of Lapu-Lapu',
        'province' => 'Cebu',
    ]);
});

test('a visitor can open a venue page without signing in', function (): void {
    $this->getJson('/api/v1/discovery/clubs/venue/lapu-lapu-pickleball-club')
        ->assertOk()
        ->assertJsonPath('success', true)
        ->assertJsonPath('data.type', 'venue')
        ->assertJsonPath('data.slug', 'lapu-lapu-pickleball-club')
        ->assertJsonPath('data.name', 'The Paddle Co. Court')
        ->assertJsonPath('data.contact_phone', '0917 555 0210')
        ->assertJsonPath('data.me.membership', null)
        ->assertJsonPath('data.me.can_manage', false);
});

test('a court photo stands in for the venue cover visitors see', function (): void {
    VenueProfile::query()->where('tenant_id', $this->tenant->id)->update([
        'latitude' => 10.31,
        'longitude' => 123.98,
    ]);

    $facility = Facility::create([
        'tenant_id' => $this->tenant->id,
        'name' => 'Paddle Hall',
        'slug' => 'paddle-hall',
        'address' => 'Basak',
        'city' => 'City of Lapu-Lapu',
        'is_active' => true,
    ]);

    $court = Court::create([
        'facility_id' => $facility->id,
        'tenant_id' => $this->tenant->id,
        'name' => 'Court One',
        'court_code' => 'C1',
        'court_type' => 'indoor',
        'surface_type' => 'Acrylic',
        'hourly_rate' => 400.00,
        'is_active' => true,
        'status' => 'active',
    ]);

    CourtImage::create(['court_id' => $court->id, 'image_path' => 'courts/cover.jpg', 'sort_order' => 1]);

    // No venue cover uploaded, so the first court photo is used instead.
    $cover = Storage::disk(config('filesystems.upload_disk'))->url('courts/cover.jpg');
    $date = Carbon::now('Asia/Manila')->toDateString();

    $this->getJson('/api/v1/discovery/courts')
        ->assertOk()
        ->assertJsonPath('data.0.cover_url', $cover);

    $this->getJson('/api/v1/discovery/clubs/venue/lapu-lapu-pickleball-club')
        ->assertOk()
        ->assertJsonPath('data.cover_url', $cover)
        ->assertJsonPath('data.courts.0.image_url', $cover);

    $this->getJson("/api/v1/venues/lapu-lapu-pickleball-club/booking-day?date={$date}")
        ->assertOk()
        ->assertJsonPath('data.venue.cover_url', $cover)
        ->assertJsonPath('data.courts.0.image_url', $cover);

    $this->getJson("/api/v1/courts/{$court->id}")
        ->assertOk()
        ->assertJsonPath('data.images.0.url', $cover);
});

test('a venue that is not active stays hidden from visitors', function (): void {
    VenueProfile::query()->where('tenant_id', $this->tenant->id)->update(['status' => 'pending_review']);

    $this->getJson('/api/v1/discovery/clubs/venue/lapu-lapu-pickleball-club')
        ->assertNotFound()
        ->assertJsonPath('message', 'Club not found.');
});

test('a signed-in member of the venue still sees it as manageable', function (): void {
    $this->seed(RolesAndPermissionsSeeder::class);

    $owner = User::create([
        'name' => 'Owner Bea',
        'email' => 'bea@paddle.test',
        'password' => Hash::make('Password123!'),
        'account_status' => 'active',
    ]);

    TenantUser::create([
        'tenant_id' => $this->tenant->id,
        'user_id' => $owner->id,
        'role_id' => Role::where('name', 'owner')->firstOrFail()->id,
        'status' => 'active',
    ]);

    $this->actingAs($owner)
        ->getJson('/api/v1/discovery/clubs/venue/lapu-lapu-pickleball-club')
        ->assertOk()
        ->assertJsonPath('data.me.can_manage', true);
});
