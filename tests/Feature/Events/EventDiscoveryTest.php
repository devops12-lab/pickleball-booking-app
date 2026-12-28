<?php

use App\Models\EventVenue;
use App\Models\OpenPlayGroup;
use App\Models\OpenPlayParticipant;
use App\Models\OpenPlaySession;
use App\Models\PlayerProfile;
use App\Models\Tenant;
use App\Models\Tournament;
use App\Models\TournamentParticipant;
use App\Models\User;
use App\Models\VenueProfile;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(fn () => $this->travelTo('2027-03-10 02:00:00'));

/** @param  array<string, mixed>  $changes */
function listedSession(string $title, array $changes = []): OpenPlaySession
{
    return OpenPlaySession::factory()->create([
        'title' => $title,
        'status' => 'published',
        'access' => 'public',
        'fee' => 0,
        'skill_level' => 'all',
        'starts_at' => '2027-03-12 10:00:00',
        'ends_at' => '2027-03-12 13:00:00',
        ...$changes,
    ]);
}

/** @param  array<string, mixed>  $changes */
function listedTournament(string $name, array $changes = []): Tournament
{
    return Tournament::factory()->create([
        'name' => $name,
        'status' => 'registration',
        'visibility' => 'public',
        'entry_fee' => 0,
        'starts_at' => '2027-03-12 10:00:00',
        ...$changes,
    ]);
}

function venueAt(string $city, float $latitude, float $longitude): Tenant
{
    $tenant = Tenant::factory()->create();
    VenueProfile::query()->updateOrCreate(['tenant_id' => $tenant->id], ['city' => $city, 'latitude' => $latitude, 'longitude' => $longitude, 'status' => 'active']);

    return $tenant;
}

/** @return list<string> */
function foundTitles(object $test, string $query, string $list = 'open-play', string $field = 'title'): array
{
    return array_column($test->getJson("/api/v1/{$list}?page=1&{$query}")->assertOk()->json('data'), $field);
}

it('pages public sessions for a visitor, soonest first', function (): void {
    foreach (range(1, 5) as $day) {
        listedSession("Day {$day}", ['starts_at' => "2027-03-1{$day} 10:00:00", 'ends_at' => "2027-03-1{$day} 12:00:00"]);
    }

    $this->getJson('/api/v1/open-play?page=2&per_page=2')
        ->assertOk()
        ->assertJsonPath('data.0.title', 'Day 3')
        ->assertJsonPath('data.1.title', 'Day 4')
        ->assertJsonPath('meta', ['page' => 2, 'per_page' => 2, 'last_page' => 3, 'total' => 5]);
});

it('returns the whole list, newest first, to an app that sends no page', function (): void {
    listedSession('Older', ['created_at' => now()->subDay()]);
    listedSession('Newer');

    $response = $this->getJson('/api/v1/open-play')->assertOk();

    expect(array_column($response->json('data'), 'title'))->toBe(['Newer', 'Older'])
        ->and($response->json('meta'))->toBeNull();
});

it('narrows sessions by what the player picks', function (string $query, array $expected): void {
    $manila = venueAt('Manila', 14.5995, 120.9842);
    $cebu = venueAt('Cebu City', 10.3157, 123.8854);
    listedSession('Free beginner', ['tenant_id' => $manila->id, 'skill_level' => 'beginner', 'match_format' => 'round_robin']);
    listedSession('Paid advanced', ['tenant_id' => $cebu->id, 'fee' => 150, 'skill_level' => 'advanced', 'play_mode' => 'singles', 'starts_at' => '2027-03-20 10:00:00', 'ends_at' => '2027-03-20 12:00:00']);
    $grouped = listedSession('Grouped', ['tenant_id' => $manila->id, 'skill_level' => 'pro', 'starts_at' => '2027-03-14 10:00:00', 'ends_at' => '2027-03-14 12:00:00']);
    OpenPlayGroup::query()->create(['open_play_session_id' => $grouped->id, 'name' => 'New players', 'sort_order' => 0, 'levels' => ['beginner'], 'match_format' => 'king_of_court']);

    expect(foundTitles($this, $query))->toBe($expected);
})->with([
    'title' => ['search=PAID', ['Paid advanced']],
    'city in search' => ['search=cebu', ['Paid advanced']],
    'a percent sign is only a letter' => ['search=%25', []],
    'level, also inside a group' => ['level=beginner', ['Free beginner', 'Grouped']],
    'format, also inside a group' => ['format=king_of_court', ['Grouped']],
    'round robin' => ['format=round_robin', ['Free beginner']],
    'singles' => ['play_mode=singles', ['Paid advanced']],
    'free' => ['price=free', ['Free beginner', 'Grouped']],
    'paid' => ['price=paid', ['Paid advanced']],
    'dates include the last day' => ['date_from=2027-03-13&date_to=2027-03-14', ['Grouped']],
    'city' => ['city=manila', ['Free beginner', 'Grouped']],
    'near me' => ['lat=10.31&lng=123.88&radius_km=25', ['Paid advanced']],
    'nearest first' => ['lat=10.31&lng=123.88&sort=nearest', ['Paid advanced', 'Free beginner', 'Grouped']],
]);

it('reads a filter day in Philippine time', function (): void {
    // 11:30 PM on March 12 and 12:30 AM on March 13 in Manila.
    listedSession('Late', ['starts_at' => '2027-03-12 15:30:00', 'ends_at' => '2027-03-12 17:00:00']);
    listedSession('After midnight', ['starts_at' => '2027-03-12 16:30:00', 'ends_at' => '2027-03-12 18:00:00']);

    expect(foundTitles($this, 'date_from=2027-03-12&date_to=2027-03-12'))->toBe(['Late']);
});

it('finds a session at a place outside CourtFlex by distance', function (): void {
    $session = listedSession('Village court', ['tenant_id' => null, 'venue_mode' => 'external']);
    EventVenue::query()->create(['event_type' => 'open_play', 'event_id' => $session->id, 'name' => 'Village', 'address' => '1 Village Road', 'city' => 'Davao', 'latitude' => 7.19, 'longitude' => 125.45]);

    $this->getJson('/api/v1/open-play?page=1&lat=7.2&lng=125.45&radius_km=5')
        ->assertOk()
        ->assertJsonPath('data.0.title', 'Village court')
        ->assertJsonPath('data.0.distance_km', 1.1);
});

it('leaves out sessions without a free spot, counting one held for the waitlist', function (): void {
    $full = listedSession('Full', ['max_participants' => 4]);
    OpenPlayParticipant::factory()->count(3)->create(['open_play_session_id' => $full->id, 'status' => 'registered']);
    OpenPlayParticipant::factory()->create(['open_play_session_id' => $full->id, 'status' => 'waitlisted', 'offer_expires_at' => now()->addHour()]);
    $room = listedSession('Room', ['max_participants' => 4]);
    OpenPlayParticipant::factory()->count(3)->create(['open_play_session_id' => $room->id, 'status' => 'registered']);
    OpenPlayParticipant::factory()->create(['open_play_session_id' => $room->id, 'status' => 'cancelled']);

    expect(foundTitles($this, 'open_spots=1'))->toBe(['Room']);
});

it('refuses filters it cannot read', function (string $query, string $field): void {
    $this->getJson("/api/v1/open-play?{$query}")->assertUnprocessable()->assertJsonValidationErrors($field);
})->with([
    ['level=expert', 'level'],
    ['radius_km=5', 'lat'],
    ['date_from=2027-03-14&date_to=2027-03-12', 'date_to'],
    ['page=1&per_page=500', 'per_page'],
]);

it('shows who is playing without anyone who limited their profile', function (): void {
    $session = listedSession('Faces');

    foreach (['Open Player' => 'public', 'Hidden Player' => 'private'] as $name => $visibility) {
        $user = User::factory()->create(['name' => $name]);
        PlayerProfile::query()->updateOrCreate(['user_id' => $user->id], ['display_name' => $name, 'visibility' => $visibility]);
        OpenPlayParticipant::factory()->create(['open_play_session_id' => $session->id, 'user_id' => $user->id, 'status' => 'registered']);
    }

    $faces = $this->getJson('/api/v1/open-play?page=1')->assertOk()->json('data.0.faces');

    expect(array_column($faces, 'name'))->toBe(['Open Player']);
});

it('narrows and pages tournaments the same way', function (string $query, array $expected): void {
    $manila = venueAt('Manila', 14.5995, 120.9842);
    $cebu = venueAt('Cebu City', 10.3157, 123.8854);
    listedTournament('Manila Open', ['tenant_id' => $manila->id, 'venue_id' => $manila->id, 'format' => 'round_robin', 'match_type' => 'singles', 'capacity' => 4, 'max_teams' => 4]);
    $cup = listedTournament('Cebu Cup', ['tenant_id' => $cebu->id, 'venue_id' => $cebu->id, 'format' => 'single_elimination', 'match_type' => 'doubles', 'starts_at' => '2027-03-20 10:00:00']);
    $cup->categories()->create(['name' => 'Novice', 'sort_order' => 0, 'match_type' => 'doubles', 'gender_rule' => 'open', 'levels' => ['novice'], 'format' => 'double_elimination', 'capacity' => 8, 'entry_fee' => 300]);
    $open = Tournament::query()->where('name', 'Manila Open')->sole();

    foreach (User::factory()->count(4)->create() as $user) {
        TournamentParticipant::query()->create(['tournament_id' => $open->id, 'user_id' => $user->id, 'status' => 'registered']);
    }

    expect(foundTitles($this, $query, 'tournaments', 'name'))->toBe($expected);
})->with([
    'all, soonest first' => ['', ['Manila Open', 'Cebu Cup']],
    'name' => ['search=cup', ['Cebu Cup']],
    'format of a division' => ['format=double_elimination', ['Cebu Cup']],
    'format the divisions replaced' => ['format=single_elimination', []],
    'match type' => ['match_type=singles', ['Manila Open']],
    'level' => ['level=pro', ['Manila Open']],
    'free' => ['price=free', ['Manila Open']],
    'paid through a division' => ['price=paid', ['Cebu Cup']],
    'open spots' => ['open_spots=1', ['Cebu Cup']],
    'near me' => ['lat=14.6&lng=120.98&radius_km=20', ['Manila Open']],
    'dates' => ['date_from=2027-03-15', ['Cebu Cup']],
]);

it('counts tournaments at each stage whatever stage is shown', function (): void {
    listedTournament('Open one');
    listedTournament('Open two');
    listedTournament('Running', ['status' => 'in_progress']);
    listedTournament('Called off', ['status' => 'cancelled']);

    $this->getJson('/api/v1/tournaments?page=1&status=in_progress')
        ->assertOk()
        ->assertJsonPath('meta.total', 1)
        ->assertJsonPath('meta.counts', ['registration' => 2, 'in_progress' => 1, 'completed' => 0]);
});
