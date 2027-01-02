<?php

namespace App\Services\Seo;

use App\Models\Court;
use App\Models\OpenPlaySession;
use App\Models\Tenant;
use App\Models\Tournament;
use App\Services\Events\SessionDiscovery;
use App\Support\Compat\Contract;
use App\Support\Events\EventFilters;
use App\Support\EventVisibility;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

/**
 * The pages search engines should know about: only what a visitor who isn't
 * signed in can find.
 */
class Sitemap
{
    public const string CACHE_KEY = 'seo:sitemap';

    private const int CACHE_SECONDS = 900;

    /** One file may hold 50,000 addresses; four kinds of page share it. */
    private const int MOST_OF_EACH = 12000;

    /** @var list<string> */
    private const array FIXED = [
        '/', '/courts', '/sessions', '/tournaments', '/rankings', '/feed', '/join',
        '/join/owner', '/join/organizer', '/privacy-policy', '/terms-and-conditions',
    ];

    public function __construct(private readonly SessionDiscovery $sessions) {}

    public function xml(): string
    {
        return Cache::remember(self::CACHE_KEY, self::CACHE_SECONDS, fn (): string => $this->build());
    }

    private function build(): string
    {
        $base = rtrim((string) config('app.frontend_url'), '/');
        $xml = '<?xml version="1.0" encoding="UTF-8"?>'."\n"
            .'<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">'."\n";

        foreach ([...$this->fixed(), ...$this->venuesAndCourts(), ...$this->openPlay(), ...$this->tournaments()] as $page) {
            $xml .= '  <url><loc>'.e($base.$page['path']).'</loc>'
                .($page['changed'] === null ? '' : '<lastmod>'.$page['changed']->toAtomString().'</lastmod>')
                ."</url>\n";
        }

        return $xml."</urlset>\n";
    }

    /**
     * Nobody records when these change, so they carry no date.
     *
     * @return list<array{path: string, changed: CarbonInterface|null}>
     */
    private function fixed(): array
    {
        return array_map(fn (string $path): array => ['path' => $path, 'changed' => null], self::FIXED);
    }

    /**
     * @return list<array{path: string, changed: CarbonInterface|null}>
     */
    private function venuesAndCourts(): array
    {
        $venues = Tenant::query()
            ->with(['venueProfile', 'subscription', 'courts' => fn ($courts) => $courts->where('is_active', true)])
            ->whereNotNull('slug')
            ->where('slug', '!=', '')
            ->orderBy('id')
            ->limit(self::MOST_OF_EACH)
            ->get()
            ->filter(fn (Tenant $venue): bool => Contract::isPublicVenue($venue));

        // A court's page opens only when its venue is on the map.
        $courts = $venues
            ->filter(fn (Tenant $venue): bool => $venue->venueProfile->latitude !== null && $venue->venueProfile->longitude !== null)
            ->flatMap(fn (Tenant $venue): Collection => $venue->courts)
            ->take(self::MOST_OF_EACH);

        return [
            ...$venues->map(fn (Tenant $venue): array => [
                'path' => '/venues/'.rawurlencode((string) $venue->slug),
                'changed' => collect([$venue->updated_at, $venue->venueProfile?->updated_at])->filter()->max(),
            ])->values()->all(),
            ...$courts->map(fn (Court $court): array => [
                'path' => $court->publicPath(),
                'changed' => $court->updated_at,
            ])->values()->all(),
        ];
    }

    /**
     * Sessions still to come. One waiting for the venue's courts may not happen, so it waits.
     *
     * @return list<array{path: string, changed: CarbonInterface|null}>
     */
    private function openPlay(): array
    {
        return $this->sessions->query('upcoming', null, EventFilters::from(new Request))
            ->where(fn (Builder $courts): Builder => $courts
                ->whereNull('open_play_sessions.court_request_status')
                ->orWhere('open_play_sessions.court_request_status', '!=', 'pending'))
            ->limit(self::MOST_OF_EACH)
            ->get(['open_play_sessions.id', 'open_play_sessions.slug', 'open_play_sessions.updated_at'])
            ->map(fn (OpenPlaySession $session): array => [
                'path' => $session->publicPath(),
                'changed' => $session->updated_at,
            ])
            ->all();
    }

    /**
     * Finished tournaments stay listed: their results are worth finding.
     *
     * @return list<array{path: string, changed: CarbonInterface|null}>
     */
    private function tournaments(): array
    {
        $query = Tournament::query()
            ->where('status', '!=', 'cancelled')
            ->whereNotNull('slug')
            ->where('slug', '!=', '');
        EventVisibility::limitTournaments($query, null);

        return $query->latest('id')
            ->limit(self::MOST_OF_EACH)
            ->get(['id', 'slug', 'updated_at'])
            ->map(fn (Tournament $tournament): array => [
                'path' => '/tournaments/'.rawurlencode((string) $tournament->slug),
                'changed' => $tournament->updated_at,
            ])
            ->all();
    }
}
