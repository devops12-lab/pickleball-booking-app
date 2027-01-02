<?php

namespace App\Support\Events;

use App\Models\OpenPlayGroup;
use App\Models\OpenPlayParticipant;
use App\Models\OpenPlaySession;
use App\Models\Tournament;
use App\Models\TournamentParticipant;
use App\Models\User;
use App\Support\Compat\CompetitionView;
use App\Support\Compat\Contract;
use App\Support\Compat\SessionListMemo;
use App\Support\EventVisibility;
use App\Support\PublicPlayer;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;

/** One event in a list people browse: its usual summary plus what a card shows. */
final class EventCard
{
    private const int FACES = 5;

    /**
     * @return array<string, mixed>
     */
    public static function session(OpenPlaySession $session, ?int $viewerId, EventFilters $filters, ?SessionListMemo $memo = null): array
    {
        $card = Contract::openPlaySession($session, $viewerId, $memo);

        return $card + [
            'groups' => $session->groups
                ->sortBy('sort_order')
                ->map(fn (OpenPlayGroup $group): array => [
                    'id' => (string) $group->id,
                    'name' => (string) $group->name,
                    'levels' => array_values((array) $group->levels),
                ])
                ->values()
                ->all(),
            'match_format' => (string) ($session->match_format ?: 'fair_queue'),
            'faces' => self::faces($session->participants
                ->filter(fn (OpenPlayParticipant $row): bool => in_array($row->status, OpenPlayParticipant::SEATED, true))
                ->map(fn (OpenPlayParticipant $row): ?User => $row->user)),
            'distance_km' => $filters->distanceTo($card['venue']['latitude'], $card['venue']['longitude']),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function tournament(Tournament $tournament, ?int $viewerId, EventFilters $filters): array
    {
        $card = CompetitionView::summary($tournament, $viewerId);

        return $card + [
            'cover_url' => filled($tournament->banner_image) ? (string) $tournament->banner_image : null,
            'access' => EventVisibility::access($tournament),
            'faces' => self::faces(CompetitionView::activeEntries($tournament)
                ->flatMap(fn (TournamentParticipant $entry): array => [$entry->user, $entry->partner])),
            'distance_km' => $filters->distanceTo($card['venue']['latitude'], $card['venue']['longitude']),
        ];
    }

    /**
     * @return array{page: int, per_page: int, last_page: int, total: int}
     */
    public static function pageMeta(LengthAwarePaginator $page): array
    {
        return [
            'page' => $page->currentPage(),
            'per_page' => $page->perPage(),
            'last_page' => $page->lastPage(),
            'total' => $page->total(),
        ];
    }

    /**
     * A few people who are in. Someone who limited their profile isn't shown.
     *
     * @param  Collection<int, User|null>  $people
     * @return list<array<string, mixed>>
     */
    private static function faces(Collection $people): array
    {
        return $people
            ->filter(fn (?User $user): bool => PublicPlayer::isOpen($user))
            ->take(self::FACES)
            ->map(fn (User $user): array => PublicPlayer::card($user))
            ->values()
            ->all();
    }
}
