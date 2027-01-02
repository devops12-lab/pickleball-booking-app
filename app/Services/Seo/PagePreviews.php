<?php

namespace App\Services\Seo;

use App\Models\Club;
use App\Models\Court;
use App\Models\OpenPlaySession;
use App\Models\Tenant;
use App\Models\Tournament;
use App\Services\FileUploadService;
use App\Services\OpenPlay\ShareService;
use App\Support\Compat\CompetitionView;
use App\Support\Compat\Contract;
use App\Support\Compat\FeedView;
use App\Support\Events\EventRef;
use App\Support\EventVisibility;
use App\Support\FeedAccess;
use Illuminate\Support\Str;

/**
 * What a shared link shows in a chat or on social media. The apps that draw
 * those cards can't run the player app, so this says the same as the page would
 * to someone who isn't signed in, and never more.
 */
class PagePreviews
{
    private const string SITE = 'CourtFlex';

    private const string DEFAULT_TITLE = 'CourtFlex | Book Pickleball Courts, Join Games & Discover Tournaments';

    private const string DEFAULT_DESCRIPTION = 'Discover pickleball courts, book playing sessions, join open play, and explore tournaments with CourtFlex. Connect with players, clubs, and sports facilities on one platform.';

    private const int LONGEST_DESCRIPTION = 300;

    /**
     * The same words as `resolveRouteSeo` in the player app.
     *
     * @var array<string, array{0: string, 1: string}>
     */
    private const array FIXED = [
        '/courts' => ['Find Pickleball Courts', 'Browse public pickleball venues and courts across the Philippines. Filter by city, indoor or outdoor surface, operating hours, and book available time slots online.'],
        '/sessions' => ['Pickleball Open Play Sessions', 'Join upcoming pickleball open play sessions near you. Filter by skill level and venue, register online, and play in managed rotation queues on CourtFlex.'],
        '/tournaments' => ['Pickleball Tournaments', 'Explore public pickleball tournaments on CourtFlex. Follow single-elimination, round-robin, and pool-knockout draws, schedules, and live results.'],
        '/rankings' => ['Pickleball Rankings & Leaderboards', 'View official CourtFlex pickleball rankings for singles and doubles across barangay, city, province, and Philippines leaderboards.'],
        '/feed' => ['Pickleball Community Feed', 'News, open play, tournaments and court offers from pickleball players, clubs and venues across the Philippines.'],
        '/join' => ['For Court Owners & Organizers', 'Bring your pickleball venue or community club to CourtFlex. Manage online court bookings, open play queues, club memberships, and tournaments.'],
        '/join/owner' => ['Register Your Pickleball Venue', 'Register your pickleball venue on CourtFlex to list courts, manage schedules and pricing, accept online payments, and coordinate facility staff.'],
        '/join/organizer' => ['Become a Pickleball Organizer', 'Apply as a CourtFlex organizer to create community pickleball clubs, host open play sessions with live queues, and run tournaments.'],
        '/privacy-policy' => ['Privacy Policy', 'How CourtFlex collects, uses and protects the information of players, venues and organizers.'],
        '/terms-and-conditions' => ['Terms & Conditions', 'The terms for using CourtFlex to book courts, join open play and enter tournaments.'],
    ];

    /** @var list<string> */
    private const array SESSION_RELATIONS = ['tenant.venueProfile', 'externalVenue', 'participants'];

    /** Pages whose address looks like an event's but opens something else. */
    private const array NOT_AN_ID = ['new'];

    public function __construct(
        private readonly ShareService $shares,
        private readonly FileUploadService $files,
    ) {}

    /**
     * The card for one address, or null when a visitor would find nothing there.
     *
     * @return array{title: string, description: string, image: string, url: string, is_indexable: bool}|null
     */
    public function for(string $path, ?string $token = null): ?array
    {
        $path = '/'.trim($path, '/');

        if (isset(self::FIXED[$path])) {
            return $this->card(self::FIXED[$path][0], self::FIXED[$path][1], $path);
        }

        $parts = explode('/', trim($path, '/'));

        if (count($parts) < 2 || in_array($parts[1], self::NOT_AN_ID, true)) {
            return $this->general($path);
        }

        return match (true) {
            $parts[0] === 'venues' => $this->venue($parts[1]),
            $parts[0] === 'clubs' && $parts[1] === 'venue' && isset($parts[2]) => $this->venue($parts[2]),
            $parts[0] === 'clubs' && $parts[1] === 'community' && isset($parts[2]) => $this->club($parts[2]),
            $parts[0] === 'courts' => $this->court($parts[1]),
            $parts[0] === 'sessions' => $this->session($parts[1], $path, $token),
            $parts[0] === 'tournaments' => $this->tournament($parts[1], $path, $token),
            $parts[0] === 'live', $parts[0] === 'open-play' && ($parts[2] ?? '') === 'matches' && count($parts) === 3 => $this->liveSession($parts[1], $path, $token),
            $parts[0] === 'feed' => $this->post($parts[1]),
            default => $this->general($path),
        };
    }

    /**
     * Sign-in, account and other pages that say nothing about anyone.
     *
     * @return array{title: string, description: string, image: string, url: string, is_indexable: bool}
     */
    private function general(string $path): array
    {
        return $this->card(self::DEFAULT_TITLE, self::DEFAULT_DESCRIPTION, $path, isIndexable: $path === '/');
    }

    /**
     * @return array{title: string, description: string, image: string, url: string, is_indexable: bool}|null
     */
    private function venue(string $slug): ?array
    {
        $venue = Tenant::query()->with(['venueProfile', 'subscription'])->where('slug', $slug)->first();

        if ($venue === null || ! Contract::isPublicVenue($venue)) {
            return null;
        }

        $club = Contract::club($venue);
        $place = $this->place($club['city'], $club['province']);

        return $this->card(
            $place === '' ? $club['name'] : "{$club['name']} — {$place}",
            $club['description'] ?: $club['tagline'] ?: "Book pickleball courts and view upcoming open play sessions at {$club['name']}".($place === '' ? '' : " in {$place}").' on CourtFlex.',
            "/venues/{$venue->slug}",
            Contract::venueCover($venue) ?? $club['logo_url'],
        );
    }

    /**
     * @return array{title: string, description: string, image: string, url: string, is_indexable: bool}|null
     */
    private function club(string $slug): ?array
    {
        $club = Club::query()->where('slug', $slug)->first();

        if ($club === null || ($club->status ?: 'active') !== 'active') {
            return null;
        }

        $place = $this->place((string) $club->city, (string) $club->province);

        return $this->card(
            $place === '' ? (string) $club->name : "{$club->name} — {$place}",
            (string) $club->description ?: "Pickleball club {$club->name}".($place === '' ? '' : " in {$place}").' on CourtFlex.',
            "/clubs/community/{$club->slug}",
            $club->cover ?: $club->logo,
            isIndexable: false,
        );
    }

    /**
     * @return array{title: string, description: string, image: string, url: string, is_indexable: bool}|null
     */
    private function court(string $id): ?array
    {
        $court = Court::findByAddress($id)?->load(['tenant.venueProfile', 'tenant.subscription']);
        $venue = $court?->tenant;

        if ($venue === null
            || ! Contract::isPublicVenue($venue)
            || $venue->venueProfile->latitude === null
            || $venue->venueProfile->longitude === null) {
            return null;
        }

        $club = Contract::club($venue);
        $place = $this->place($club['city'], $club['province']);

        return $this->card(
            "{$court->name} at {$club['name']}",
            "Check availability, hourly rates, and operating hours for {$court->name} at {$club['name']}".($place === '' ? '' : " in {$place}").'. Book online with CourtFlex.',
            $court->publicPath(),
            Contract::courtCover($court) ?? Contract::venueCover($venue),
        );
    }

    /**
     * @return array{title: string, description: string, image: string, url: string, is_indexable: bool}|null
     */
    private function session(string $id, string $path, ?string $token): ?array
    {
        $session = OpenPlaySession::findByAddress($id)?->load(self::SESSION_RELATIONS);
        // An old link with a number gives the card of the page's address now.
        $path = $session === null ? $path : preg_replace('#^/sessions/[^/]+#', $session->publicPath(), $path);

        return $session === null || ! Contract::canViewOpenPlay($session, null, $token)
            ? null
            : $this->event($session, 'Open Play', $path, $token, EventVisibility::access($session));
    }

    /**
     * The live board and match board have a visibility of their own.
     *
     * @return array{title: string, description: string, image: string, url: string, is_indexable: bool}|null
     */
    private function liveSession(string $slug, string $path, ?string $token): ?array
    {
        $session = OpenPlaySession::query()->with(self::SESSION_RELATIONS)->where('slug', $slug)->first();

        return $session === null
            || ! $this->shares->canAccess($session, $token)
            || ! Contract::canViewOpenPlay($session, null, $token)
            ? null
            : $this->event($session, 'Live Open Play', $path, $token, EventVisibility::of($session));
    }

    /**
     * @return array{title: string, description: string, image: string, url: string, is_indexable: bool}|null
     */
    private function tournament(string $slug, string $path, ?string $token): ?array
    {
        $tournament = Tournament::query()
            ->with(['tenant.venueProfile', 'venue.venueProfile', 'externalVenue'])
            ->where('slug', $slug)
            ->first();

        return $tournament === null || ! EventVisibility::canWatchTournament($tournament, null, $token)
            ? null
            : $this->event($tournament, 'Pickleball Tournament', $path, $token, EventVisibility::access($tournament));
    }

    /**
     * @return array{title: string, description: string, image: string, url: string, is_indexable: bool}
     */
    private function event(OpenPlaySession|Tournament $event, string $kind, string $path, ?string $token, string $access): array
    {
        $isTournament = $event instanceof Tournament;
        $name = EventRef::name($event);
        $kind = match (true) {
            str_ends_with($path, '/report') => 'Final report',
            str_ends_with($path, '/bracket') => 'Live Bracket',
            default => $kind,
        };
        $isCancelled = ($isTournament ? CompetitionView::status($event->status) : Contract::openPlayStatus($event)) === 'cancelled';
        $about = Str::squish((string) $event->description);
        $venue = $isTournament ? ($event->venue ?? $event->tenant) : $event->tenant;
        $image = match (true) {
            $isTournament => $event->banner_image,
            filled($event->cover_path) => $this->files->url($event->cover_path),
            default => null,
        };

        if (blank($image) && ! $event->isExternal() && $venue !== null) {
            $image = Contract::venueCover($venue);
        }

        // A link-only event opens only with its token, so its card keeps the whole link.
        $needsToken = $access !== 'public';

        return $this->card(
            "{$name} — {$kind}",
            ($isCancelled ? 'Cancelled. ' : '').EventRef::whenAndWhere($event).'.'.($about === '' ? '' : " {$about}"),
            $path.($needsToken && $token !== null ? '?token='.rawurlencode($token) : ''),
            $image,
            isIndexable: ! $needsToken,
        );
    }

    /**
     * @return array{title: string, description: string, image: string, url: string, is_indexable: bool}|null
     */
    private function post(string $id): ?array
    {
        $post = FeedAccess::readable($id, null);

        if ($post === null) {
            return null;
        }

        $view = FeedView::post($post, null);
        $author = (string) ($view['author']['name'] ?? '');

        return $this->card(
            filled($view['title']) ? (string) $view['title'] : ($author === '' ? 'Community post' : "{$author} on CourtFlex"),
            (string) $view['body'] ?: self::FIXED['/feed'][1],
            $post->publicPath(),
            $view['images'][0]['url'] ?? null,
            isIndexable: false,
        );
    }

    private function place(string $city, string $province): string
    {
        return implode(', ', array_filter([$city, $province]));
    }

    /**
     * @return array{title: string, description: string, image: string, url: string, is_indexable: bool}
     */
    private function card(string $title, string $description, string $path, ?string $image = null, bool $isIndexable = true): array
    {
        return [
            'title' => str_contains($title, self::SITE) ? $title : "{$title} | ".self::SITE,
            'description' => Str::limit(Str::squish($description), self::LONGEST_DESCRIPTION, '…'),
            'image' => $this->address($image),
            'url' => $this->base().$path,
            'is_indexable' => $isIndexable,
        ];
    }

    /** Preview apps need a full web address, and can't draw a picture stored as text. */
    private function address(?string $image): string
    {
        $image = trim((string) $image);

        return match (true) {
            preg_match('#^https?://#i', $image) === 1 => $image,
            str_starts_with($image, '/') && ! str_starts_with($image, '//') => $this->base().$image,
            default => $this->base().'/og-image.png',
        };
    }

    private function base(): string
    {
        return rtrim((string) config('app.frontend_url'), '/');
    }
}
