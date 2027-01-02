<?php

use App\Models\Booking;
use App\Models\Court;
use App\Models\Facility;
use App\Models\FeedPost;
use App\Models\GameMatch;
use App\Models\OpenPlaySession;
use App\Models\Tenant;
use App\Models\User;
use App\Models\VenueProfile;
use App\Support\PublicPlayer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

function addressableVenue(): Tenant
{
    $venue = Tenant::factory()->create(['name' => 'Smash Courts', 'slug' => 'smash-courts']);
    VenueProfile::create(['tenant_id' => $venue->id, 'status' => 'active', 'city' => 'Cebu City', 'latitude' => 10.3, 'longitude' => 123.9]);

    return $venue;
}

function addressableSession(array $with = []): OpenPlaySession
{
    return OpenPlaySession::factory()->published()->create([
        'tenant_id' => (Tenant::query()->where('slug', 'smash-courts')->first() ?? addressableVenue())->id,
        'title' => 'Friday Night Dinks', 'access' => 'public', 'visibility' => 'public',
        'starts_at' => now()->addDay(), 'ends_at' => now()->addDay()->addHours(2), ...$with,
    ]);
}

test('new records get an address that says what they are but not how many there are', function (): void {
    $venue = addressableVenue();
    $court = Court::factory()->create(['facility_id' => Facility::factory()->create(['tenant_id' => $venue->id]), 'name' => 'Court 1']);
    $session = addressableSession();

    $booking = Booking::factory()->create(['court_id' => $court->id, 'tenant_id' => $venue->id]);
    $player = User::factory()->create();

    expect($session->publicPath())->toMatch('#^/sessions/friday-night-dinks-[a-z0-9]{6}$#')
        ->and($court->publicPath())->toMatch('#^/courts/smash-courts-court-1-[a-z0-9]{6}$#')
        ->and($booking->publicPath())->toMatch('#^/bookings/bkg-[a-z0-9]{12}$#')
        ->and(GameMatch::query()->create(['match_type' => 'singles', 'category' => 'casual', 'format' => ['target' => 11, 'win_by' => 2, 'best_of' => 1, 'scoring' => 'rally'], 'status' => 'scheduled', 'scorer_id' => $player->id, 'created_by' => $player->id])->publicPath())->toMatch('#^/matches/mtc-[a-z0-9]{12}$#')
        ->and($player->publicPath())->toMatch('#^/players/usr-[a-z0-9]{12}$#')
        ->and(FeedPost::factory()->create()->publicPath())->toMatch('#^/feed/pst-[a-z0-9]{12}$#');
});

test('an address is never read as a number, even when the title is one', function (string $title): void {
    $session = addressableSession(['title' => $title]);

    expect(ctype_digit($session->slug))->toBeFalse()
        ->and($session->slug)->not->toStartWith('-');
    $this->getJson("/api/v1/open-play/{$session->slug}")->assertOk()->assertJsonPath('data.id', (string) $session->id);
})->with(['2026', '練習', '!!!', str_repeat('Long name ', 20)]);

test('a renamed session keeps its address', function (): void {
    $session = addressableSession();
    $address = $session->slug;

    $session->update(['title' => 'Saturday Smash']);

    expect($session->fresh()->slug)->toBe($address);
});

test('a page opens by its address and by its old number', function (): void {
    $venue = addressableVenue();
    $court = Court::factory()->create(['facility_id' => Facility::factory()->create(['tenant_id' => $venue->id])]);
    $session = addressableSession();
    $post = FeedPost::factory()->platform()->create();

    foreach ([
        ['/api/v1/open-play/', $session, $session->slug], ['/api/v1/courts/', $court, $court->slug], ['/api/v1/feed/', $post, $post->public_id],
    ] as [$route, $record, $address]) {
        foreach ([$address, $record->id] as $key) {
            $this->getJson($route.$key)->assertOk()
                ->assertJsonPath('data.id', (string) $record->id)
                ->assertJsonPath('data.public_path', $record->publicPath());
        }
        $this->getJson("{$route}{$record->id}abc")->assertNotFound();
    }

    $this->getJson('/api/v1/feed/options')->assertUnauthorized();
});

test('an address opens nothing its number would not', function (): void {
    $owner = User::factory()->create(['email_verified_at' => now()]);
    $stranger = User::factory()->create(['email_verified_at' => now()]);
    $court = Court::factory()->create();
    $booking = Booking::factory()->create(['user_id' => $owner->id, 'court_id' => $court->id, 'tenant_id' => $court->tenant_id]);
    $private = addressableSession(['access' => 'private', 'visibility' => 'private']);
    $post = FeedPost::factory()->create(['visibility' => 'members']);

    $this->getJson("/api/v1/open-play/{$private->slug}")->assertNotFound();
    $this->getJson("/api/v1/feed/{$post->public_id}")->assertNotFound();
    $this->getJson("/api/v1/bookings/{$booking->public_id}")->assertUnauthorized();

    foreach ([$booking->public_id, $booking->id] as $key) {
        expect($this->actingAs($stranger, 'sanctum')->getJson("/api/v1/bookings/{$key}")->status())->toBeIn([403, 404]);
    }
});

test('a player opens by address, and one who limited their profile gives none away', function (): void {
    $viewer = User::factory()->create(['email_verified_at' => now()]);
    $player = User::factory()->create();

    $this->actingAs($viewer, 'sanctum');
    $this->getJson("/api/v1/players/{$player->public_id}/stats")->assertOk()
        ->assertJsonPath('data.player.id', (string) $player->id)
        ->assertJsonPath('data.player.public_path', $player->publicPath());
    $this->getJson('/api/v1/players/usr-nobody/stats')->assertNotFound();

    $player->playerProfile()->updateOrCreate([], ['display_name' => 'Pia', 'visibility' => 'private']);
    expect(PublicPlayer::card($player->fresh())['public_path'])->toBeNull();
});

test('older records are given an address once, without looking changed', function (): void {
    $session = addressableSession();
    $kept = User::factory()->create();
    DB::table('open_play_sessions')->where('id', $session->id)->update(['slug' => null, 'updated_at' => '2026-01-01 00:00:00']);
    DB::table('users')->where('id', '!=', $kept->id)->update(['public_id' => null]);

    // Until then, the number stands in.
    expect($session->fresh()->publicPath())->toBe("/sessions/{$session->id}");

    $this->artisan('addresses:fill')->assertSuccessful();
    $address = $session->fresh()->slug;
    $this->artisan('addresses:fill')->assertSuccessful();

    expect($address)->toStartWith('friday-night-dinks-')
        ->and($session->fresh()->slug)->toBe($address)
        ->and($session->fresh()->updated_at->toDateString())->toBe('2026-01-01')
        ->and($kept->fresh()->public_id)->toBe($kept->public_id)
        ->and(User::query()->whereNull('public_id')->count())->toBe(0)
        ->and(User::query()->distinct()->count('public_id'))->toBe(User::query()->count());
});

test('shared links and cards use the address, also when asked by number', function (): void {
    config(['app.frontend_url' => 'https://play.test']);
    $session = addressableSession();

    $this->get("/share/preview/sessions/{$session->id}/report")->assertOk()
        ->assertSee("https://play.test/sessions/{$session->slug}/report")
        ->assertDontSee("/sessions/{$session->id}/");
});

test('the sitemap lists court pages that open, and no hidden ones', function (): void {
    config(['app.frontend_url' => 'https://play.test']);
    $venue = addressableVenue();
    $facility = Facility::factory()->create(['tenant_id' => $venue->id]);
    $open = Court::factory()->create(['facility_id' => $facility]);
    $closed = Court::factory()->create(['facility_id' => $facility, 'is_active' => false]);

    $this->get('/share/sitemap.xml')->assertOk()
        ->assertSee("https://play.test/courts/{$open->slug}")
        ->assertDontSee($closed->slug);
    $this->getJson("/api/v1/courts/{$open->slug}")->assertOk();
});
