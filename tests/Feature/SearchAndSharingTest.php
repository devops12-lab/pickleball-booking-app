<?php

use App\Models\Club;
use App\Models\Court;
use App\Models\Facility;
use App\Models\FeedPost;
use App\Models\OpenPlaySession;
use App\Models\SubscriptionPlan;
use App\Models\Tenant;
use App\Models\TenantSubscription;
use App\Models\Tournament;
use App\Models\VenueProfile;
use App\Services\Seo\Sitemap;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    config(['app.frontend_url' => 'https://play.test/']);
});

function searchableVenue(array $tenant = [], array $profile = []): Tenant
{
    $venue = Tenant::factory()->create(['name' => 'Smash Courts', 'slug' => 'smash-courts', ...$tenant]);
    VenueProfile::create([
        'tenant_id' => $venue->id, 'status' => 'active', 'city' => 'Cebu City', 'province' => 'Cebu',
        'latitude' => 10.3, 'longitude' => 123.9, ...$profile,
    ]);

    return $venue;
}

function searchableSession(array $with = []): OpenPlaySession
{
    $venue = Tenant::query()->where('slug', 'smash-courts')->first() ?? searchableVenue();

    return OpenPlaySession::factory()->published()->create([
        'tenant_id' => $venue->id, 'title' => 'Sunday Social', 'access' => 'public', 'visibility' => 'public',
        'slug' => 'sunday-'.uniqid(), 'starts_at' => now()->addDay(), 'ends_at' => now()->addDay()->addHours(2), ...$with,
    ]);
}

function searchableTournament(array $with = []): Tournament
{
    $venue = Tenant::query()->where('slug', 'smash-courts')->first() ?? searchableVenue();

    return Tournament::factory()->create(['tenant_id' => $venue->id, 'name' => 'Cebu Cup', 'visibility' => 'public', ...$with]);
}

/** @return list<string> */
function sitemapAddresses(): array
{
    Cache::forget(Sitemap::CACHE_KEY);
    preg_match_all('#<loc>(.+?)</loc>#', (string) test()->get('/share/sitemap.xml')->assertOk()->getContent(), $found);

    return $found[1];
}

test('the sitemap lists public venues, sessions and tournaments with the day each changed', function (): void {
    Carbon::setTestNow('2026-05-01 08:00:00');
    searchableVenue(profile: ['tagline' => 'Old']);
    Carbon::setTestNow('2026-05-03 08:00:00');
    VenueProfile::query()->first()->update(['tagline' => 'New']);
    $session = searchableSession();
    searchableTournament(['slug' => 'cebu-cup']);
    $finished = searchableTournament(['slug' => 'last-year', 'status' => 'completed']);

    $response = $this->get('/share/sitemap.xml')->assertOk();

    expect($response->headers->get('Content-Type'))->toContain('application/xml')
        ->and($response->headers->getCookies())->toBe([])
        ->and($response->getContent())
        ->toContain('<url><loc>https://play.test/venues/smash-courts</loc><lastmod>2026-05-03T08:00:00+00:00</lastmod></url>')
        ->toContain("<loc>https://play.test/sessions/{$session->slug}</loc><lastmod>2026-05-03")
        ->toContain('<loc>https://play.test/tournaments/cebu-cup</loc>')
        ->toContain("<loc>https://play.test/tournaments/{$finished->slug}</loc>")
        ->toContain('<url><loc>https://play.test/courts</loc></url>');
});

test('the sitemap leaves out everything a visitor cannot find', function (): void {
    searchableVenue();
    searchableVenue(['slug' => 'waiting'], ['status' => 'pending_review']);
    searchableVenue(['slug' => 'closed'], ['status' => 'suspended']);
    Tenant::factory()->create(['slug' => 'no-profile']);
    $unpaid = searchableVenue(['slug' => 'unpaid']);
    $plan = SubscriptionPlan::query()->create(['name' => 'Pro', 'slug' => 'pro', 'price' => 0, 'billing_interval' => 'month']);
    TenantSubscription::query()->create([
        'tenant_id' => $unpaid->id, 'subscription_plan_id' => $plan->id, 'billing_interval' => 'month',
        'status' => 'expired', 'starts_at' => now()->subYear(), 'current_period_end' => now()->subDay(),
    ]);

    foreach ([
        ['access' => 'private'], ['access' => 'unlisted'], ['status' => 'draft'], ['status' => 'cancelled'],
        ['status' => 'pending_approval'], ['court_request_status' => 'pending'],
        ['starts_at' => now()->subDays(2), 'ends_at' => now()->subDay()],
    ] as $hidden) {
        searchableSession($hidden);
    }

    searchableTournament(['visibility' => 'private']);
    searchableTournament(['visibility' => 'unlisted']);
    searchableTournament(['status' => 'cancelled']);
    Club::factory()->create();

    $found = array_filter(sitemapAddresses(), fn (string $url): bool => preg_match('#/(venues|sessions|tournaments|clubs)/#', $url) === 1);

    expect(array_values($found))->toBe(['https://play.test/venues/smash-courts']);
});

test('the sitemap is kept for a while instead of being built for every visit', function (): void {
    searchableVenue();
    $this->get('/share/sitemap.xml')->assertOk();
    DB::enableQueryLog();
    DB::flushQueryLog();

    $this->get('/share/sitemap.xml')->assertOk();

    expect(collect(DB::getQueryLog())->filter(fn (array $q): bool => str_contains($q['query'], 'tenants')))->toBeEmpty();
});

test('a shared session shows its name, time, place and picture', function (): void {
    searchableVenue(profile: ['cover_url' => '/storage/venues/cover.jpg']);
    $session = searchableSession(['starts_at' => '2027-01-03 10:00:00', 'ends_at' => '2027-01-03 12:00:00', 'description' => 'Bring water.']);

    $this->get("/share/preview/sessions/{$session->id}")->assertOk()
        ->assertSee('<title>Sunday Social — Open Play | CourtFlex</title>', false)
        ->assertSee('content="Sun, Jan 3 at 6:00 PM, Smash Courts. Bring water."', false)
        ->assertSee('<meta property="og:image" content="https://play.test/storage/venues/cover.jpg" />', false)
        ->assertSee('<link rel="canonical" href="https://play.test/sessions/'.$session->slug.'" />', false)
        ->assertDontSee('http-equiv', false)
        ->assertCookieMissing(config('session.cookie'));
});

test('each kind of public page has a card of its own', function (): void {
    $venue = searchableVenue();
    $court = Court::factory()->create(['facility_id' => Facility::factory()->create(['tenant_id' => $venue->id]), 'name' => 'Court One']);
    searchableTournament(['slug' => 'cebu-cup']);
    $session = searchableSession(['slug' => 'sunday-live']);
    Club::factory()->create(['slug' => 'dinkers', 'name' => 'Dinkers']);
    $post = FeedPost::factory()->platform()->create(['title' => 'New courts open']);

    foreach ([
        '' => 'Book Pickleball Courts',
        'courts' => 'Find Pickleball Courts | CourtFlex',
        'venues/smash-courts' => 'Smash Courts — Cebu City, Cebu | CourtFlex',
        'venues/smash-courts/book' => 'Smash Courts — Cebu City, Cebu | CourtFlex',
        "courts/{$court->id}" => 'Court One at Smash Courts | CourtFlex',
        'tournaments/cebu-cup' => 'Cebu Cup — Pickleball Tournament | CourtFlex',
        'tournaments/cebu-cup/bracket' => 'Cebu Cup — Live Bracket | CourtFlex',
        "live/{$session->slug}" => 'Sunday Social — Live Open Play | CourtFlex',
        "open-play/{$session->slug}/matches" => 'Sunday Social — Live Open Play | CourtFlex',
        'clubs/community/dinkers' => 'Dinkers | CourtFlex',
        "feed/{$post->id}" => 'New courts open | CourtFlex',
        'home' => 'Book Pickleball Courts',
    ] as $path => $title) {
        $this->get("/share/preview/{$path}")->assertOk()->assertSee($title);
    }
});

test('a card never says more than a visitor could see', function (): void {
    searchableVenue(['slug' => 'waiting', 'name' => 'Secret Place'], ['status' => 'pending_review']);
    $venue = searchableVenue();
    $private = searchableSession(['title' => 'Secret Place', 'access' => 'private', 'visibility' => 'private']);
    $draft = searchableSession(['title' => 'Secret Place', 'status' => 'draft']);
    $waiting = searchableSession(['title' => 'Secret Place', 'status' => 'pending_approval']);
    $tournament = searchableTournament(['name' => 'Secret Place', 'visibility' => 'private']);
    $club = Club::factory()->create(['name' => 'Secret Place', 'status' => 'pending']);
    $members = FeedPost::factory()->create(['title' => 'Secret Place', 'visibility' => 'members']);
    $hidden = FeedPost::factory()->hidden()->create(['title' => 'Secret Place']);

    foreach ([
        'venues/waiting', "sessions/{$private->id}", "sessions/{$draft->id}", "sessions/{$waiting->id}", "live/{$private->slug}",
        "tournaments/{$tournament->slug}", "tournaments/{$tournament->slug}/bracket", "clubs/community/{$club->slug}",
        "feed/{$members->id}", "feed/{$hidden->id}", 'sessions/999999', 'sessions/abc', 'courts/999999', 'venues/nowhere',
    ] as $path) {
        $this->get("/share/preview/{$path}")->assertNotFound()->assertDontSee('Secret Place')->assertDontSee('og:title', false);
    }

    $this->get("/share/preview/venues/{$venue->slug}")->assertDontSee($venue->business_email)->assertDontSee((string) $venue->business_phone);
});

test('a link-only event has a card only for its whole link, and stays out of search', function (): void {
    $session = searchableSession(['access' => 'unlisted', 'visibility' => 'unlisted']);
    $session->forceFill(['share_token' => 'right-token'])->save();
    $tournament = searchableTournament(['visibility' => 'unlisted', 'slug' => 'quiet-cup']);
    $tournament->forceFill(['share_token' => 'right-token'])->save();

    foreach (["sessions/{$session->slug}", "live/{$session->slug}", 'tournaments/quiet-cup'] as $path) {
        $this->get("/share/preview/{$path}")->assertNotFound();
        $this->get("/share/preview/{$path}?token=wrong")->assertNotFound();
        $this->get("/share/preview/{$path}?token[]=right-token")->assertNotFound();
        $this->get("/share/preview/{$path}?token=right-token")->assertOk()
            ->assertSee('noindex', false)
            ->assertDontSee('rel="canonical"', false)
            ->assertSee("https://play.test/{$path}?token=right-token");
    }
});

test('what people type cannot add code to a card', function (): void {
    $session = searchableSession(['title' => '"><script>alert(1)</script>', 'description' => "Line one\n<img src=x onerror=alert(2)>"]);

    $this->get("/share/preview/sessions/{$session->id}")->assertOk()
        ->assertDontSee('<script>', false)
        ->assertDontSee('<img', false);
});

test('a cancelled session says so', function (): void {
    $session = searchableSession(['status' => 'cancelled']);

    $this->get("/share/preview/sessions/{$session->id}")->assertOk()->assertSee('content="Cancelled. ', false);
});
