<?php

namespace App\Support;

use App\Models\Club;
use App\Models\ClubMember;
use App\Models\FeedPost;
use App\Models\FeedRestriction;
use App\Models\OpenPlayParticipant;
use App\Models\OpenPlaySession;
use App\Models\TenantUser;
use App\Models\Tournament;
use App\Models\User;
use App\Support\Compat\FeedView;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Who may see, write and manage posts on the community feed.
 *
 * Only CourtFlex administrators (Admins and System Admins) write, edit and
 * remove posts. Everyone signed in may react, comment and share.
 */
final class FeedAccess
{
    /** People who can be tagged, and the most a post can mention. */
    public const TAGGABLE_ROLES = ['player', 'owner', 'organizer'];

    public const MAX_TAGS = 20;

    private const TAG_SEARCH_LIMIT = 20;

    private const EVENT_LIMIT = 20;

    /**
     * Posts the viewer may read. Posts by closed or suspended accounts, venues
     * and clubs drop out by themselves and return if the account does.
     *
     * @param  Builder<FeedPost>  $query
     * @return Builder<FeedPost>
     */
    public static function visibleTo(Builder $query, ?User $viewer): Builder
    {
        return $query
            ->live()
            ->whereHas('user', fn (Builder $q): Builder => $q->where('account_status', 'active'))
            ->where(fn (Builder $q): Builder => $q
                ->where('author_type', '!=', 'venue')
                ->orWhereHas('authorVenue', fn (Builder $venue): Builder => $venue->where('status', 'active')))
            ->where(fn (Builder $q): Builder => $q
                ->where('author_type', '!=', 'club')
                ->orWhereHas('authorClub', fn (Builder $club): Builder => $club->where('status', 'active')))
            ->where(function (Builder $q) use ($viewer): void {
                $q->where('visibility', 'public');

                if ($viewer === null) {
                    return;
                }

                $q->orWhere('visibility', 'members')
                    ->orWhere(fn (Builder $club): Builder => $club
                        ->where('visibility', 'club')
                        ->where(fn (Builder $mine): Builder => $mine
                            ->where('user_id', $viewer->id)
                            ->orWhereIn('author_id', self::clubIds($viewer))));

                if ($viewer->isAdmin()) {
                    $q->orWhere('visibility', 'club');
                }
            });
    }

    /** An Admin or System Admin: the people who write the feed. */
    public static function isPlatformStaff(?User $user): bool
    {
        return $user !== null && $user->isActive() && ($user->isAdmin() || $user->isSysadmin());
    }

    /**
     * Who this account may post as: CourtFlex for administrators, nobody else.
     *
     * @return list<array{type: string, id: string, name: string, logo_url: string|null, categories: list<string>}>
     */
    public static function identities(User $user): array
    {
        if (! self::isPlatformStaff($user)) {
            return [];
        }

        return [self::identity('platform', 0, 'CourtFlex', null, FeedPost::CATEGORIES)];
    }

    /**
     * One post this person may open. Live advertisements are readable by everyone,
     * even if created by an account later changed, and whoever manages a post can
     * open it while it's hidden.
     */
    public static function readable(string $id, ?User $viewer): ?FeedPost
    {
        $id = FeedPost::findByAddress($id)?->id;

        if ($id === null) {
            return null;
        }

        $adPost = FeedPost::query()
            ->with(FeedView::WITH)
            ->whereHas('advertisement', fn (Builder $q): Builder => $q->showing())
            ->find($id);

        if ($adPost !== null) {
            return $adPost;
        }

        $post = self::visibleTo(FeedPost::query()->with(FeedView::WITH), $viewer)->find($id);

        if ($post !== null || $viewer === null) {
            return $post;
        }

        $hidden = FeedPost::query()->with(FeedView::WITH)->find($id);

        return $hidden !== null && self::canManage($hidden, $viewer) ? $hidden : null;
    }

    /** Administrators manage every post. */
    public static function canManage(FeedPost $post, ?User $user): bool
    {
        return self::isPlatformStaff($user);
    }

    /**
     * The ones in a page of posts that the viewer may manage.
     *
     * @param  iterable<FeedPost>  $posts
     * @return array<int, bool>
     */
    public static function manageable(iterable $posts, ?User $user): array
    {
        $isStaff = self::isPlatformStaff($user);
        $out = [];

        foreach ($posts as $post) {
            $out[(int) $post->id] = $isStaff;
        }

        return $out;
    }

    public static function mayPostAs(User $user, string $type, int $id): bool
    {
        return collect(self::identities($user))
            ->contains(fn (array $identity): bool => $identity['type'] === $type && $identity['id'] === (string) $id);
    }

    /**
     * Players, venue owners and organizers an administrator may tag. Players
     * with a private profile can't be tagged, so tagging never shows them.
     *
     * @return Builder<User>
     */
    public static function taggable(): Builder
    {
        return User::query()
            ->where('account_status', 'active')
            ->whereDoesntHave('tenantUsers', fn (Builder $tu): Builder => $tu
                ->where('status', 'active')
                ->whereHas('role', fn (Builder $role): Builder => $role->whereIn('name', ['admin', 'sysadmin'])))
            ->where(fn (Builder $q): Builder => $q
                ->whereHas('playerProfile', fn (Builder $profile): Builder => $profile
                    ->where(fn (Builder $open): Builder => $open->whereNull('visibility')->orWhere('visibility', '!=', 'private')))
                ->orWhere('organizer_status', 'approved')
                ->orWhereHas('tenantUsers', fn (Builder $tu): Builder => $tu
                    ->where('status', 'active')
                    ->whereHas('role', fn (Builder $role): Builder => $role->whereIn('name', ['owner', 'organizer']))));
    }

    /**
     * People to tag whose name matches. Only what a post shows: name, role,
     * photo and venue or club. No email, phone or location.
     *
     * @return list<array<string, mixed>>
     */
    public static function searchTaggable(string $search): array
    {
        $search = mb_strtolower(trim($search));

        $people = self::taggable()
            ->with(['playerProfile', 'tenantUsers.role', 'tenantUsers.tenant'])
            ->where(fn (Builder $q): Builder => $q
                ->whereRaw('LOWER(name) LIKE ?', ['%'.$search.'%'])
                ->orWhereHas('playerProfile', fn (Builder $profile): Builder => $profile
                    ->whereRaw('LOWER(display_name) LIKE ?', ['%'.$search.'%'])))
            ->orderBy('name')
            ->limit(self::TAG_SEARCH_LIMIT)
            ->get();

        $clubs = self::clubsByCreator($people->pluck('id')->map(fn ($id): int => (int) $id)->all());

        return $people->map(fn (User $user): array => self::taggedPerson($user, $clubs))->all();
    }

    /**
     * How a tagged person appears on a post and in the tag search. Pass the
     * clubs from `clubsByCreator()` so a list doesn't look them up one by one.
     *
     * @param  array<int, Club>  $clubsByCreator
     * @return array<string, mixed>
     */
    public static function taggedPerson(User $user, array $clubsByCreator = []): array
    {
        $user->loadMissing(['playerProfile', 'tenantUsers.role', 'tenantUsers.tenant']);
        $active = $user->tenantUsers->filter(fn (TenantUser $row): bool => $row->status === 'active');
        $owned = $active->first(fn (TenantUser $row): bool => $row->role?->name === 'owner'
            && $row->tenant !== null
            && $row->tenant->status === 'active');
        $isOrganizer = $user->organizer_status === 'approved'
            || $active->contains(fn (TenantUser $row): bool => $row->role?->name === 'organizer');
        $club = $isOrganizer ? ($clubsByCreator[(int) $user->id] ?? null) : null;
        $role = match (true) {
            $owned !== null => 'owner',
            $isOrganizer => 'organizer',
            default => 'player',
        };
        $card = PublicPlayer::card($user);

        return [
            ...$card,
            'role' => $role,
            'affiliation' => $owned?->tenant?->name ?? $club?->name,
            'link' => match (true) {
                $owned !== null => '/venues/'.$owned->tenant->slug,
                $card['profile_open'] => $user->publicPath(),
                default => null,
            },
        ];
    }

    public static function restrictionOn(User $user): ?FeedRestriction
    {
        return FeedRestriction::query()->active()->where('user_id', $user->id)->latest('id')->first();
    }

    /**
     * Upcoming events this author may announce. Ones that visitors can't open
     * are left out, so a post never gives away a private event.
     *
     * @return Collection<int, Tournament|OpenPlaySession>
     */
    public static function eventsFor(User $user, string $type, int $id): Collection
    {
        $sessions = OpenPlaySession::query()
            ->whereNotIn('status', ['cancelled', 'rejected', 'pending_approval', 'draft', 'completed'])
            ->where(fn (Builder $q): Builder => $q->whereNull('ends_at')->orWhere('ends_at', '>', now()));
        $tournaments = Tournament::query()
            ->whereNotIn('status', ['cancelled', 'completed'])
            ->where(fn (Builder $q): Builder => $q->whereNull('visibility')->orWhere('visibility', 'public'));

        match ($type) {
            'venue' => [
                $sessions->where('tenant_id', $id),
                $tournaments->where('venue_id', $id),
            ],
            'club' => [
                $sessions->where('organizer_type', 'community')->where('organizer_id', $id),
                $tournaments->where('host_type', 'community')->where('host_id', $id),
            ],
            'platform' => [$sessions, $tournaments],
            default => [
                $sessions->where(fn (Builder $q): Builder => $q
                    ->where('host_id', $user->id)
                    ->orWhereHas('participants', fn (Builder $p): Builder => $p
                        ->where('user_id', $user->id)
                        ->whereNotIn('status', OpenPlayParticipant::NOT_IN))),
                $tournaments->where(fn (Builder $q): Builder => $q
                    ->where('organizer_id', $user->id)
                    ->orWhereHas('participants', fn (Builder $p): Builder => $p->where('user_id', $user->id))),
            ],
        };

        return collect()
            ->concat($sessions->orderBy('starts_at')->limit(self::EVENT_LIMIT)->get())
            ->concat($tournaments->orderBy('starts_at')->limit(self::EVENT_LIMIT)->get())
            ->filter(fn (Tournament|OpenPlaySession $event): bool => self::isOpenEvent($event))
            ->values();
    }

    /** Whether anyone could open this event's page right now. */
    public static function isOpenEvent(Tournament|OpenPlaySession $event): bool
    {
        if ($event instanceof Tournament) {
            return $event->status !== 'cancelled' && EventVisibility::of($event) === 'public';
        }

        if (EventVisibility::access($event) !== 'public') {
            return false;
        }

        $stored = (string) ($event->getAttributes()['status'] ?? 'draft');

        return ! in_array($stored, ['draft', 'cancelled', 'rejected', 'pending_approval'], true);
    }

    /**
     * Each person's first active club, for showing organizers with their club.
     *
     * @param  list<int>  $userIds
     * @return array<int, Club>
     */
    public static function clubsByCreator(array $userIds): array
    {
        if ($userIds === []) {
            return [];
        }

        return Club::query()
            ->whereIn('creator_id', $userIds)
            ->where('status', 'active')
            ->orderBy('name')
            ->get()
            ->unique('creator_id')
            ->keyBy('creator_id')
            ->all();
    }

    /**
     * @return Collection<int, int>
     */
    private static function clubIds(User $user): Collection
    {
        return ClubMember::query()
            ->where('user_id', $user->id)
            ->where('status', 'active')
            ->where(fn (Builder $q): Builder => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))
            ->pluck('club_id')
            ->concat(Club::query()->where('creator_id', $user->id)->pluck('id'));
    }

    /**
     * @param  list<string>  $categories
     * @return array{type: string, id: string, name: string, logo_url: string|null, categories: list<string>}
     */
    private static function identity(string $type, int $id, string $name, ?string $logo, array $categories): array
    {
        return ['type' => $type, 'id' => (string) $id, 'name' => $name, 'logo_url' => $logo, 'categories' => $categories];
    }
}
