<?php

use App\Models\Court;
use App\Models\Facility;
use App\Models\GeoLocation;
use App\Models\OpenPlaySession;
use App\Models\Tenant;
use App\Models\VenueProfile;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(RolesAndPermissionsSeeder::class);
});

/** A country → region → province → city → barangay chain, as the geo tables store it. */
function seedVenueGeoChain(): GeoLocation
{
    $rows = [
        ['id' => 'ph', 'code' => 'PH', 'name' => 'Philippines', 'parent_id' => null, 'level' => 'country'],
        ['id' => 'reg-4a', 'code' => '04', 'name' => 'CALABARZON', 'parent_id' => 'ph', 'level' => 'region'],
        ['id' => 'prov-quezon', 'code' => '0456', 'name' => 'Quezon', 'parent_id' => 'reg-4a', 'level' => 'province'],
        ['id' => 'city-mauban', 'code' => '045621', 'name' => 'Mauban', 'parent_id' => 'prov-quezon', 'level' => 'city'],
        ['id' => 'brgy-daungan', 'code' => '045621001', 'name' => 'Daungan', 'parent_id' => 'city-mauban', 'level' => 'barangay'],
    ];

    foreach ($rows as $row) {
        GeoLocation::create($row);
    }

    return GeoLocation::find('brgy-daungan');
}

function venueWithProfile(array $profileAttributes = []): OpenPlaySession
{
    $tenant = Tenant::factory()->create();
    Facility::create([
        'tenant_id' => $tenant->id,
        'name' => $tenant->name.' Main',
        'slug' => $tenant->slug.'-main',
        'address' => '1 Court Rd.',
        'city' => 'Mauban',
        'state' => 'Quezon',
        'is_active' => true,
    ]);
    VenueProfile::create(array_merge([
        'tenant_id' => $tenant->id,
        'address' => 'Rizal St., Daungan',
        'city' => 'Mauban',
        'province' => 'Quezon',
        'latitude' => 14.0583,
        'longitude' => 121.5814,
    ], $profileAttributes));

    return OpenPlaySession::factory()->published()->create(['tenant_id' => $tenant->id]);
}

test('unauthenticated visitors get the venue location on the public open play details', function (): void {
    seedVenueGeoChain();
    $session = venueWithProfile(['barangay_id' => 'brgy-daungan']);

    $response = $this->getJson("/api/v1/public/open-play/{$session->id}");

    $response->assertOk()
        ->assertJsonPath('data.venue.name', $session->tenant->name)
        ->assertJsonPath('data.venue.address', 'Rizal St., Daungan')
        ->assertJsonPath('data.venue.barangay', 'Daungan')
        ->assertJsonPath('data.venue.city', 'Mauban')
        ->assertJsonPath('data.venue.province', 'Quezon')
        ->assertJsonPath('data.venue.country', 'Philippines')
        ->assertJsonPath('data.venue.latitude', 14.0583)
        ->assertJsonPath('data.venue.longitude', 121.5814);

    $mapUrl = $response->json('data.venue.map_url');
    expect($mapUrl)->toStartWith('https://www.google.com/maps/search/?api=1&query=14.0583%2C121.5814');
});

test('an address-only venue still produces a map url and null coordinates', function (): void {
    $session = venueWithProfile(['latitude' => null, 'longitude' => null]);

    $response = $this->getJson("/api/v1/public/open-play/{$session->id}");

    $response->assertOk()
        ->assertJsonPath('data.venue.latitude', null)
        ->assertJsonPath('data.venue.longitude', null);

    $mapUrl = $response->json('data.venue.map_url');
    expect($mapUrl)->toContain(rawurlencode('Rizal St., Daungan'));
});

test('a venue without a profile renders the details page with null location fields', function (): void {
    $session = OpenPlaySession::factory()->published()->create();

    $response = $this->getJson("/api/v1/public/open-play/{$session->id}");

    $response->assertOk()
        ->assertJsonPath('data.venue.address', null)
        ->assertJsonPath('data.venue.map_url', null);
});

test('draft and unpublished sessions stay hidden from public visitors', function (): void {
    $draft = OpenPlaySession::factory()->create(['status' => 'draft']);
    $this->getJson("/api/v1/public/open-play/{$draft->id}")->assertNotFound();

    $pending = OpenPlaySession::factory()->published()->create(['status' => 'pending_approval']);
    $this->getJson("/api/v1/public/open-play/{$pending->id}")->assertNotFound();
});

test('the public listing shows only future published sessions and excludes drafts', function (): void {
    $listed = venueWithProfile();
    $draft = OpenPlaySession::factory()->create(['status' => 'draft']);
    $past = OpenPlaySession::factory()->published()->create([
        'starts_at' => now()->subDay(),
        'ends_at' => now()->subHours(22),
    ]);

    $response = $this->getJson('/api/v1/public/open-play');

    $response->assertOk()->assertJsonPath('success', true);

    $ids = collect($response->json('data'))->pluck('id');

    expect($ids)->toContain((string) $listed->id)
        ->and($ids)->not->toContain((string) $draft->id)
        ->and($ids)->not->toContain((string) $past->id);
});

test('venue contacts and private fields never reach the public payload', function (): void {
    seedVenueGeoChain();
    $session = venueWithProfile(['barangay_id' => 'brgy-daungan', 'contact_phone' => '0917 555 0101']);

    $response = $this->getJson("/api/v1/public/open-play/{$session->id}");

    $response->assertOk();

    $payload = $response->json('data.venue');

    expect($payload)->not->toHaveKey('contact_phone')
        ->and($payload)->not->toHaveKey('contact_email')
        ->and(json_encode($response->json('data')))->not->toContain('0917 555 0101');
});

test('participation actions on a public session still require authentication', function (): void {
    $session = venueWithProfile();

    $this->postJson("/api/v1/open-play/{$session->id}/register")->assertUnauthorized();
    $this->postJson("/api/v1/open-play/{$session->id}/withdraw")->assertUnauthorized();
});

test('the session courts and their names stay in the public payload for the map card', function (): void {
    $session = venueWithProfile();

    $response = $this->getJson("/api/v1/public/open-play/{$session->id}");

    $response->assertOk();

    $courtNames = collect($response->json('data.courts'))->pluck('name')->all();

    expect($courtNames)->toBe([Court::find($session->court_id)->name]);
});
